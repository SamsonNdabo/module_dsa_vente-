<?php

namespace App\Services\Souscription;

use App\DTO\SouscriptionRequest;
use App\Exceptions\SouscriptionException;
use App\Models\AgentDsa;
use App\Models\Caisses;
use App\Models\Client;
use App\Models\CommandeClient;
use App\Models\CompteEpargne;
use App\Models\Kyc\Demande;
use App\Models\Facture;
use App\Models\Kyc\KycDossier;
use App\Models\Kyc\KycPiece;
use App\Models\Kyc\RegleKycPartenaire;
use App\Models\LigneCommande;
use App\Models\LigneFacture;
use App\Models\Paiement;
use App\Models\Partenaire\PartenaireProduit;
use App\Models\Produit;
use App\Models\ProduitEpargne;
use App\Models\ProduitImei;
use App\Models\StockSuccursale;
use App\Models\Utilisateur;
use App\Services\ActivationSimService;
use App\Services\Campagne\CampagneOperationTracker;
use App\Services\CommandeService;
use App\Services\ImeiService;
use App\Services\POSService;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * SERVICE UNIQUE DES SOUSCRIPTIONS
 *
 * Sections :
 *   1. API publique                     (souscrire, finaliserVente, aides pour le contrôleur)
 *   2. Produits en stock                (panier → VENTE ou COMMANDE)
 *   3. Identification des produits      (IMEI pour l'électronique, cartes SIM pour CARTE_SIM)
 *   4. Épargne                          (ouverture de compte)
 *   5. Finalisation des ventes          (circuit caisse / circuit hors-caisse)
 *   6. KYC du partenaire                (exigences par produit)
 *   7. Outils
 *
 * Règles d'identification (vente uniquement) :
 *   - produit électronique : un IMEI EN_STOCK de l'agence par unité vendue ;
 *   - produit de type CARTE_SIM : par carte, numéro de téléphone + date + statut (ACTIVE / DESACTIVE).
 * Pour une COMMANDE (stock insuffisant) ces éléments sont saisis à la livraison.
 */
class SouscriptionService
{
    public const EXIGENCE_IMEI = 'IMEI';
    public const EXIGENCE_CARTE_SIM = 'CARTE_SIM';

    private const TYPE_CARTE_SIM = 'CARTE_SIM';
    private const TYPE_ELECTRONIQUE = 'ELECTRONIQUE';
    private const PIECES_IDENTITE = ['CARTE_IDENTITE', 'PASSEPORT', 'CARTE_ELECTEUR', 'PERMIS', 'AUTRE_PIECE'];
    private const STATUTS_FINALISABLES = ['BROUILLON', 'VALIDEE', 'EN_ATTENTE_PAIEMENT'];

    public function __construct(
        private POSService $posService,
        private CommandeService $commandeService,
        private ImeiService $imeiService,
        private ActivationSimService $sim,
    ) {}

    /* ═══════════════════════════════════════════════════════════
       1. API PUBLIQUE
       ═══════════════════════════════════════════════════════════ */

    public function souscrire(SouscriptionRequest $dto, Utilisateur $auteur): array
    {
        return DB::transaction(function () use ($dto, $auteur) {
            $client = Client::findOrFail($dto->clientId);
            $succursaleId = $this->resoudreSuccursale($client, $auteur);

            $resultat = match ($dto->typeProduit) {
                'STOCK' => $this->souscrireStock($dto, $client, $auteur, $succursaleId),
                'EPARGNE' => $this->souscrireEpargne($dto, $client, $auteur, $succursaleId),
                default => throw ValidationException::withMessages(['type_produit' => 'Type inconnu.']),
            };

            $auteur->logAudit('DSA_SOUSCRIPTION', null, array_merge(
                ['client_id' => $client->id, 'type_produit' => $dto->typeProduit],
                Arr::only($resultat, ['type', 'type_operation', 'facture_ref', 'commande_ref', 'compte_id'])
            ));

            return $resultat;
        });
    }

    /**
     * Finalisation (paiement) d'une vente issue d'une souscription.
     * Deux circuits : CAISSE (délégué au POS) et HORS_CAISSE (produits partenaires).
     */
    public function finaliserVente(
        int $factureId,
        string $modePaiement,
        ?float $montant,
        ?string $notes,
        Utilisateur $auteur
    ): array {
        return DB::transaction(function () use ($factureId, $modePaiement, $montant, $notes, $auteur) {
            $facture = Facture::with(['lignes.produit', 'client'])->lockForUpdate()->findOrFail($factureId);

            $this->exigerProprietaire($facture, $auteur);

            if (! in_array($facture->statut, self::STATUTS_FINALISABLES, true)) {
                throw ValidationException::withMessages([
                    'statut' => "Cette facture ne peut pas être finalisée (statut actuel : {$facture->statut}).",
                ]);
            }

            $horsCaisse = (bool) ($facture->metadata['hors_caisse'] ?? false)
                || ($facture->metadata['source'] ?? null) === 'DSA_SOUSCRIPTION_HORS_CAISSE';

            return $horsCaisse
                ? $this->finaliserHorsCaisse($facture, $modePaiement, $montant, $notes, $auteur)
                : $this->finaliserCaisse($facture, $modePaiement, $montant, $notes);
        });
    }

    /** Succursale de la souscription : celle de l'agent du client, sinon celle de son superviseur, sinon celle de l'utilisateur. */
    public function resoudreSuccursale(Client $client, Utilisateur $auteur): int
    {
        if ($client->agent_dsa_id) {
            $agent = AgentDsa::with('zone.superviseur')->find($client->agent_dsa_id);

            if ($agent) {
                if ($agent->succursale_id) {
                    return (int) $agent->succursale_id;
                }

                if ($agent->zone && $agent->zone->superviseur_id) {
                    $superviseur = Utilisateur::find($agent->zone->superviseur_id);

                    if ($superviseur && $superviseur->succursale_id) {
                        return (int) $superviseur->succursale_id;
                    }
                }
            }
        }

        if ($auteur->succursale_id) {
            return (int) $auteur->succursale_id;
        }

        throw ValidationException::withMessages(['succursale' => 'Impossible de déterminer la succursale.']);
    }

    /** Ce que l'agent doit renseigner pour vendre ce produit : IMEI, CARTE_SIM ou rien. */
    public function exigenceProduit(Produit $produit): ?string
    {
        if ($this->typeProduit($produit) === self::TYPE_CARTE_SIM) {
            return self::EXIGENCE_CARTE_SIM;
        }

        if ($produit->gere_imei || $this->typeProduit($produit) === self::TYPE_ELECTRONIQUE) {
            return self::EXIGENCE_IMEI;
        }

        return null;
    }

    /** Type du produit (le champ peut être stocké sous forme de tableau). */
    public function typeProduit(Produit $produit): ?string
    {
        $type = $produit->type;

        if (is_array($type)) {
            $type = $type[0] ?? null;
        }

        return is_string($type) ? $type : null;
    }

    /** IMEI proposables à l'agent : EN_STOCK dans la succursale, dans l'ordre d'entrée en stock. */
    public function imeisDisponibles(Produit $produit, int $succursaleId, int $limite = 200): Collection
    {
        return ProduitImei::query()
            ->where('produit_id', $produit->id)
            ->where('succursale_id', $succursaleId)
            ->where('statut', ProduitImei::STATUT_EN_STOCK)
            ->orderBy('lot_stock_id')
            ->orderBy('id')
            ->limit($limite)
            ->get(['id', 'numero_imei', 'lot_stock_id']);
    }

    /** Partenaire du produit (NULL = produit propre à STAREHE, circuit caisse). */
    public function resoudrePartenaire(string $typeProduit, int $produitId, ?int $partenaireId): ?int
    {
        if ($partenaireId) {
            $existe = PartenaireProduit::where('type_produit', $typeProduit)
                ->where('id_produit', $produitId)
                ->where('id_partenaire', $partenaireId)
                ->where('actif', 1)
                ->exists();

            if (! $existe) {
                throw ValidationException::withMessages(['items' => "Ce produit n'est pas lié au partenaire spécifié."]);
            }

            return $partenaireId;
        }

        return PartenaireProduit::where('type_produit', $typeProduit)
            ->where('id_produit', $produitId)
            ->where('actif', 1)
            ->value('id_partenaire');
    }

    /* ═══════════════════════════════════════════════════════════
       2. PRODUITS EN STOCK
       ═══════════════════════════════════════════════════════════ */

    private function souscrireStock(SouscriptionRequest $dto, Client $client, Utilisateur $auteur, int $succursaleId): array
    {
        if (empty($dto->items)) {
            throw ValidationException::withMessages(['items' => 'Le panier est vide.']);
        }

        $lignes = array_map(
            fn (array $item) => $this->preparerLigne($item, $client, $succursaleId),
            array_values($dto->items)
        );

        $mode = $dto->modeExecution;

        if ($mode === 'AUTO') {
            $mode = collect($lignes)->every(fn ($l) => $l['suffisant']) ? 'VENTE' : 'COMMANDE';
        }

        return $mode === 'VENTE'
            ? $this->executerVente($lignes, $dto, $client, $auteur, $succursaleId)
            : $this->executerCommande($lignes, $dto, $client);
    }

    private function preparerLigne(array $item, Client $client, int $succursaleId): array
    {
        $produit = Produit::find($item['id_produit'] ?? null);

        if (! $produit) {
            throw ValidationException::withMessages(['items' => 'Produit introuvable.']);
        }
        if (! $produit->actif) {
            throw ValidationException::withMessages(['items' => "Le produit '{$produit->nom}' est inactif."]);
        }

        $quantite = (int) ($item['quantite'] ?? 0);

        if ($quantite < 1) {
            throw ValidationException::withMessages(['items' => "Quantité invalide pour '{$produit->nom}'."]);
        }

        $partenaireId = $this->resoudrePartenaire('STOCK', $produit->id, $item['id_partenaire'] ?? null);
        $this->exigerKyc($client, $partenaireId, 'STOCK', $produit->id);

        $stock = StockSuccursale::where('succursale_id', $succursaleId)
            ->where('produit_id', $produit->id)
            ->first();

        // Même définition que le POS : disponible = en stock - réservé.
        $disponible = $stock ? max(0, (int) $stock->quantite_disponible - (int) $stock->quantite_reserve) : 0;

        return [
            'produit' => $produit,
            'item' => $item,
            'quantite' => $quantite,
            'partenaire_id' => $partenaireId,
            'est_partenaire' => $partenaireId !== null,
            'stock' => $stock,
            'stock_disponible' => $disponible,
            'suffisant' => $disponible >= $quantite,
            'succursale_id' => $succursaleId,
            'imei_ids' => [],
            'cartes_sim' => [],
        ];
    }

    /* ─── VENTE ─── */

    private function executerVente(array $lignes, SouscriptionRequest $dto, Client $client, Utilisateur $auteur, int $succursaleId): array
    {
        $lignes = $this->identifierLignes($lignes, $succursaleId);

        $standards = array_values(array_filter($lignes, fn ($l) => ! $l['est_partenaire']));
        $partenaires = array_values(array_filter($lignes, fn ($l) => $l['est_partenaire']));

        $resultats = [
            'type' => 'VENTE',
            'ventes' => [],
            'ventes_hors_caisse' => [],
            'activations_sim' => [],
            'facture_id' => null,
            'facture_ref' => null,
            'total_ventes' => 0,
            'total_hors_caisse' => 0,
            'statut' => null,
            'caisse_id' => null,
            'caisse_nom' => null,
        ];

        // ── Circuit caisse (produits STAREHE) → EN_ATTENTE_PAIEMENT ──────────
        if ($standards) {
            if ($succursaleId !== (int) $auteur->succursale_id) {
                throw ValidationException::withMessages([
                    'succursale' => "La vente en caisse doit être réalisée depuis la succursale de l'agent.",
                ]);
            }

            $caisseId = $dto->caisseId ?? $this->caisseOuverte($auteur);

            $init = $this->pos(fn () => $this->posService->initierVente([
                'caisse_id' => $caisseId,
                'nom_client' => $client->nom_complet,
                'telephone' => $client->telephone,
                'notes' => 'Souscription DSA — panier standard',
            ]));

            $panier = array_map(fn ($l) => [
                'produit_id' => $l['produit']->id,
                'quantite' => $l['quantite'],
                'imei_ids' => $l['imei_ids'],
            ], $standards);

            $finalisation = $this->pos(fn () => $this->posService->finaliserVente($init['vente_id'], ['panier' => $panier]));

            $facture = $finalisation['facture'];
            foreach ($standards as $l) {
                    $ligne = $facture->lignes->firstWhere('produit_id', $l['produit']->id);
                    if ($ligne) {
                        $ligne->update([
                            'metadata' => array_merge($ligne->metadata ?? [], [
                                'est_partenaire' => $l['est_partenaire'],
                                'partenaire_id' => $l['partenaire_id'],
                            ]),
                        ]);
                    }
                }
                            $facture->update([
                'statut' => 'EN_ATTENTE_PAIEMENT',
                'metadata' => array_merge($facture->metadata ?? [], [
                    'souscription_dsa' => true,
                    'caisse_id_prevue' => $caisseId,
                ]),
            ]);

            foreach ($standards as $l) {
                $ligneId = $facture->lignes->firstWhere('produit_id', $l['produit']->id)?->id;
                array_push($resultats['activations_sim'], ...$this->enregistrerCartesSim($l, $client, $auteur, $facture->id, $ligneId));
            }

            $resultats['facture_id'] = $facture->id;
            $resultats['facture_ref'] = $facture->reference;
            $resultats['total_ventes'] = $finalisation['total'];
            $resultats['statut'] = 'EN_ATTENTE_PAIEMENT';
            $resultats['caisse_id'] = $caisseId;
            $resultats['caisse_nom'] = Caisses::find($caisseId)?->nom ?? 'Caisse succursale';
        }

        // ── Circuit hors-caisse (produits partenaires) → réservation ─────────
        foreach ($partenaires as $l) {
            $vente = $this->creerVenteHorsCaisseLigne($l, $client, $auteur);

            array_push($resultats['activations_sim'], ...$vente['activations_sim']);
            unset($vente['activations_sim']);

            $resultats['ventes_hors_caisse'][] = $vente;
            $resultats['total_hors_caisse'] += $vente['montant_total'];
        }

        $resultats['message'] = count($standards).' vente(s) standard + '.count($partenaires).' vente(s) partenaire(s) enregistrée(s).';

        return $resultats;
    }

    private function creerVenteHorsCaisseLigne(array $ligne, Client $client, Utilisateur $auteur): array
    {
        /** @var Produit $produit */
        $produit = $ligne['produit'];
        $quantite = $ligne['quantite'];

        $prixHT = (float) $produit->prix_vente;
        $prixTTC = (float) ($produit->prix_vente_TTC ?? $prixHT * 1.16);
        $tauxTVA = (float) ($produit->tva ?? 16);

        $succursaleId = $ligne['succursale_id'];
        $stock = $ligne['stock'];

        $facture = Facture::create([
            'client_id' => $client->id,
            'utilisateur_id' => $auteur->id,
            'succursale_id' => $succursaleId,
            'caisse_id' => null,
            'devise_id' => $produit->devise_id,
            'date_facture' => now(),
            'statut' => 'EN_ATTENTE_PAIEMENT',
            'type_facture' => 'VENTE',
            'sous_total' => $prixHT * $quantite,
            'total_ht' => $prixHT * $quantite,
            'taux_tva' => $tauxTVA,
            'total_tva' => $prixHT * $quantite * ($tauxTVA / 100),
            'total_ttc' => $prixTTC * $quantite,
            'montant_du' => $prixTTC * $quantite,
            'reste_a_payer' => $prixTTC * $quantite,
            'notes' => "Souscription DSA — produit partenaire #{$ligne['partenaire_id']}",
            'metadata' => [
                'source' => 'DSA_SOUSCRIPTION_HORS_CAISSE',
                'partenaire_id' => $ligne['partenaire_id'],
                'caisse_id_prevue' => null,
                'hors_caisse' => true,
            ],
        ]);

        // IMEI réservés pour CETTE facture (statut RESERVE), marqués vendus à la finalisation.
        $imeiIds = $ligne['imei_ids']
            ? $this->pos(fn () => $this->imeiService->reserverImeisPourFacture(
                $produit->id, $succursaleId, $quantite, $facture->id, $ligne['imei_ids']
            ))
            : [];

        $ligneFacture = LigneFacture::create([
            'facture_id' => $facture->id,
            'produit_id' => $produit->id,
            'stock_succursale_id' => $stock?->id,
            'quantite' => $quantite,
            'prix_unitaire_ht' => $prixHT,
            'prix_unitaire_ttc' => $prixTTC,
            'total_ht' => $prixHT * $quantite,
            'total_ttc' => $prixTTC * $quantite,
            'imeis_utilises' => $imeiIds,
            'metadata' => [                          // ✅ NOUVEAU
                'est_partenaire' => true,
                'partenaire_id' => $ligne['partenaire_id'],
            ],
        ]);

        // Réservation quantitative (la sortie de stock a lieu à la finalisation).
        $stock?->increment('quantite_reserve', $quantite);

        return [
            'produit_nom' => $produit->nom,
            'quantite' => $quantite,
            'facture_id' => $facture->id,
            'facture_ref' => $facture->reference,
            'montant_total' => $prixTTC * $quantite,
            'partenaire_id' => $ligne['partenaire_id'],
            'statut' => 'EN_ATTENTE_PAIEMENT',
            'circuit' => 'HORS_CAISSE',
            'imei_ids' => $imeiIds,
            'activations_sim' => $this->enregistrerCartesSim($ligne, $client, $auteur, $facture->id, $ligneFacture->id),
        ];
    }

    /** @return list<array{id: int, reference: string, numero_telephone: string, statut: string, date: string}> */
    private function enregistrerCartesSim(array $ligne, Client $client, Utilisateur $auteur, int $factureId, ?int $ligneFactureId): array
    {
        $creees = [];
        if (empty($ligne['cartes_sim'])) return $creees; // SIM seront ajoutées plus tard

        foreach ($ligne['cartes_sim'] as $carte) {
            $activation = $this->sim->enregistrer($client, $carte, $auteur, [
                'produit_id' => $ligne['produit']->id,
                'facture_id' => $factureId,
                'ligne_facture_id' => $ligneFactureId,
            ]);

            $creees[] = [
                'id' => $activation->id,
                'reference' => $activation->reference,
                'numero_telephone' => $activation->numero_telephone,
                'statut' => $activation->statut,
                'date' => $activation->date_statut->toDateString(),
            ];
        }

        return $creees;
    }

    /* ─── COMMANDE ─── */

    private function executerCommande(array $lignes, SouscriptionRequest $dto, Client $client): array
    {
        $standards = array_values(array_filter($lignes, fn ($l) => ! $l['est_partenaire']));
        $partenaires = array_values(array_filter($lignes, fn ($l) => $l['est_partenaire']));

        $resultats = [
            'type' => 'COMMANDE',
            'commandes' => [],
            'commandes_hors_caisse' => [],
            'commande_id' => null,
            'commande_ref' => null,
            'total_commandes' => 0,
            'total_hors_caisse' => 0,
        ];

        $dateFinRecurrence = $dto->calculerDateFinRecurrence();

        if ($standards) {
            $panier = array_map(fn ($l) => [
                'produit_id' => $l['produit']->id,
                'quantite' => $l['quantite'],
                'prix_unitaire' => (float) $l['produit']->prix_vente,
            ], $standards);

            $commande = $this->pos(fn () => $this->commandeService->creerCommande($client, $panier, [
                'mode_livraison' => $dto->modeLivraison ?? 'RETRAIT_MAGASIN',
                'adresse_livraison' => $dto->adresseLivraison,
                'telephone_livraison' => $dto->telephoneLivraison ?? $client->telephone,
                'date_livraison_souhaitee' => $dto->dateLivraisonSouhaitee,
                'est_recurrente' => $dto->estRecurrente,
                'recurrence_type' => $dto->recurrenceType,
                'recurrence_intervalle' => $dto->recurrenceIntervalle,
                'recurrence_date_fin' => $dateFinRecurrence,
                'recurrence_nb_occurrences' => $dto->recurrenceNbOccurrences,
                'notes' => 'Souscription DSA — panier standard',
                'metadata' => [
                    'source' => 'DSA_SOUSCRIPTION_STANDARD',
                    'recurrence_calculee' => $this->recurrence($dto, $dateFinRecurrence),
                ],
            ]));

            $resultats['commande_id'] = $commande->id;
            $resultats['commande_ref'] = $commande->reference;
            $resultats['total_commandes'] = $commande->total;
        }

        foreach ($partenaires as $l) {
            $commande = $this->creerCommandeHorsCaisseLigne($l, $dto, $client, $dateFinRecurrence);
            $resultats['commandes_hors_caisse'][] = $commande;
            $resultats['total_hors_caisse'] += $commande['montant_total'];
        }

        $resultats['message'] = count($standards).' commande(s) standard + '.count($partenaires).' commande(s) partenaire(s).';

        return $resultats;
    }

    private function creerCommandeHorsCaisseLigne(array $ligne, SouscriptionRequest $dto, Client $client, ?string $dateFinRecurrence): array
    {
        /** @var Produit $produit */
        $produit = $ligne['produit'];
        $prixUnitaire = (float) $produit->prix_vente;
        $sousTotal = $prixUnitaire * $ligne['quantite'];

        $commande = CommandeClient::create([
            'client_id' => $client->id,
            'statut' => 'EN_ATTENTE_PAIEMENT',
            'statut_logistique' => 'EN_ATTENTE',
            'sous_total' => $sousTotal,
            'remise' => 0,
            'frais_livraison' => 0,
            'total' => $sousTotal,
            'mode_livraison' => $dto->modeLivraison ?? 'RETRAIT_MAGASIN',
            'adresse_livraison' => $dto->adresseLivraison,
            'telephone_livraison' => $dto->telephoneLivraison ?? $client->telephone,
            'date_livraison_souhaitee' => $dto->dateLivraisonSouhaitee,
            'est_recurrente' => $dto->estRecurrente,
            'recurrence_type' => $dto->recurrenceType,
            'recurrence_intervalle' => $dto->recurrenceIntervalle,
            'recurrence_date_fin' => $dateFinRecurrence,
            'recurrence_nb_occurrences' => $dto->recurrenceNbOccurrences,
            'notes' => "Souscription DSA — produit partenaire #{$ligne['partenaire_id']} (hors-caisse)",
            'date_commande' => now(),
            'metadata' => [
                'source' => 'DSA_SOUSCRIPTION_HORS_CAISSE',
                'partenaire_id' => $ligne['partenaire_id'],
                'stock_initial' => $ligne['stock_disponible'],
                'recurrence_calculee' => $this->recurrence($dto, $dateFinRecurrence),
            ],
        ]);

        LigneCommande::create([
            'commande_id' => $commande->id,
            'produit_id' => $produit->id,
            'quantite' => $ligne['quantite'],
            'prix_unitaire' => $prixUnitaire,
            'remise_ligne' => 0,
            'total' => $sousTotal,
        ]);

        return [
            'produit_nom' => $produit->nom,
            'quantite' => $ligne['quantite'],
            'commande_id' => $commande->id,
            'commande_ref' => $commande->reference,
            'montant_total' => $sousTotal,
            'stock_disponible' => $ligne['stock_disponible'],
            'quantite_a_commander' => max(0, $ligne['quantite'] - $ligne['stock_disponible']),
            'partenaire_id' => $ligne['partenaire_id'],
            'statut' => $commande->statut,
            'circuit' => 'HORS_CAISSE',
            'date_livraison_souhaitee' => $commande->date_livraison_souhaitee?->toDateString(),
            'est_recurrente' => $commande->est_recurrente,
            'recurrence_date_fin' => $commande->recurrence_date_fin?->toDateString(),
            'recurrence_nb_occurrences' => $commande->recurrence_nb_occurrences,
        ];
    }

    private function recurrence(SouscriptionRequest $dto, ?string $dateFin): array
    {
        return [
            'date_debut' => $dto->dateLivraisonSouhaitee,
            'date_fin' => $dateFin,
            'nb_occurrences' => $dto->recurrenceNbOccurrences,
            'intervalle' => $dto->recurrenceIntervalle,
            'type' => $dto->recurrenceType,
        ];
    }

    /* ═══════════════════════════════════════════════════════════
       3. IDENTIFICATION DES PRODUITS (vente)
       ═══════════════════════════════════════════════════════════ */

    /**
     * Contrôles propres à la vente, AVANT toute création de facture :
     * stock suffisant, IMEI en stock (électronique), cartes SIM (CARTE_SIM).
     */
    private function identifierLignes(array $lignes, int $succursaleId): array
    {
        $tousImeis = [];
        $tousNumerosSim = [];

        foreach ($lignes as $i => $l) {
            /** @var Produit $produit */
            $produit = $l['produit'];

            if (! $l['suffisant']) {
                throw ValidationException::withMessages([
                    'items' => "Stock insuffisant pour '{$produit->nom}' (disponible : {$l['stock_disponible']}, demandé : {$l['quantite']}).",
                ]);
            }

            switch ($this->exigenceProduit($produit)) {
                case self::EXIGENCE_IMEI:
                    if (! $produit->gere_imei) {
                        throw ValidationException::withMessages([
                            'items' => "« {$produit->nom} » est un produit électronique sans gestion IMEI : activer gere_imei sur la fiche produit.",
                        ]);
                    }

                    $numeros = $this->normaliserImeis($produit, $l['item'], $l['quantite']);
                    $l['imei_ids'] = $this->resoudreImeis($produit, $succursaleId, $numeros);
                    array_push($tousImeis, ...$numeros);
                    break;

                case self::EXIGENCE_CARTE_SIM:
                    $l['cartes_sim'] = $this->normaliserCartesSimOptionnel($produit, $l['item'], $l['quantite']);
                    array_push($tousNumerosSim, ...array_column($l['cartes_sim'], 'numero_telephone'));
                    break;
            }

            $lignes[$i] = $l;
        }

        if (count($tousImeis) !== count(array_unique($tousImeis))) {
            throw ValidationException::withMessages(['items' => 'Un même IMEI est renseigné plusieurs fois dans le panier.']);
        }

        if ($tousNumerosSim) {
            if (count($tousNumerosSim) !== count(array_unique($tousNumerosSim))) {
                throw ValidationException::withMessages(['items' => 'Un même numéro de carte SIM est renseigné plusieurs fois dans le panier.']);
            }

            $this->sim->exigerNumerosLibres($tousNumerosSim);
        }

        return $lignes;
    }
    
    private function normaliserCartesSimOptionnel(Produit $produit, array $item, int $quantite): array
    {
        $cartes = array_values((array) ($item['cartes_sim'] ?? []));
        if (! $cartes) return [];
        return $this->normaliserCartesSim($produit, $item, $quantite);
    }

    /** @return list<string> */
    private function normaliserImeis(Produit $produit, array $item, int $quantite): array
    {
        $imeis = collect($item['imeis'] ?? [])
            ->map(fn ($v) => trim((string) $v))
            ->filter(fn ($v) => $v !== '')
            ->values()
            ->all();

        if (count($imeis) !== $quantite) {
            $fournis = count($imeis);

            throw ValidationException::withMessages([
                'items' => "« {$produit->nom} » : {$quantite} IMEI en stock à renseigner ({$fournis} fourni(s)).",
            ]);
        }

        foreach ($imeis as $imei) {
            if (! preg_match('/^\d{15,17}$/', $imei)) {
                throw ValidationException::withMessages(['items' => "« {$produit->nom} » : IMEI invalide ({$imei})."]);
            }
        }

        if (count($imeis) !== count(array_unique($imeis))) {
            throw ValidationException::withMessages(['items' => "« {$produit->nom} » : un même IMEI est renseigné plusieurs fois."]);
        }

        return $imeis;
    }

    /**
     * Les numéros doivent être des IMEI de ce produit, de cette succursale, et EN_STOCK.
     *
     * @param  list<string>  $numeros
     * @return list<int> identifiants des IMEI (verrouillés pour la transaction en cours)
     */
    private function resoudreImeis(Produit $produit, int $succursaleId, array $numeros): array
    {
        $imeis = ProduitImei::query()
            ->where('produit_id', $produit->id)
            ->where('succursale_id', $succursaleId)
            ->whereIn('numero_imei', $numeros)
            ->lockForUpdate()
            ->get();

        $inconnus = array_values(array_diff($numeros, $imeis->pluck('numero_imei')->all()));

        if ($inconnus) {
            throw ValidationException::withMessages([
                'items' => "« {$produit->nom} » : IMEI introuvable(s) dans cette agence : ".implode(', ', $inconnus),
            ]);
        }

        $indisponibles = $imeis->filter(fn (ProduitImei $i) => $i->statut !== ProduitImei::STATUT_EN_STOCK);

        if ($indisponibles->isNotEmpty()) {
            $detail = $indisponibles
                ->map(fn (ProduitImei $i) => $i->numero_imei.' ('.$i->libelle_statut.')')
                ->implode(', ');

            throw ValidationException::withMessages([
                'items' => "« {$produit->nom} » : IMEI qui ne sont plus en stock : {$detail}",
            ]);
        }

        return $imeis->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<array{numero_telephone: string, date: string, statut: string}> */
    private function normaliserCartesSim(Produit $produit, array $item, int $quantite): array
    {
        $cartes = array_values((array) ($item['cartes_sim'] ?? []));

        if (count($cartes) !== $quantite) {
            $fournies = count($cartes);

            throw ValidationException::withMessages([
                'items' => "« {$produit->nom} » : {$quantite} carte(s) SIM à renseigner ({$fournies} fournie(s)).",
            ]);
        }

        $normalisees = [];

        foreach ($cartes as $i => $carte) {
            try {
                $normalisees[] = ActivationSimService::normaliserCarte((array) $carte);
            } catch (ValidationException $e) {
                $rang = $i + 1;
                $detail = collect($e->errors())->flatten()->first();

                throw ValidationException::withMessages(['items' => "« {$produit->nom} » carte n°{$rang} : {$detail}"]);
            }
        }

        $numeros = array_column($normalisees, 'numero_telephone');

        if (count($numeros) !== count(array_unique($numeros))) {
            throw ValidationException::withMessages(['items' => "« {$produit->nom} » : un même numéro de carte SIM est renseigné plusieurs fois."]);
        }

        return $normalisees;
    }

    /* ═══════════════════════════════════════════════════════════
       4. ÉPARGNE
       ═══════════════════════════════════════════════════════════ */

    /** Avec partenaire : compte EN_ATTENTE + demande d'ouverture + dossier KYC. Sans partenaire : ouverture immédiate. */
    private function souscrireEpargne(SouscriptionRequest $dto, Client $client, Utilisateur $auteur, int $succursaleId): array
    {
        $produit = ProduitEpargne::findOrFail($dto->idProduit);

        if (! $this->produitEpargneActif($produit)) {
            throw ValidationException::withMessages(['id_produit' => 'Ce produit est inactif ou hors période de validité.']);
        }

        $partenaireId = $this->resoudrePartenaire('EPARGNE', $produit->id, $dto->idPartenaire);

        $existe = CompteEpargne::where('client_id', $client->id)
            ->where('produit_epargne_id', $produit->id)
            ->whereIn('statut', ['OUVERT', 'EN_ATTENTE'])
            ->exists();

        if ($existe) {
            throw ValidationException::withMessages(['id_produit' => 'Un compte existe déjà pour ce produit (OUVERT ou EN_ATTENTE).']);
        }

        $montantInitial = (float) ($dto->montantInitial ?? 0);

        if ($produit->solde_minimum && $montantInitial < (float) $produit->solde_minimum) {
            throw ValidationException::withMessages([
                'montant_initial' => "Solde initial ({$montantInitial}) < minimum ({$produit->solde_minimum}).",
            ]);
        }

        $compte = CompteEpargne::create([
            'client_id' => $client->id,
            'produit_epargne_id' => $produit->id,
            'devise_id' => $produit->devise_id,
            'agent_dsa_id' => $client->agent_dsa_id,
            'succursale_id' => $succursaleId,
            'solde' => $montantInitial,
            'solde_bloque' => 0,
            'statut' => 'EN_ATTENTE',
            'date_ouverture' => now()->toDateString(),
            'created_by' => $auteur->id,
        ]);

        if ($partenaireId === null) {
            $compte->update([
                'statut' => 'OUVERT',
                'numero_compte' => CompteEpargne::genererNumero($produit->code ?? 'EP'),
            ]);

            return [
                'type_operation' => 'COMPTE_EPARGNE',
                'circuit' => 'STANDARD',
                'statut' => 'OUVERT',
                'compte_id' => $compte->id,
                'numero_compte' => $compte->numero_compte,
                'produit_nom' => $produit->nom,
                'solde_initial' => $montantInitial,
                'partenaire_id' => null,
                'kyc_requis' => false,
                'message' => "Compte d'épargne créé et ouvert : {$compte->numero_compte}",
            ];
        }

        $demande = $this->creerDemandeOuvertureEpargne($client, $compte, $produit, $partenaireId, $auteur);

        return [
            'type_operation' => 'COMPTE_EPARGNE',
            'circuit' => 'AVEC_KYC',
            'statut' => 'EN_ATTENTE_KYC',
            'compte_id' => $compte->id,
            'numero_compte' => null,
            'produit_nom' => $produit->nom,
            'solde_initial' => $montantInitial,
            'partenaire_id' => $partenaireId,
            'demande_id' => $demande->id,
            'demande_ref' => $demande->reference,
            'demande_statut' => $demande->statut,
            'kyc_requis' => true,
            'regles_kyc' => $this->reglesKyc($partenaireId, 'EPARGNE', $produit->id)->all(),
            'evaluation_kyc' => $this->evaluerKyc($client, $partenaireId, 'EPARGNE', $produit->id),
            'message' => 'Compte épargne créé en attente. Un dossier KYC doit être complété et validé avant ouverture.',
        ];
    }

    private function creerDemandeOuvertureEpargne(
        Client $client,
        CompteEpargne $compte,
        ProduitEpargne $produit,
        int $partenaireId,
        Utilisateur $auteur,
    ): Demande {
        $workflow = app(\App\Services\Client_Kyc\WorkflowService::class);
        $kycService = app(\App\Services\Client_Kyc\KycService::class);

        $demande = $workflow->creer('OUVERTURE_COMPTE', [
            'client_id' => $client->id,
            'agent_dsa_id' => $client->agent_dsa_id,
            'partenaire_id' => $partenaireId,
            'produit_dsa_id' => null,
            'payload' => [
                'type_produit' => 'EPARGNE',
                'produit_epargne_id' => $produit->id,
                'compte_epargne_id' => $compte->id,
                'montant_initial' => $compte->solde,
            ],
        ], $auteur);

        $kycService->ouvrirDossier($client, $auteur, $auteur->agentDsa, null);

        return $demande;
    }

    /** Actif ET dans sa période de validité (le modèle ne fournit pas estActif()). */
    private function produitEpargneActif(ProduitEpargne $produit): bool
    {
        if (! $produit->actif) {
            return false;
        }

        $aujourdhui = today();

        return ! ($produit->date_debut_validite && $produit->date_debut_validite->gt($aujourdhui))
            && ! ($produit->date_fin_validite && $produit->date_fin_validite->lt($aujourdhui));
    }

    /* ═══════════════════════════════════════════════════════════
       5. FINALISATION DES VENTES
       ═══════════════════════════════════════════════════════════ */

    /** Propriétaire de la vente, ou superviseur de souscriptions. */
    private function exigerProprietaire(Facture $facture, Utilisateur $auteur): void
    {
        if ((int) $facture->utilisateur_id === (int) $auteur->id || $auteur->hasPermission('dsa.souscriptions.superviser')) {
            return;
        }

        abort(403, 'Cette vente ne vous appartient pas.');
    }

    /** Circuit caisse : tout (stock, IMEI vendus, caisse, campagne) est géré par le POS. */
    private function finaliserCaisse(Facture $facture, string $modePaiement, ?float $montant, ?string $notes): array
    {
        if (! in_array($modePaiement, ['ESPECES', 'MOBILE_MONEY'], true)) {
            throw ValidationException::withMessages([
                'mode_paiement' => "Le mode « {$modePaiement} » n'est pas pris en charge pour une vente en caisse (ESPECES ou MOBILE_MONEY).",
            ]);
        }

        $resultat = $this->pos(fn () => $this->posService->payerVente($facture->id, array_filter([
            'mode_paiement' => $modePaiement,
            'montant' => $montant,
            'notes' => $notes,
        ], fn ($v) => $v !== null)));

        return array_merge([
            'circuit' => 'CAISSE',
            'facture_id' => $facture->id,
            'facture_ref' => $facture->reference,
        ], $resultat);
    }

    private function finaliserHorsCaisse(
        Facture $facture,
        string $modePaiement,
        ?float $montant,
        ?string $notes,
        Utilisateur $auteur
    ): array {
        $total = (float) $facture->total_ttc;

        if ($montant !== null && $montant + 0.01 < $total) {
            throw ValidationException::withMessages([
                'montant' => 'Le montant est inférieur au total de la facture.',
            ]);
        }

        $facture->load('lignes.produit');

        // ❌ NE PLUS SORTIR LE STOCK ICI
        // $this->sortirStockHorsCaisse($facture, $auteur);

        // ✅ Marquer pour sortie différée à la livraison
        $this->marquerPourSortieDifferee($facture, $this->construirePlanDepuisLignesFacture($facture));

        $paiement = Paiement::create([
            'reference' => Paiement::genererReference(),
            'facture_id' => $facture->id,
            'client_id' => $facture->client_id,
            'caisse_id' => null,
            'utilisateur_id' => $auteur->id,
            'mode_paiement' => $modePaiement,
            'montant' => $montant ?? $total,
            'montant_rendu' => 0,
            'date_paiement' => now(),
            'statut' => 'COMPLET',
            'notes' => $notes ?? 'Paiement finalisation — vente hors-caisse (sortie différée)',
            'details_paiement' => [
                'circuit' => 'HORS_CAISSE',
                'source' => 'DSA_SOUSCRIPTION',
                'sortie_differee' => true,
            ],
        ]);

        $facture->update([
            'statut' => 'PAYEE',
            'date_paiement' => now(),
            'montant_regle' => $montant ?? $total,
            'montant_du' => 0,
            'reste_a_payer' => 0,
        ]);

        app(CampagneOperationTracker::class)->trackerVenteFacture($facture->refresh(), $auteur);

        // ✅ Préparer la livraison si mode livraison
        app(\App\Services\LivraisonDsaService::class)->preparerApresPaiement($facture->refresh(), $auteur);

        return [
            'circuit' => 'HORS_CAISSE',
            'facture_id' => $facture->id,
            'facture_ref' => $facture->reference,
            'statut' => 'PAYEE',
            'total' => $total,
            'montant_regle' => $montant ?? $total,
            'caisse_id' => null,
            'caisse_nom' => 'Hors-caisse (partenaire)',
            'sortie_differee' => true,
            'paiement' => [
                'id' => $paiement->id,
                'reference' => $paiement->reference,
                'mode_paiement' => $modePaiement,
                'montant' => $montant ?? $total,
            ],
            'message' => "Vente hors-caisse finalisée — facture {$facture->reference} payée. Stock à sortir à la livraison.",
        ];
    }
    /**
     * Sortie de stock d'une facture hors-caisse. Produit à IMEI : les lots FIFO consommés sont déduits des IMEI
     * réservés, puis ceux-ci sont marqués vendus (même logique que la caisse).
     */
    private function sortirStockHorsCaisse(Facture $facture, Utilisateur $auteur): void
    {
        foreach ($facture->lignes as $ligne) {
            $stock = StockSuccursale::where('succursale_id', $facture->succursale_id)
                ->where('produit_id', $ligne->produit_id)
                ->lockForUpdate()
                ->first();

            if (! $stock) {
                throw ValidationException::withMessages(['stock' => "Aucun stock enregistré pour '{$ligne->produit->nom}'."]);
            }

            if ($stock->quantite_reserve < $ligne->quantite) {
                throw ValidationException::withMessages([
                    'stock' => "Réservation insuffisante pour '{$ligne->produit->nom}' (réservé : {$stock->quantite_reserve}, demandé : {$ligne->quantite}).",
                ]);
            }

            $options = [
                'demande_parent_id' => $facture->id,
                'reference_document' => $facture->reference,
                'raison' => "Finalisation vente hors-caisse — {$facture->reference}",
                'type_expedition' => 'DSA_SOUSCRIPTION_HORS_CAISSE',
                'responsable_id' => $auteur->id,
                'metadata' => [
                    'source' => 'DSA_SOUSCRIPTION_HORS_CAISSE',
                    'facture_id' => $facture->id,
                    'ligne_facture_id' => $ligne->id,
                ],
            ];

            $imeiIds = $ligne->imeis_utilises ?? [];

            if (is_string($imeiIds)) {
                $imeiIds = json_decode($imeiIds, true) ?? [];
            }

            $imeiIds = collect((array) $imeiIds)->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();

            if (! $imeiIds) {
                $this->pos(fn () => $stock->expedier($ligne->quantite, $options));
                continue;
            }

            if (count($imeiIds) !== (int) $ligne->quantite) {
                throw ValidationException::withMessages([
                    'stock' => "« {$ligne->produit->nom} » : ".count($imeiIds)." IMEI pour {$ligne->quantite} unité(s) vendue(s).",
                ]);
            }

            $imeis = ProduitImei::whereIn('id', $imeiIds)
                ->where('produit_id', $ligne->produit_id)
                ->where('succursale_id', $facture->succursale_id)
                ->where('statut', ProduitImei::STATUT_RESERVE)
                ->where('facture_id', $facture->id)
                ->lockForUpdate()
                ->get();

            if ($imeis->count() !== count($imeiIds)) {
                throw ValidationException::withMessages([
                    'stock' => "« {$ligne->produit->nom} » : certains IMEI ne sont plus réservés pour cette facture.",
                ]);
            }

            foreach ($imeis as $imei) {
                if (! $imei->lot_stock_id) {
                    throw ValidationException::withMessages([
                        'stock' => "L'IMEI {$imei->numero_imei} n'est associé à aucun lot.",
                    ]);
                }
            }

            $options['lots_fifo'] = $imeis
                ->groupBy('lot_stock_id')
                ->map(fn ($groupe, $lotId) => ['lot_stock_id' => (int) $lotId, 'quantite' => $groupe->count()])
                ->values()
                ->all();
            $options['metadata']['imei_ids'] = $imeiIds;

            $mouvement = $this->pos(fn () => $stock->expedier($ligne->quantite, $options));

            $this->pos(fn () => $this->imeiService->verifierImeisApresSortie($imeiIds, $mouvement));
            $this->pos(fn () => $this->imeiService->marquerImeisVendus(
                $imeiIds, $mouvement, $facture->id, (float) $ligne->prix_unitaire_ttc
            ));
        }
    }


    /* ═══════════════════════════════════════════════════════════
       6. KYC DU PARTENAIRE
       ═══════════════════════════════════════════════════════════ */

    /** @return Collection<int, array{type_document: string, obligatoire: bool, validite_jours: ?int}> */
    public function reglesKyc(int $partenaireId, string $typeProduit, int $produitId): Collection
    {
        return RegleKycPartenaire::query()
            ->where('partenaire_id', $partenaireId)
            ->where('actif', true)
            ->applicablesA($typeProduit, $produitId)
            ->get()
            ->groupBy('type_document')
            ->map(function (Collection $groupe, $type) {
                $jours = $groupe->pluck('validite_jours')->filter()->min();

                return [
                    'type_document' => (string) $type,
                    'obligatoire' => $groupe->contains(fn ($r) => (bool) $r->obligatoire),
                    'validite_jours' => $jours ? (int) $jours : null,
                ];
            })
            ->values();
    }

    /**
     * Le KYC est exigé par le PARTENAIRE du produit (aucune règle = aucune exigence).
     *
     * @return array{requis: bool, conforme: bool, manquantes: array, expirees: array, a_valider: array}
     */
    public function evaluerKyc(Client $client, ?int $partenaireId, string $typeProduit, int $produitId): array
    {
        $vide = ['requis' => false, 'conforme' => true, 'manquantes' => [], 'expirees' => [], 'a_valider' => []];

        if (! $partenaireId) {
            return $vide;
        }

        $regles = $this->reglesKyc($partenaireId, $typeProduit, $produitId)->where('obligatoire', true);

        if ($regles->isEmpty()) {
            return $vide;
        }

        $pieces = KycPiece::query()
            ->whereHas('dossier', fn ($q) => $q->where('client_id', $client->id)->where('statut', '!=', 'REJETE'))
            ->where('statut', '!=', 'REJETE')
            ->get();

        $aSignature = KycDossier::where('client_id', $client->id)
            ->where('statut', '!=', 'REJETE')
            ->whereNotNull('signature_ref')
            ->exists();

        $identite = config('dsa_workflow.kyc_defaut.pieces_identite', self::PIECES_IDENTITE);
        $manquantes = $expirees = $aValider = [];

        foreach ($regles as $regle) {
            $type = $regle['type_document'];

            if ($type === 'SIGNATURE') {
                if (! $aSignature) {
                    $manquantes[] = $type;
                }
                continue;
            }

            $candidates = $type === 'IDENTITE'
                ? $pieces->whereIn('type_document', $identite)
                : $pieces->where('type_document', $type);

            if ($candidates->isEmpty()) {
                $manquantes[] = $type;
                continue;
            }

            $recevables = $candidates->filter(fn ($p) => $this->pieceRecevable($p, $regle['validite_jours']));

            if ($recevables->isEmpty()) {
                $expirees[] = $type;
                continue;
            }

            if (! $recevables->contains('statut', 'VALIDE')) {
                $aValider[] = $type;
            }
        }

        return [
            'requis' => true,
            'conforme' => ! $manquantes && ! $expirees && ! $aValider,
            'manquantes' => $manquantes,
            'expirees' => $expirees,
            'a_valider' => $aValider,
        ];
    }

    private function exigerKyc(Client $client, ?int $partenaireId, string $typeProduit, int $produitId): void
    {
        $evaluation = $this->evaluerKyc($client, $partenaireId, $typeProduit, $produitId);

        if ($evaluation['conforme']) {
            return;
        }

        $messages = [];

        if ($evaluation['manquantes']) {
            $messages[] = 'Documents KYC manquants : '.implode(', ', $evaluation['manquantes']);
        }
        if ($evaluation['expirees']) {
            $messages[] = 'Documents KYC expirés ou hors durée de validité : '.implode(', ', $evaluation['expirees']);
        }
        if ($evaluation['a_valider']) {
            $messages[] = 'Documents KYC en attente de validation : '.implode(', ', $evaluation['a_valider']);
        }

        throw ValidationException::withMessages(['kyc_produit' => $messages]);
    }

    /** Non expirée, et dans la durée de validité du partenaire (depuis la validation, sinon le dépôt). */
    private function pieceRecevable(KycPiece $piece, ?int $validiteJours): bool
    {
        if ($piece->date_expiration && Carbon::parse($piece->date_expiration)->endOfDay()->isPast()) {
            return false;
        }

        if ($validiteJours) {
            $reference = $piece->validee_at ?? $piece->created_at;

            if ($reference && Carbon::parse($reference)->addDays($validiteJours)->isPast()) {
                return false;
            }
        }

        return true;
    }

    /* ═══════════════════════════════════════════════════════════
       7. OUTILS
       ═══════════════════════════════════════════════════════════ */

    /**
     * Les services POS / commande / stock signalent leurs erreurs métier par une \Exception « nue » au message
     * lisible : on les convertit en erreur 422. Toute autre exception (SQL, bug...) remonte telle quelle
     * et reste journalisée.
     */
    private function pos(callable $action): mixed
    {
        try {
            return $action();
        } catch (\Exception $e) {
            if ($e::class === \Exception::class) {
                throw new SouscriptionException($e->getMessage(), 0, $e);
            }

            throw $e;
        }
    }

    private function caisseOuverte(Utilisateur $auteur): int
    {
        $caisse = Caisses::where('succursale_id', $auteur->succursale_id)
            ->where('statut', 'OUVERTE')
            ->where('type_caisse', 'PHYSIQUE')
            ->where('categorie', '!=', 'COFFRE')
            ->orderByDesc('id')
            ->first();

        if ($caisse) {
            return $caisse->id;
        }

        $coffre = Caisses::where('succursale_id', $auteur->succursale_id)
            ->where('statut', 'OUVERTE')
            ->where('categorie', 'COFFRE')
            ->first();

        $sousCaisse = $coffre?->secondairePhysique();

        if ($sousCaisse && $sousCaisse->statut === 'OUVERTE') {
            return $sousCaisse->id;
        }

        throw ValidationException::withMessages(['caisse_id' => 'Aucune caisse physique ouverte pour la vente.']);
    }

    private function construirePlanDepuisLignesFacture(Facture $facture): array
    {
        $plan = [];
        foreach ($facture->lignes as $ligne) {
            $produit = $ligne->produit;
            if (! $produit) continue;

            $estPartenaire = (bool) ($ligne->metadata['est_partenaire'] ?? false);

            $plan[] = [
                'ligne_facture_id' => $ligne->id,
                'produit_id' => $produit->id,
                'produit_nom' => $produit->nom,
                'quantite' => (int) $ligne->quantite,
                'est_partenaire' => $estPartenaire,
                'partenaire_id' => $ligne->metadata['partenaire_id'] ?? null,
                'imei_ids' => $ligne->imeis_utilises ?? [],
                'succursale_id' => $facture->succursale_id,
            ];
        }
        return $plan;
    }

    // Dans SouscriptionService

    /**
     * Prépare la sortie de stock à effectuer plus tard (à la livraison).
     * Enregistre dans les metadata de la facture les infos nécessaires
     * pour que la livraison puisse refaire EXACTEMENT le même travail.
     */
    private function marquerPourSortieDifferee(Facture $facture, array $plan): void
    {
        $facture->update([
            'metadata' => array_merge($facture->metadata ?? [], [
                'sortie_differee' => true,
                'plan_sortie' => $plan,
            ]),
        ]);
    }
}