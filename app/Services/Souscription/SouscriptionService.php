<?php

namespace App\Services\Souscription;

use App\DTO\SouscriptionRequest;
use App\Models\Caisses;
use App\Models\Client;
use App\Models\CompteEpargne;
use App\Models\Demande;
use App\Models\Facture;
use App\Models\Kyc\KycDossier;
use App\Models\Kyc\KycPiece;
use App\Models\LigneFacture;
use App\Models\Paiement;
use App\Models\Partenaire\PartenaireProduit;
use App\Models\Produit;
use App\Models\ProduitImei;
use App\Models\ProduitEpargne;
use App\Models\StockSuccursale;
use App\Models\Utilisateur;
use App\Models\Kyc\RegleKycPartenaire;
use App\Services\POSService;
use App\Services\Campagne\CampagneOperationTracker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class SouscriptionService
{
    public function __construct(
        private POSService $posService,
    ) {}

    public function souscrire(SouscriptionRequest $dto, Utilisateur $auteur): array
    {
        return DB::transaction(function () use ($dto, $auteur) {
            $client = Client::findOrFail($dto->clientId);

            return match ($dto->typeProduit) {
                'STOCK'   => $this->souscrireStock($dto, $client, $auteur),
                'EPARGNE' => $this->souscrireEpargne($dto, $client, $auteur),
                default   => throw ValidationException::withMessages([
                    'type_produit' => 'Type inconnu.',
                ]),
            };
        });
    }

    /* ═══════════════════════════════════════════════════════════
       FINALISER VENTE — paiement + sortie FIFO + caisse + écriture
       ═══════════════════════════════════════════════════════════ */

    public function finaliserVente(
        int $factureId,
        string $modePaiement,
        ?float $montant,
        ?string $notes,
        Utilisateur $auteur
    ): array {
        return DB::transaction(function () use ($factureId, $modePaiement, $montant, $notes, $auteur) {
            $facture = Facture::with(['lignes.produit', 'client'])
                ->lockForUpdate()
                ->findOrFail($factureId);

            if (! in_array($facture->statut, ['BROUILLON', 'VALIDEE', 'EN_ATTENTE_PAIEMENT'], true)) {
                throw ValidationException::withMessages([
                    'statut' => "Cette facture ne peut pas être finalisée (statut actuel : {$facture->statut}).",
                ]);
            }

            $estHorsCaisse = (bool) ($facture->metadata['hors_caisse'] ?? false)
                || ($facture->metadata['source'] ?? null) === 'DSA_SOUSCRIPTION_HORS_CAISSE';

            $result = $estHorsCaisse
                ? $this->finaliserVenteHorsCaisse($facture, $modePaiement, $montant, $notes, $auteur)
                : $this->finaliserVenteStandard($facture, $modePaiement, $montant, $notes, $auteur);

            // Campagne : l'enregistrement se fait dans POSService (validerPaiementEspeces
            // et finaliserPaiementMobileMoney) pour les ventes standard, et une seule fois.
            // On ne duplique PAS l'appel ici pour éviter le double comptage.
            return $result;
        });
    }

    /**
     * Finalisation HORS-CAISSE (produit partenaire) :
     * pas de caisse, pas d'écriture, MAIS sortie FIFO obligatoire.
     */
    private function finaliserVenteHorsCaisse(
        Facture $facture,
        string $modePaiement,
        ?float $montant,
        ?string $notes,
        Utilisateur $auteur
    ): array {
        $facture->load(['lignes.produit']);

        // 1. Paiement sans caisse
        $paiement = Paiement::create([
            'reference'        => Paiement::genererReference(),
            'facture_id'       => $facture->id,
            'client_id'        => $facture->client_id,
            'caisse_id'        => null,
            'utilisateur_id'   => $auteur->id,
            'mode_paiement'    => $modePaiement,
            'montant'          => $montant ?? $facture->total_ttc,
            'montant_rendu'    => 0,
            'date_paiement'    => now(),
            'statut'           => 'COMPLET',
            'notes'            => $notes ?? 'Paiement finalisation — vente hors-caisse',
            'details_paiement' => [
                'circuit' => 'HORS_CAISSE',
                'source'  => 'DSA_SOUSCRIPTION',
            ],
        ]);

        // 2. Sortie FIFO pour chaque ligne
        foreach ($facture->lignes as $ligne) {
            $stock = StockSuccursale::where('succursale_id', $facture->succursale_id)
                ->where('produit_id', $ligne->produit_id)
                ->lockForUpdate()
                ->first();

            if (! $stock) {
                throw ValidationException::withMessages([
                    'stock' => "Aucun stock enregistré pour '{$ligne->produit->nom}'.",
                ]);
            }

            if ($stock->quantite_reserve < $ligne->quantite) {
                throw ValidationException::withMessages([
                    'stock' => "Réservation insuffisante pour '{$ligne->produit->nom}'. "
                        . "Réservé : {$stock->quantite_reserve}, demandé : {$ligne->quantite}.",
                ]);
            }

            $stock->expedier($ligne->quantite, [
                'demande_parent_id'  => $facture->id,
                'reference_document' => $facture->reference,
                'raison'             => "Finalisation vente hors-caisse — {$facture->reference}",
                'type_expedition'    => 'DSA_SOUSCRIPTION_HORS_CAISSE',
                'responsable_id'     => $auteur->id,
                'metadata'           => [
                    'source'      => 'DSA_SOUSCRIPTION_HORS_CAISSE',
                    'facture_id'  => $facture->id,
                    'paiement_id' => $paiement->id,
                ],
            ]);
        }

        // 3. Mise à jour facture
        $facture->update([
            'statut'        => 'PAYEE',
            'date_paiement' => now(),
            'montant_regle' => $montant ?? $facture->total_ttc,
            'montant_du'    => 0,
            'reste_a_payer' => 0,
        ]);

        return [
            'facture_id'    => $facture->id,
            'facture_ref'   => $facture->reference,
            'statut'        => 'PAYEE',
            'total'         => (float) $facture->total_ttc,
            'montant_regle' => $montant ?? (float) $facture->total_ttc,
            'caisse_id'     => null,
            'caisse_nom'    => 'Hors-caisse (partenaire)',
            'circuit'       => 'HORS_CAISSE',
            'paiement'      => [
                'id'            => $paiement->id,
                'reference'     => $paiement->reference,
                'mode_paiement' => $modePaiement,
                'montant'       => $montant ?? $facture->total_ttc,
            ],
            'message' => "Vente hors-caisse finalisée — facture {$facture->reference} payée.",
        ];
    }

    /**
     * Finalisation STANDARD (circuit caisse) :
     *  - étape 1 : POSService::finaliserVente() → lignes + réservation stock (statut VALIDEE)
     *  - étape 2 : POSService::payerVente()      → sortie FIFO + crédit caisse + facture PAYEE
     *
     * POSService s'appuie sur auth()->user() ; l'appelant doit donc être authentifié.
     */
    private function finaliserVenteStandard(
        Facture $facture,
        string $modePaiement,
        ?float $montant,
        ?string $notes,
        Utilisateur $auteur
    ): array {
        $facture->load(['lignes.produit', 'client']);

        $caisseId = $facture->caisse_id
            ?? ($facture->metadata['caisse_id_prevue'] ?? null)
            ?? $this->getCaisseOuverte($auteur);

        if (! $caisseId) {
            throw ValidationException::withMessages([
                'caisse_id' => 'Aucune caisse ouverte pour finaliser cette vente.',
            ]);
        }

        if (! $facture->caisse_id) {
            $facture->update(['caisse_id' => $caisseId]);
        }

        // ─────────────────────────────────────────────────────────
        // Étape 1 : si la facture est encore en BROUILLON, enregistrer
        // les lignes + réserver le stock via POSService.
        // ─────────────────────────────────────────────────────────
        if ($facture->statut === 'BROUILLON') {
            if ($facture->lignes->isEmpty()) {
                $panier = $facture->metadata['panier_dsa'] ?? null;

                if (empty($panier)) {
                    throw ValidationException::withMessages([
                        'items' => 'Aucun panier transmis pour finaliser la vente (metadata.panier_dsa manquant).',
                    ]);
                }

                $this->posService->finaliserVente($facture->id, ['panier' => $panier]);
                $facture->refresh()->load(['lignes.produit', 'client']);
            }
        }

        // ─────────────────────────────────────────────────────────
        // Étape 2 : encaisser + sortir le stock + créditer la caisse
        // ─────────────────────────────────────────────────────────
        if (! in_array($facture->statut, ['VALIDEE', 'EN_ATTENTE_PAIEMENT'], true)) {
            throw ValidationException::withMessages([
                'statut' => "Facture #{$facture->id} non payable (statut {$facture->statut}).",
            ]);
        }

        $resultat = $this->posService->payerVente($facture->id, [
            'mode_paiement' => $modePaiement,
            'montant'       => $montant ?? (float) $facture->total_ttc,
            'notes'         => $notes ?? 'Finalisation souscription DSA — circuit caisse',
        ]);

        $facture->refresh();

        // Écritures comptables : POSService les gère via creerEcrituresComptables()
        // lors du paiement. On ne les recrée pas ici.

        return [
            'facture_id'    => $facture->id,
            'facture_ref'   => $facture->reference,
            'statut'        => $facture->statut,
            'total'         => (float) $facture->total_ttc,
            'montant_regle' => $facture->montant_regle ?? ($montant ?? (float) $facture->total_ttc),
            'caisse_id'     => $caisseId,
            'caisse_nom'    => Caisses::find($caisseId)?->nom ?? 'Caisse succursale',
            'circuit'       => 'CAISSE',
            'paiement'      => $resultat['paiement'] ?? null,
            'message'       => "Vente finalisée — facture {$facture->reference} payée.",
        ];
    }

    /* ═══════════════════════════════════════════════════════════
       STOCK — Panier multi-produits (VENTE UNIQUEMENT)
       ═══════════════════════════════════════════════════════════ */

    private function souscrireStock(SouscriptionRequest $dto, Client $client, Utilisateur $auteur): array
    {
        if (empty($dto->items)) {
            throw ValidationException::withMessages([
                'items' => 'Le panier est vide.',
            ]);
        }

        if (! in_array($dto->modeExecution, ['VENTE', 'AUTO'], true)) {
            throw ValidationException::withMessages([
                'mode_execution' => 'La souscription ne gère que la vente. Les commandes passent par CommandeDsaService.',
            ]);
        }

        $lignes = [];

        foreach ($dto->items as $item) {
            $produit = Produit::findOrFail($item['id_produit']);
            if (! $produit->actif) {
                throw ValidationException::withMessages([
                    'items' => "Le produit '{$produit->nom}' est inactif.",
                ]);
            }

            $partenaireId = $this->resoudrePartenaire('STOCK', $produit->id, $item['id_partenaire'] ?? null);
            $estPartenaire = $partenaireId !== null;

            if ($partenaireId) {
                $this->verifierKycProduit($client, 'STOCK', $produit->id, $partenaireId);
            }

            $succursaleId = $this->resoudreSuccursale($client, $auteur);

            $stock = StockSuccursale::where('succursale_id', $succursaleId)
                ->where('produit_id', $produit->id)
                ->first();

            $stockDisponible = $stock ? (int) $stock->quantite_disponible : 0;
            $quantite = (int) $item['quantite'];

            if ($stockDisponible < $quantite) {
                throw ValidationException::withMessages([
                    'items' => "Stock insuffisant pour '{$produit->nom}' : disponible {$stockDisponible}, demandé {$quantite}. "
                        . "Pour commander, passez par la création de commande DSA.",
                ]);
            }

            $lignes[] = [
                'produit'        => $produit,
                'quantite'       => $quantite,
                'partenaire_id'  => $partenaireId,
                'est_partenaire' => $estPartenaire,
                'stock'          => $stock,
                'succursale_id'  => $succursaleId,
            ];
        }

        return $this->executerVente($lignes, $dto, $client, $auteur);
    }

    /* ═══════════════════════════════════════════════════════════
       VENTE — Panier multi-produits
       ═══════════════════════════════════════════════════════════ */

    private function executerVente(array $lignes, SouscriptionRequest $dto, Client $client, Utilisateur $auteur): array
    {
        $lignesPartenaires = array_filter($lignes, fn ($l) => $l['est_partenaire']);
        $lignesStandards   = array_filter($lignes, fn ($l) => ! $l['est_partenaire']);

        $resultats = [
            'type'               => 'VENTE',
            'ventes'             => [],
            'ventes_hors_caisse' => [],
            'facture_id'         => null,
            'facture_ref'        => null,
            'total_ventes'       => 0,
            'total_hors_caisse'  => 0,
            'statut'             => null,
            'caisse_id'          => null,
            'caisse_nom'         => null,
        ];

        // Vente standard → EN_ATTENTE_PAIEMENT
        if (! empty($lignesStandards)) {
            $caisseId = $dto->caisseId ?? $this->getCaisseOuverte($auteur);

            $init = $this->posService->initierVente([
                'caisse_id'  => $caisseId,
                'nom_client' => $client->nom_complet,
                'telephone'  => $client->telephone,
                'notes'      => 'Souscription DSA — panier standard',
            ]);

            $panier = [];
            foreach ($lignesStandards as $l) {
                $panier[] = [
                    'produit_id' => $l['produit']->id,
                    'quantite'   => $l['quantite'],
                ];
            }

            $finalisation = $this->posService->finaliserVente($init['vente_id'], ['panier' => $panier]);

            $facture = $finalisation['facture'];
            $facture->update([
                'statut'   => 'EN_ATTENTE_PAIEMENT',
                'metadata' => array_merge($facture->metadata ?? [], [
                    'souscription_dsa' => true,
                    'caisse_id_prevue' => $caisseId,
                    'panier_dsa'       => $panier,
                    'agent_dsa_id'     => $auteur->agentDsa?->id,     // 🆕
                    'zone_id'          => $auteur->agentDsa?->zone_id, // 🆕
                    'agent_nom'        => $auteur->agentDsa?->nom,    // 🆕 (facultatif, pour audit lisible)
                ]),
            ]);

            $this->marquerFacturesPourActivationSim($lignesStandards, $facture);

            $caisse = Caisses::find($caisseId);

            $resultats['facture_id']   = $facture->id;
            $resultats['facture_ref']  = $facture->reference;
            $resultats['total_ventes'] = $finalisation['total'];
            $resultats['statut']       = 'EN_ATTENTE_PAIEMENT';
            $resultats['caisse_id']    = $caisseId;
            $resultats['caisse_nom']   = $caisse?->nom ?? 'Caisse succursale';
        }

        // Vente hors-caisse → EN_ATTENTE_PAIEMENT (réservation uniquement)
        foreach ($lignesPartenaires as $l) {
            $v = $this->creerVenteHorsCaisseLigne($l, $client, $auteur);
            $resultats['ventes_hors_caisse'][] = $v;
            $resultats['total_hors_caisse'] += $v['montant_total'];
        }

        $resultats['message'] = count($lignesStandards) . ' vente(s) standard + '
            . count($lignesPartenaires) . ' vente(s) partenaire(s) enregistrée(s).';

        return $resultats;
    }

    private function creerVenteHorsCaisseLigne(array $ligne, Client $client, Utilisateur $auteur): array
    {
        $produit = $ligne['produit'];
        $prixUnitaireHT  = (float) $produit->prix_vente;
        $prixUnitaireTTC = (float) ($produit->prix_vente_TTC ?? $prixUnitaireHT * 1.16);
        $tauxTVA         = (float) ($produit->tva ?? 16);

        $succursaleId      = $ligne['succursale_id'] ?? $ligne['stock']?->succursale_id;
        $stockSuccursaleId = $ligne['stock']?->id;

        if (! $succursaleId) {
            throw ValidationException::withMessages([
                'items' => "Impossible de déterminer la succursale pour '{$produit->nom}'.",
            ]);
        }

        $facture = Facture::create([
            'client_id'      => $client->id,
            'utilisateur_id' => $auteur->id,
            'succursale_id'  => $succursaleId,
            'caisse_id'      => null,
            'devise_id'      => $produit->devise_id,
            'date_facture'   => now(),
            'statut'         => 'EN_ATTENTE_PAIEMENT',
            'type_facture'   => 'VENTE',
            'sous_total'     => $prixUnitaireHT * $ligne['quantite'],
            'total_ht'       => $prixUnitaireHT * $ligne['quantite'],
            'taux_tva'       => $tauxTVA,
            'total_tva'      => $prixUnitaireHT * $ligne['quantite'] * ($tauxTVA / 100),
            'total_ttc'      => $prixUnitaireTTC * $ligne['quantite'],
            'montant_du'     => $prixUnitaireTTC * $ligne['quantite'],
            'reste_a_payer'  => $prixUnitaireTTC * $ligne['quantite'],
            'notes'          => "Souscription DSA — produit partenaire #{$ligne['partenaire_id']}",
            'metadata' => [
                'source'           => 'DSA_SOUSCRIPTION_HORS_CAISSE',
                'partenaire_id'    => $ligne['partenaire_id'],
                'caisse_id_prevue' => null,
                'hors_caisse'      => true,
                'agent_dsa_id'     => $auteur->agentDsa?->id,     // 🆕
                'zone_id'          => $auteur->agentDsa?->zone_id, // 🆕
            ],
        ]);

        LigneFacture::create([
            'facture_id'          => $facture->id,
            'produit_id'          => $produit->id,
            'stock_succursale_id' => $stockSuccursaleId,
            'quantite'            => $ligne['quantite'],
            'prix_unitaire_ht'    => $prixUnitaireHT,
            'prix_unitaire_ttc'   => $prixUnitaireTTC,
            'total_ht'            => $prixUnitaireHT * $ligne['quantite'],
            'total_ttc'           => $prixUnitaireTTC * $ligne['quantite'],
        ]);

        if ($ligne['stock']) {
            $ligne['stock']->increment('quantite_reserve', $ligne['quantite']);
        }

        return [
            'produit_nom'   => $produit->nom,
            'quantite'      => $ligne['quantite'],
            'facture_id'    => $facture->id,
            'facture_ref'   => $facture->reference,
            'montant_total' => $prixUnitaireTTC * $ligne['quantite'],
            'partenaire_id' => $ligne['partenaire_id'],
            'statut'        => 'EN_ATTENTE_PAIEMENT',
            'circuit'       => 'HORS_CAISSE',
        ];
    }

    /* ═══════════════════════════════════════════════════════════
       ÉPARGNE
       ═══════════════════════════════════════════════════════════ */

    private function souscrireEpargne(SouscriptionRequest $dto, Client $client, Utilisateur $auteur): array
    {
        $produit = ProduitEpargne::findOrFail($dto->idProduit);
        if (! $produit->estActif()) {
            throw ValidationException::withMessages(['id_produit' => 'Ce produit est inactif.']);
        }

        $partenaireId = $this->resoudrePartenaire('EPARGNE', $produit->id, $dto->idPartenaire);

        $existe = CompteEpargne::where('client_id', $client->id)
            ->where('produit_epargne_id', $produit->id)
            ->whereIn('statut', ['OUVERT', 'EN_ATTENTE'])
            ->exists();
        if ($existe) {
            throw ValidationException::withMessages(['id_produit' => 'Un compte existe déjà pour ce produit (OUVERT ou EN_ATTENTE).']);
        }

        $montantInitial = $dto->montantInitial ?? 0;
        if ($produit->solde_minimum && $montantInitial < (float) $produit->solde_minimum) {
            throw ValidationException::withMessages([
                'montant_initial' => "Solde initial ({$montantInitial}) < minimum ({$produit->solde_minimum}).",
            ]);
        }

        $succursaleId = $this->resoudreSuccursale($client, $auteur);

        $compte = CompteEpargne::create([
            'client_id'          => $client->id,
            'produit_epargne_id' => $produit->id,
            'devise_id'          => $produit->devise_id,
            'agent_dsa_id'       => $client->agent_dsa_id,
            'succursale_id'      => $succursaleId,
            'solde'              => $montantInitial,
            'solde_bloque'       => 0,
            'statut'             => 'EN_ATTENTE',
            'date_ouverture'     => now()->toDateString(),
            'created_by'         => $auteur->id,
        ]);

        $reglesKyc = collect();
        if ($partenaireId) {
            $reglesKyc = RegleKycPartenaire::where('partenaire_id', $partenaireId)
                ->where('actif', true)
                ->where('obligatoire', true)
                ->applicablesA('EPARGNE', $produit->id)
                ->get();
        }

        $besoinKyc = $reglesKyc->isNotEmpty() || ($partenaireId !== null);

        if ($besoinKyc) {
            $demande = $this->creerDemandeOuvertureEpargne($client, $compte, $produit, $partenaireId, $auteur);

            return [
                'type_operation' => 'COMPTE_EPARGNE',
                'circuit'        => 'AVEC_KYC',
                'statut'         => 'EN_ATTENTE_KYC',
                'compte_id'      => $compte->id,
                'numero_compte'  => null,
                'produit_nom'    => $produit->nom,
                'solde_initial'  => $montantInitial,
                'partenaire_id'  => $partenaireId,
                'demande_id'     => $demande->id,
                'demande_ref'    => $demande->reference,
                'demande_statut' => $demande->statut,
                'kyc_requis'     => true,
                'regles_kyc'     => $reglesKyc->map(fn ($r) => $r->only(['type_document', 'obligatoire', 'validite_jours']))->values(),
                'message'        => "Compte épargne créé en attente. Un dossier KYC doit être complété et validé avant ouverture.",
            ];
        }

        $compte->update([
            'statut'        => 'OUVERT',
            'numero_compte' => CompteEpargne::genererNumero($produit->code ?? 'EP'),
        ]);

        return [
            'type_operation' => 'COMPTE_EPARGNE',
            'circuit'        => 'STANDARD',
            'statut'         => 'OUVERT',
            'compte_id'      => $compte->id,
            'numero_compte'  => $compte->numero_compte,
            'produit_nom'    => $produit->nom,
            'solde_initial'  => $montantInitial,
            'partenaire_id'  => $partenaireId,
            'kyc_requis'     => false,
            'message'        => "Compte d'épargne créé et ouvert : {$compte->numero_compte}",
        ];
    }

    private function creerDemandeOuvertureEpargne(
        Client $client,
        CompteEpargne $compte,
        ProduitEpargne $produit,
        ?int $partenaireId,
        Utilisateur $auteur
    ): Demande {
        $workflow = app(\App\Services\Client_Kyc\WorkflowService::class);
        $kycSvc   = app(\App\Services\Client_Kyc\KycService::class);

        $demande = $workflow->creer('OUVERTURE_COMPTE', [
            'client_id'       => $client->id,
            'agent_dsa_id'    => $client->agent_dsa_id,
            'partenaire_id'   => $partenaireId,
            'produit_dsa_id'  => null,
            'payload'         => [
                'type_produit'       => 'EPARGNE',
                'produit_epargne_id' => $produit->id,
                'compte_epargne_id'  => $compte->id,
                'montant_initial'    => $compte->solde,
            ],
        ], $auteur);

        $kycSvc->ouvrirDossier($client, $auteur, $auteur->agentDsa, null);

        return $demande;
    }

    /* ═══════════════════════════════════════════════════════════
       HELPERS
       ═══════════════════════════════════════════════════════════ */

    public function resoudrePartenaire(string $typeProduit, int $idProduit, ?int $idPartenaire): ?int
    {
        if ($idPartenaire) {
            $existe = PartenaireProduit::where('type_produit', $typeProduit)
                ->where('id_produit', $idProduit)
                ->where('id_partenaire', $idPartenaire)
                ->where('actif', 1)
                ->exists();

            if (! $existe) {
                throw ValidationException::withMessages([
                    'items' => 'Ce produit n\'est pas lié au partenaire spécifié.',
                ]);
            }

            return $idPartenaire;
        }

        return PartenaireProduit::where('type_produit', $typeProduit)
            ->where('id_produit', $idProduit)
            ->where('actif', 1)
            ->value('id_partenaire');
    }

    private function verifierKycProduit(Client $client, string $typeProduit, int $idProduit, ?int $partenaireId): void
    {
        if (! $partenaireId) return;
        if ($client->kyc_statut === 'VALIDE') return;

        $regles = RegleKycPartenaire::query()
            ->where('actif', true)
            ->where('obligatoire', true)
            ->where('partenaire_id', $partenaireId)
            ->applicablesA($typeProduit, $idProduit)
            ->get();

        if ($regles->isEmpty()) return;

        $piecesValidees = KycPiece::whereHas('dossier', function ($q) use ($client) {
            $q->where('client_id', $client->id)->where('statut', '!=', 'REJETE');
        })->where('statut', 'VALIDE')->get();

        $aSignature = KycDossier::where('client_id', $client->id)
            ->where('statut', '!=', 'REJETE')
            ->whereNotNull('signature_ref')
            ->exists();

        $manquants = [];

        foreach ($regles as $regle) {
            $type = $regle->type_document;

            if ($type === 'SIGNATURE') {
                if (! $aSignature) $manquants[] = 'Signature';
                continue;
            }

            $valide = $piecesValidees->first(function ($piece) use ($type, $regle) {
                $ok = $type === 'IDENTITE'
                    ? in_array($piece->type_document, ['CARTE_IDENTITE', 'PASSEPORT', 'CARTE_ELECTEUR', 'PERMIS'])
                    : $piece->type_document === $type;
                if (! $ok) return false;
                if ($regle->validite_jours && $piece->date_expiration && $piece->date_expiration->isPast()) return false;
                return true;
            });

            if (! $valide) $manquants[] = $type;
        }

        if (! empty($manquants)) {
            throw ValidationException::withMessages([
                'kyc_produit' => 'Documents KYC manquants : ' . implode(', ', array_unique($manquants)),
            ]);
        }
    }

    public function resoudreSuccursale(Client $client, Utilisateur $auteur): int
    {
        if ($client->agent_dsa_id) {
            $agent = \App\Models\AgentDsa::with('zone.superviseur')->find($client->agent_dsa_id);
            if ($agent) {
                if ($agent->succursale_id) return (int) $agent->succursale_id;
                if ($agent->zone && $agent->zone->superviseur_id) {
                    $sup = Utilisateur::find($agent->zone->superviseur_id);
                    if ($sup && $sup->succursale_id) return (int) $sup->succursale_id;
                }
            }
        }
        if ($auteur->succursale_id) return (int) $auteur->succursale_id;
        throw ValidationException::withMessages(['succursale' => 'Impossible de déterminer la succursale.']);
    }

    private function getCaisseOuverte(Utilisateur $auteur): int
    {
        $caisse = Caisses::where('succursale_id', $auteur->succursale_id)
            ->where('statut', 'OUVERTE')
            ->where('type_caisse', 'PHYSIQUE')
            ->where('categorie', '!=', 'COFFRE')
            ->orderByDesc('id')
            ->first();

        if (! $caisse) {
            $coffre = Caisses::where('succursale_id', $auteur->succursale_id)
                ->where('statut', 'OUVERTE')
                ->where('categorie', 'COFFRE')
                ->first();

            if ($coffre) {
                $sousCaisse = $coffre->secondairePhysique();
                if ($sousCaisse && $sousCaisse->statut === 'OUVERTE') {
                    return $sousCaisse->id;
                }
            }

            throw ValidationException::withMessages([
                'caisse_id' => 'Aucune caisse physique ouverte pour la vente.',
            ]);
        }

        return $caisse->id;
    }
    /**
     * Retourne la liste des IMEI vendables (EN_STOCK) pour un produit dans une succursale.
     */
    public function imeisDisponibles(Produit $produit, int $succursaleId, int $limite = 200): array
    {
        return ProduitImei::query()
            ->where('produit_id', $produit->id)
            ->where('succursale_id', $succursaleId)
            ->where('statut', ProduitImei::STATUT_EN_STOCK)
            ->whereNull('facture_id')
            ->orderBy('id')
            ->limit($limite)
            ->get()
            ->toArray();
    }
    /**
     * Marque la facture comme nécessitant une activation SIM (sans créer l'activation).
     * L'agent verra un badge « À activer » sur la page /activations-sim.
     *
     * La détection s'appuie sur le type officiel du produit (Produit::estCarteSim()),
     * en cohérence avec l'indicateur `demande_activation` exposé par l'API produits.
     */
    private function marquerFacturesPourActivationSim(array $lignesStandards, Facture $facture): void
    {
        $produitsSim = [];
    
        foreach ($lignesStandards as $l) {
            $produit = $l['produit'];
    
            // ✅ On NE filtre PAS sur gere_imei : les cartes SIM n'en gèrent pas.
            if (! $produit->estCarteSim()) {
                continue;
            }
    
            $produitsSim[] = [
                'produit_id' => $produit->id,
                'nom'        => $produit->nom,
                'quantite'   => (int) $l['quantite'],
            ];
        }
    
        if (empty($produitsSim)) {
            return;
        }
    
        $facture->update([
            'metadata' => array_merge($facture->metadata ?? [], [
                'activation_sim_requise' => true,
                'produits_sim'           => $produitsSim,
            ]),
        ]);
    }
}