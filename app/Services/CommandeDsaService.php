<?php

namespace App\Services;

use App\Exceptions\SouscriptionException;
use App\Models\AgentDsa;
use App\Models\Caisses;
use App\Models\Client;
use App\Models\CommandeClient;
use App\Models\CommandeOccurrence;
use App\Models\LigneCommande;
use App\Models\Livraison;
use App\Models\LotStock;
use App\Models\MouvementStock;
use App\Models\Paiement;
use App\Models\ProduitImei;
use App\Models\StockSuccursale;
use App\Models\Utilisateur;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * COMMANDES DSA — workflow centralisé, par occurrences.
 *
 *  Création   : l'agent connecté vend → succursale = succursale de SA ZONE (aucune assignation par un logisticien) ;
 *               une occurrence (commande simple) ou N occurrences (commande récurrente).
 *  Occurrence : PLANIFIEE → EN_ATTENTE_PAIEMENT → ASSIGNEE (payée, stock réservé) → EN_PREPARATION (IMEI choisis)
 *               → PRETE → EN_LIVRAISON (domicile / point relais) → LIVREE ; ou PRETE → LIVREE (retrait en magasin) ; ANNULEE.
 *  Commande   : reprend le statut de son occurrence en cours (la première non terminée) ; elle n'est LIVREE que lorsque
 *               toutes ses occurrences sont terminées. L'occurrence suivante s'active dès que la précédente se termine.
 *  Paiement   : par occurrence, avec les modes existants — ESPECES (crédit de la caisse), MOBILE_MONEY (KelPay),
 *               et pour les produits partenaires (hors-caisse) ESPECES / MOBILE_MONEY / VIREMENT enregistrés sans caisse.
 *  Stock      : disponibilité vérifiée AVANT d'encaisser puis réservation à la confirmation du paiement ;
 *               sortie FIFO à l'expédition (ou à la remise au client) avec les lots des IMEI choisis.
 *
 *  TRANSACTIONNALITÉ : toute opération métier est atomique. Les appels HTTP externes (KelPay) sont HORS transaction.
 *  Un échec d'un seul traitement annule l'intégralité de l'opération (rollback complet).
 */
class CommandeDsaService
{
    private const STATUTS_RESERVES = ['ASSIGNEE', 'EN_PREPARATION', 'PRETE'];
    private const MODES_AVEC_EXPEDITION = ['DOMICILE', 'POINT_RELAIS'];

    public function __construct(
        private CommandeService $commandes,
        private RemiseService $remises,
        private EcritureService $ecritures,
        private ImeiService $imeiService,
        private KelPayService $kelPay,
    ) {}

    /* ═══════════════════════════════════════════════════════════
       1. CRÉATION
       ═══════════════════════════════════════════════════════════ */

    /**
     * @param  list<array{produit: \App\Models\Produit, quantite: int, prix_unitaire: float, partenaire_id: ?int}>  $lignes
     * @param  array<string, mixed>  $data
     */
    public function creer(Client $client, array $lignes, array $data, Utilisateur $auteur): CommandeClient
    {
        if (! $lignes) {
            throw ValidationException::withMessages(['items' => 'La commande est vide.']);
        }

        $partenaires = collect($lignes)->pluck('partenaire_id')->unique()->values();

        if ($partenaires->count() > 1) {
            throw ValidationException::withMessages([
                'items' => 'Une commande ne mélange ni plusieurs partenaires, ni produits partenaires et produits STAREHE.',
            ]);
        }

        $partenaireId = $partenaires->first();
        $horsCaisse = $partenaireId !== null;

        // ① Tout le métier dans UNE seule transaction : si un seul traitement refuse, tout est annulé.
        $resultat = DB::transaction(function () use ($client, $lignes, $data, $auteur, $partenaireId, $horsCaisse) {
            $agent = $this->resoudreAgent($auteur, $data['agent_dsa_id'] ?? null);
            $succursaleId = $this->succursaleDeLAgent($agent);
            $mode = strtoupper($data['mode_livraison'] ?? 'RETRAIT_MAGASIN');

            $debut = ! empty($data['date_livraison_souhaitee'])
                ? Carbon::parse($data['date_livraison_souhaitee'])->startOfDay()
                : Carbon::today();

            if ($debut->lt(Carbon::today())) {
                throw ValidationException::withMessages(['date_livraison_souhaitee' => 'La date de livraison souhaitée est passée.']);
            }

            $dates = CommandeOccurrence::calculerDates(
                $debut,
                (bool) ($data['est_recurrente'] ?? false),
                $data['recurrence_type'] ?? null,
                (int) ($data['recurrence_intervalle'] ?? 1),
                ! empty($data['recurrence_nb_occurrences']) ? (int) $data['recurrence_nb_occurrences'] : null,
                ! empty($data['recurrence_date_fin']) ? Carbon::parse($data['recurrence_date_fin']) : null,
            );

            $prepares = [];
            $sousTotal = 0.0;

            foreach ($lignes as $l) {
                $quantite = (int) $l['quantite'];
                $prix = (float) $l['prix_unitaire'];
                $total = $prix * $quantite;
                $sousTotal += $total;

                $prepares[] = [
                    'produit_id' => $l['produit']->id,
                    'quantite' => $quantite,
                    'prix_unitaire' => $prix,
                    'total' => $total,
                ];
            }

            $remise = 0.0;
            $frais = 0.0;

            if (! $horsCaisse) {
                $remises = $this->remises->calculerRemises($client, collect($prepares), $sousTotal);
                $remise = (float) ($remises['total_remise'] ?? 0);
                $frais = (float) $this->commandes->calculerFraisLivraison($mode, $sousTotal - $remise, $succursaleId);
            }

            $commande = CommandeClient::create([
                'client_id' => $client->id,
                'statut' => 'EN_ATTENTE_PAIEMENT',
                'statut_logistique' => 'EN_ATTENTE',
                'sous_total' => $sousTotal,
                'remise' => $remise,
                'frais_livraison' => $frais,
                'total' => ($sousTotal - $remise) + $frais,
                'mode_livraison' => $mode,
                'adresse_livraison' => $data['adresse_livraison'] ?? null,
                'telephone_livraison' => $data['telephone_livraison'] ?? $client->telephone,
                'notes' => $data['notes'] ?? null,
                'succursale_assignee_id' => $succursaleId,
                'assignee_par_id' => $auteur->id,
                'date_assignation' => now(),
                'date_livraison_souhaitee' => $debut->toDateString(),
                'est_recurrente' => (bool) ($data['est_recurrente'] ?? false),
                'recurrence_type' => $data['recurrence_type'] ?? null,
                'recurrence_intervalle' => $data['recurrence_intervalle'] ?? null,
                'recurrence_date_fin' => $data['recurrence_date_fin'] ?? null,
                'recurrence_nb_occurrences' => $data['recurrence_nb_occurrences'] ?? null,
                'metadata' => array_merge($data['metadata'] ?? [], [
                    'source' => $horsCaisse ? 'DSA_SOUSCRIPTION_HORS_CAISSE' : 'DSA_SOUSCRIPTION_STANDARD',
                    'circuit' => $horsCaisse ? 'HORS_CAISSE' : 'CAISSE',
                    'agent_dsa_id' => $agent->id,
                    'zone_id' => $agent->zone_id,
                    'partenaire_id' => $partenaireId,
                    'succursale_automatique' => true,
                ]),
            ]);

            $commande->forceFill(['agent_dsa_id' => $agent->id])->save();

            foreach ($prepares as $p) {
                $ligne = LigneCommande::create([
                    'commande_id' => $commande->id,
                    'produit_id' => $p['produit_id'],
                    'quantite' => $p['quantite'],
                    'prix_unitaire' => $p['prix_unitaire'],
                    'total' => $p['total'],
                ]);

                $ligne->metadata = array_merge($ligne->metadata ?? [], [
                    'est_partenaire' => $horsCaisse,
                    'partenaire_id' => $partenaireId,
                ]);
                $ligne->save();
            }

            foreach ($dates as $i => $date) {
                $occurrence = CommandeOccurrence::create([
                    'commande_id' => $commande->id,
                    'numero' => $i + 1,
                    'date_prevue' => $date->toDateString(),
                    'statut' => $i === 0 ? 'EN_ATTENTE_PAIEMENT' : 'PLANIFIEE',
                    'statut_logistique' => 'EN_ATTENTE',
                    'historique' => [$this->evenement(null, $i === 0 ? 'EN_ATTENTE_PAIEMENT' : 'PLANIFIEE', 'Création', $auteur->id)],
                ]);

                if ($i === 0) {
                    $this->creerLivraison($commande, $occurrence);
                }
            }

            $this->synchroniserCommande($commande->id);

            return [
                'commande' => $commande->fresh(['lignes.produit', 'client', 'occurrences']),
                'agent_id' => $agent->id,
                'succursale_id' => $succursaleId,
                'nb_occurrences' => count($dates),
            ];
        });

        // ② Audit HORS transaction : un échec d'audit ne rollback PAS la commande créée.
        try {
            $auteur->logAudit('DSA_COMMANDE_CREEE', null, [
                'commande_id' => $resultat['commande']->id,
                'reference' => $resultat['commande']->reference,
                'agent_dsa_id' => $resultat['agent_id'],
                'succursale_id' => $resultat['succursale_id'],
                'occurrences' => $resultat['nb_occurrences'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('[DSA] Audit de création de commande impossible', [
                'commande_id' => $resultat['commande']->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $resultat['commande'];
    }

    /** Une livraison (avec ses preuves) par occurrence — y compris le retrait en magasin (preuve de remise). */
    private function creerLivraison(CommandeClient $commande, CommandeOccurrence $occurrence): Livraison
    {
        $client = Client::find($commande->client_id);

        $adresse = $commande->adresse_livraison;
        if (empty($adresse)) {
            $adresse = ['adresse' => $client?->adresse ?? 'Non spécifiée'];
        }

        $livraison = new Livraison();
        $livraison->forceFill([
            'reference' => 'LIV'.now()->format('YmdHis').str_pad((string) $occurrence->id, 4, '0', STR_PAD_LEFT),
            'commande_id' => $commande->id,
            'occurrence_id' => $occurrence->id,
            'client_id' => $commande->client_id,
            'succursale_id' => $commande->succursale_assignee_id,
            'statut' => 'EN_ATTENTE',
            'adresse_livraison' => $adresse,
            'nom_destinataire' => $client?->nom_complet ?? $client?->nom,
            'telephone_destinataire' => $commande->telephone_livraison ?? $client?->telephone,
            'mode_livraison' => $commande->mode_livraison,
            'point_relais_id' => $commande->point_relais_id,
            'date_livraison_estimee' => $occurrence->date_prevue,
        ])->save();

        $livraison->ajouterHistorique('EN_ATTENTE_PAIEMENT', "Occurrence n°{$occurrence->numero} : en attente du paiement");

        return $livraison;
    }

    /* ═══════════════════════════════════════════════════════════
       2. PÉRIMÈTRE ET ACCÈS
       ═══════════════════════════════════════════════════════════ */

    public function succursaleDeLAgent(AgentDsa $agent): int
    {
        $agent->loadMissing('zone');
        $id = $agent->zone?->succursale_id;

        if (! $id) {
            throw ValidationException::withMessages([
                'agent_dsa_id' => "Impossible de déterminer la succursale de l'agent DSA : sa zone n'a pas de succursale.",
            ]);
        }

        return (int) $id;
    }

    private function resoudreAgent(Utilisateur $auteur, ?int $agentId): AgentDsa
    {
        $propre = $auteur->agentDsa;

        if ($propre) {
            if (! $propre->estActif()) {
                throw ValidationException::withMessages(['agent_dsa_id' => "Votre profil agent n'est pas actif."]);
            }

            return $propre;
        }

        if (! $agentId) {
            throw ValidationException::withMessages(['agent_dsa_id' => "agent_dsa_id est obligatoire pour agir au nom d'un agent."]);
        }

        return AgentDsa::visiblePour($auteur)->actifs()->findOrFail($agentId);
    }

    public function commandesVisiblesPour(Utilisateur $user): Builder
    {
        $requete = CommandeClient::query()->whereNotNull('agent_dsa_id');

        $agent = $user->agentDsa;

        if ($agent) {
            $succursaleId = $agent->loadMissing('zone')->zone?->succursale_id;

            return $succursaleId
                ? $requete->where('succursale_assignee_id', $succursaleId)
                : $requete->whereRaw('1 = 0');
        }

        if ($user->hasPermission('dsa.commandes.superviser')) {
            return $requete;
        }

        return $requete->whereIn('agent_dsa_id', AgentDsa::visiblePour($user)->select('id'));
    }

    public function commandeVisible(Utilisateur $user, int $id): CommandeClient
    {
        return $this->commandesVisiblesPour($user)->findOrFail($id);
    }

    public function exigerAcces(CommandeClient $commande, Utilisateur $user): void
    {
        if (! $commande->getAttribute('agent_dsa_id')) {
            throw new AuthorizationException("Cette commande n'est pas une commande DSA.");
        }

        $agent = $user->agentDsa;

        if ($agent) {
            if (! $agent->estActif()) {
                throw new AuthorizationException("Votre profil agent n'est pas actif.");
            }

            if ((int) $commande->succursale_assignee_id !== $this->succursaleDeLAgent($agent)) {
                throw new AuthorizationException('Cette commande appartient à une autre succursale.');
            }

            return;
        }

        if ($user->hasPermission('dsa.commandes.superviser')) {
            return;
        }

        if (! AgentDsa::visiblePour($user)->whereKey($commande->agent_dsa_id)->exists()) {
            throw new AuthorizationException('Cette commande est hors de votre périmètre.');
        }
    }

    /* ═══════════════════════════════════════════════════════════
       3. PAIEMENT (par occurrence, modes existants)
       ═══════════════════════════════════════════════════════════ */

    public function payer(CommandeClient $commande, array $data, Utilisateur $auteur): array
    {
        $this->exigerAcces($commande, $auteur);
        $commande->load(['lignes.produit', 'client']);

        $occurrence = $this->occurrence($commande, $data['occurrence_id'] ?? null);

        if ($occurrence->statut !== 'EN_ATTENTE_PAIEMENT') {
            throw ValidationException::withMessages([
                'statut' => "Occurrence n°{$occurrence->numero} : paiement impossible (statut {$occurrence->statut}).",
            ]);
        }

        $this->exigerFenetrePaiement($occurrence);

        $mode = strtoupper(trim((string) ($data['mode_paiement'] ?? '')));
        $horsCaisse = ($commande->metadata['circuit'] ?? null) === 'HORS_CAISSE';
        $autorises = $horsCaisse ? ['ESPECES', 'MOBILE_MONEY', 'VIREMENT'] : ['ESPECES', 'MOBILE_MONEY'];

        if (! in_array($mode, $autorises, true)) {
            throw ValidationException::withMessages([
                'mode_paiement' => 'Mode de paiement invalide (autorisés : '.implode(', ', $autorises).').',
            ]);
        }

        // On n'encaisse jamais un stock qui n'existe pas dans la succursale de l'agent.
        $this->verifierStock($commande);

        return match (true) {
            $horsCaisse => $this->payerHorsCaisse($commande, $occurrence, $mode, $data, $auteur),
            $mode === 'ESPECES' => $this->payerEspeces($commande, $occurrence, $data, $auteur),
            default => $this->initierMobileMoney($commande, $occurrence, $data, $auteur),
        };
    }

    private function payerEspeces(CommandeClient $commande, CommandeOccurrence $occurrence, array $data, Utilisateur $auteur): array
    {
        return DB::transaction(function () use ($commande, $occurrence, $data, $auteur) {
            // 🔒 Verrou sur la commande ET l'occurrence AVANT toute lecture
            $commande = CommandeClient::with('lignes.produit')->lockForUpdate()->findOrFail($commande->id);
            $occurrence = CommandeOccurrence::lockForUpdate()->findOrFail($occurrence->id);

            if ($occurrence->statut !== 'EN_ATTENTE_PAIEMENT') {
                throw ValidationException::withMessages(['statut' => "Occurrence n°{$occurrence->numero} : déjà traitée."]);
            }

            $total = (float) $commande->total;
            $recu = (float) ($data['montant'] ?? $total);

            if ($recu + 0.01 < $total) {
                throw ValidationException::withMessages(['montant' => 'Le montant payé est inférieur au total de la commande.']);
            }

            // La caisse reçoit le total ; la monnaie rendue n'y entre pas.
            $caisse = $this->crediterCaisse($commande, $total, $data['caisse_id'] ?? null, $auteur);

            $paiement = $this->enregistrerPaiement($commande, $occurrence, 'ESPECES', $total, 'COMPLET', $auteur, [
                'caisse_id' => $caisse->id,
                'montant_rendu' => max(0, round($recu - $total, 2)),
                'details' => ['circuit' => 'CAISSE'],
            ]);

            return $this->confirmerPaiement($commande, $occurrence, $paiement, $auteur);
        });
    }

    private function payerHorsCaisse(CommandeClient $commande, CommandeOccurrence $occurrence, string $mode, array $data, Utilisateur $auteur): array
    {
        return DB::transaction(function () use ($commande, $occurrence, $mode, $data, $auteur) {
            // 🔒 Verrou sur la commande ET l'occurrence AVANT toute lecture
            $commande = CommandeClient::with('lignes.produit')->lockForUpdate()->findOrFail($commande->id);
            $occurrence = CommandeOccurrence::lockForUpdate()->findOrFail($occurrence->id);

            if ($occurrence->statut !== 'EN_ATTENTE_PAIEMENT') {
                throw ValidationException::withMessages(['statut' => "Occurrence n°{$occurrence->numero} : déjà traitée."]);
            }

            $total = (float) $commande->total;
            $recu = (float) ($data['montant'] ?? $total);

            if ($recu + 0.01 < $total) {
                throw ValidationException::withMessages(['montant' => 'Le montant est inférieur au total de la commande.']);
            }

            $paiement = $this->enregistrerPaiement($commande, $occurrence, $mode, $total, 'COMPLET', $auteur, [
                'details' => ['circuit' => 'HORS_CAISSE', 'source' => 'DSA_COMMANDE'],
                'notes' => 'Paiement commande DSA — hors-caisse',
            ]);

            return $this->confirmerPaiement($commande, $occurrence, $paiement, $auteur);
        });
    }

    /**
     * MOBILE_MONEY (KelPay) : demande envoyée, confirmation asynchrone via verifierPaiementMobileMoney().
     *
     * ⚠️ L'appel HTTP KelPay est HORS transaction (un timeout ne doit pas rollback la trace du paiement initié).
     */
    private function initierMobileMoney(CommandeClient $commande, CommandeOccurrence $occurrence, array $data, Utilisateur $auteur): array
    {
        $total = (float) $commande->total;

        if ($total <= 0) {
            throw ValidationException::withMessages(['montant' => 'Le montant de la commande est invalide.']);
        }

        $numero = $data['numero_mobile'] ?? $commande->telephone_livraison ?? $commande->client?->telephone;

        if (is_array($numero)) {
            $numero = $numero['telephone'] ?? $numero['numero'] ?? $numero[0] ?? null;
        }

        $numero = is_string($numero) ? trim($numero) : $numero;

        if (empty($numero)) {
            throw ValidationException::withMessages(['numero_mobile' => 'Le numéro de téléphone est obligatoire pour Mobile Money.']);
        }

        $enAttente = $this->paiementsOccurrence($commande, $occurrence)->whereIn('statut', ['EN_COURS', 'EN_ATTENTE'])->first();

        if ($enAttente) {
            return [
                'success' => true,
                'statut' => 'EN_ATTENTE',
                'transaction_id' => $enAttente->reference_externe,
                'message' => 'Une demande de paiement est déjà en attente pour cette occurrence.',
                'paiement' => $enAttente,
            ];
        }

        // ① Créer le paiement (transaction courte, atomique).
        $paiement = DB::transaction(function () use ($commande, $occurrence, $total, $auteur, $numero) {
            // 🔒 Verrou pour éviter deux initiations concurrentes
            $occurrence = CommandeOccurrence::lockForUpdate()->findOrFail($occurrence->id);

            if ($occurrence->statut !== 'EN_ATTENTE_PAIEMENT') {
                throw ValidationException::withMessages(['statut' => "Occurrence n°{$occurrence->numero} : déjà traitée."]);
            }

            return $this->enregistrerPaiement(
                $commande,
                $occurrence,
                'MOBILE_MONEY',
                $total,
                'EN_COURS',
                $auteur,
                ['details' => ['numero_mobile' => $numero, 'initie_par' => $auteur->id, 'circuit' => 'CAISSE']]
            );
        });

        $devise = $commande->lignes->first()?->produit?->devise?->code ?? 'USD';

        // ② Appel KelPay HORS transaction.
        try {
            $reponse = $this->kelPay->payer(
                $paiement->reference,
                $numero,
                $total,
                $devise,
                "Paiement commande {$commande->reference} (occurrence {$occurrence->numero})"
            );
        } catch (\Throwable $e) {
            // ③ Échec réseau : marquer le paiement ECHOUE dans une transaction dédiée.
            DB::transaction(fn () => $this->echecPaiement($paiement, ['error' => $e->getMessage()]));

            Log::error('[DSA] Erreur initiation Mobile Money commande', [
                'commande_id' => $commande->id,
                'occurrence_id' => $occurrence->id,
                'paiement_id' => $paiement->id,
                'error' => $e->getMessage(),
            ]);

            throw new SouscriptionException("Impossible d'initier le paiement Mobile Money. Réessayez.", 0, $e);
        }

        // ④ KelPay a répondu mais en échec métier.
        if (! KelPayService::estSucces($reponse)) {
            DB::transaction(fn () => $this->echecPaiement($paiement, ['response_kelpay' => $reponse]));

            return [
                'success' => false,
                'statut' => 'ECHOUE',
                'retry_allowed' => true,
                'message' => $reponse['description'] ?? $reponse['message'] ?? 'La demande de paiement a été refusée.',
            ];
        }

        $transactionId = $reponse['transactionid'] ?? $reponse['transaction_id'] ?? $reponse['transactionId'] ?? null;

        if (empty($transactionId)) {
            DB::transaction(fn () => $this->echecPaiement($paiement, ['response_kelpay' => $reponse, 'error' => 'Aucun transaction_id retourné']));

            throw new SouscriptionException("La transaction Mobile Money n'a pas retourné de référence.");
        }

        // ⑤ Persister le transactionId de façon atomique.
        DB::transaction(function () use ($paiement, $reponse, $transactionId) {
            $paiement->forceFill([
                'statut' => 'EN_ATTENTE',
                'reference_externe' => $transactionId,
                'details_paiement' => array_merge($paiement->details_paiement ?? [], [
                    'response_kelpay' => $reponse,
                    'transaction_id' => $transactionId,
                    'date_mise_en_attente' => now()->toDateTimeString(),
                ]),
            ])->save();
        });

        return [
            'success' => true,
            'statut' => 'EN_ATTENTE',
            'transaction_id' => $transactionId,
            'message' => 'Demande de paiement envoyée. En attente de confirmation du client.',
            'paiement' => $paiement->fresh(),
        ];
    }

    /** Vérifie auprès de KelPay et, si le paiement est confirmé, finalise l'occurrence (stock réservé → ASSIGNEE). */
    public function verifierPaiementMobileMoney(CommandeClient $commande, ?int $occurrenceId, Utilisateur $auteur): array
    {
        $this->exigerAcces($commande, $auteur);
        $commande->load(['lignes.produit', 'client']);

        $occurrence = $this->occurrence($commande, $occurrenceId);

        $paiement = $this->paiementsOccurrence($commande, $occurrence)
            ->where('mode_paiement', 'MOBILE_MONEY')
            ->whereIn('statut', ['EN_ATTENTE', 'PAYE'])
            ->sortByDesc('id')
            ->first();

        if (! $paiement) {
            throw ValidationException::withMessages(['paiement' => 'Aucun paiement Mobile Money en attente pour cette occurrence.']);
        }

        // Déjà encaissé : on rejoue seulement la réservation de stock si elle avait échoué.
        if ($paiement->statut === 'PAYE') {
            return $occurrence->statut === 'EN_ATTENTE_PAIEMENT'
                ? $this->finaliserPaiementEncaisse($commande, $occurrence, $paiement, $auteur)
                : $this->resultat($commande, $occurrence, 'Paiement déjà confirmé.');
        }

        $transactionId = $paiement->reference_externe ?? ($paiement->details_paiement['transaction_id'] ?? null);

        if (! $transactionId) {
            throw ValidationException::withMessages(['paiement' => 'Transaction KelPay introuvable pour ce paiement.']);
        }

        // ① Appel KelPay HORS transaction.
        try {
            $reponse = $this->kelPay->verifierStatut((string) $transactionId);
        } catch (\Throwable $e) {
            Log::error('[DSA] Erreur vérification paiement Mobile Money', ['paiement_id' => $paiement->id, 'error' => $e->getMessage()]);

            return ['success' => false, 'statut' => 'EN_ATTENTE', 'message' => 'Impossible de vérifier le paiement pour le moment.'];
        }

        $statutKelPay = strtoupper(trim((string) ($reponse['transactionstatus'] ?? '')));

        // ② Paiement confirmé : mise à jour + finalisation dans UNE seule transaction atomique.
        if ($statutKelPay === 'DELIVERED') {
            return DB::transaction(function () use ($commande, $occurrence, $paiement, $auteur, $reponse) {
                $paiement = Paiement::lockForUpdate()->findOrFail($paiement->id);

                if ($paiement->statut === 'PAYE') {
                    return $occurrence->statut === 'EN_ATTENTE_PAIEMENT'
                        ? $this->finaliserPaiementEncaisse($commande, $occurrence, $paiement, $auteur)
                        : $this->resultat($commande, $occurrence, 'Paiement déjà confirmé.');
                }

                $paiement->forceFill([
                    'statut' => 'PAYE',
                    'details_paiement' => array_merge($paiement->details_paiement ?? [], $reponse, [
                        'transactionstatus' => 'DELIVERED',
                        'date_confirmation' => now()->toDateTimeString(),
                    ]),
                ])->save();

                return $this->finaliserPaiementEncaisse($commande, $occurrence, $paiement, $auteur);
            });
        }

        // ③ Paiement en échec : marquer ECHOUE (transaction courte).
        if (in_array($statutKelPay, ['FAILED', 'FAIL', 'EXPIRED', 'CANCELLED', 'CANCELED', 'REJECTED', 'DECLINED'], true)) {
            DB::transaction(fn () => $this->echecPaiement($paiement, ['last_kelpay_status' => $statutKelPay, 'kelpay_response' => $reponse]));

            return [
                'success' => false,
                'statut' => 'ECHOUE',
                'retry_allowed' => true,
                'message' => 'Le paiement Mobile Money a échoué, été annulé ou refusé.',
                'kelpay_status' => $statutKelPay,
            ];
        }

        // ④ En attente : persister le statut (transaction courte).
        DB::transaction(function () use ($paiement, $statutKelPay) {
            $paiement->forceFill([
                'statut' => 'EN_ATTENTE',
                'details_paiement' => array_merge($paiement->details_paiement ?? [], [
                    'last_kelpay_status' => $statutKelPay,
                    'last_status_check' => now()->toDateTimeString(),
                ]),
            ])->save();
        });

        return [
            'success' => false,
            'statut' => 'EN_ATTENTE',
            'message' => 'Le client doit encore confirmer le paiement sur son téléphone.',
            'transaction_id' => $transactionId,
            'kelpay_status' => $statutKelPay,
        ];
    }

    /** Compatibilité e-commerce : CommandeService::validerPaiement() appelle ceci pour une commande DSA. */
    public function validerPaiementExterne(CommandeClient $commande, string $reference, ?Utilisateur $auteur): void
    {
        DB::transaction(function () use ($commande, $reference, $auteur) {
            $commande = CommandeClient::with(['lignes.produit', 'client'])->lockForUpdate()->findOrFail($commande->id);
            $occurrence = $this->occurrence($commande, null, true);

            if ($occurrence->statut !== 'EN_ATTENTE_PAIEMENT') {
                throw ValidationException::withMessages(['statut' => "Occurrence n°{$occurrence->numero} : aucun paiement attendu."]);
            }

            $paiement = $this->enregistrerPaiement($commande, $occurrence, 'MOBILE_MONEY', (float) $commande->total, 'PAYE', $auteur, [
                'reference_externe' => $reference,
                'details' => ['source' => 'VALIDATION_EXTERNE'],
            ]);

            $this->confirmerPaiement($commande, $occurrence, $paiement, $auteur);
        });
    }

    /**
     * Paiement confirmé → stock RÉSERVÉ dans la succursale de la commande → occurrence ASSIGNEE (prête à préparer).
     * Idempotent : une occurrence déjà confirmée est renvoyée telle quelle.
     */
    public function confirmerPaiement(CommandeClient $commande, CommandeOccurrence $occurrence, Paiement $paiement, ?Utilisateur $auteur): array
    {
        return DB::transaction(function () use ($commande, $occurrence, $paiement, $auteur) {
            $commande = CommandeClient::with(['lignes.produit', 'client'])->lockForUpdate()->findOrFail($commande->id);
            $occurrence = CommandeOccurrence::lockForUpdate()->findOrFail($occurrence->id);

            if ($occurrence->statut !== 'EN_ATTENTE_PAIEMENT') {
                return $this->resultat($commande, $occurrence, 'Paiement déjà confirmé.');
            }

            // 🔒 Réservation de stock atomique : un échec rollback TOUT (caisse, paiement, occurrence)
            $this->reserverStock($commande);

            $occurrence = $this->transitionner($occurrence, 'ASSIGNEE', null, $auteur, [
                'date_paiement' => now(),
                'paiement_id' => $paiement->id,
            ]);

            if (! $commande->date_paiement) {
                $commande->forceFill(['date_paiement' => now()])->save();
            }

            if ($commande->client) {
                $this->commandes->updateClientStats($commande->client, (float) $commande->total);
            }

            $this->livraisonDe($occurrence)?->ajouterHistorique('PAYEE', "Occurrence n°{$occurrence->numero} : paiement confirmé");

            return $this->resultat($commande, $occurrence, "Paiement confirmé : occurrence n°{$occurrence->numero} prête à être préparée.");
        });
    }

    /** Argent reçu mais stock indisponible entre-temps : alerte, rien n'est perdu, la vérification peut être relancée. */
    private function finaliserPaiementEncaisse(CommandeClient $commande, CommandeOccurrence $occurrence, Paiement $paiement, ?Utilisateur $auteur): array
    {
        try {
            return $this->confirmerPaiement($commande, $occurrence, $paiement, $auteur);
        } catch (ValidationException $e) {
            Log::critical('[DSA] Paiement encaissé mais réservation de stock impossible', [
                'commande_id' => $commande->id,
                'occurrence_id' => $occurrence->id,
                'paiement_id' => $paiement->id,
                'errors' => $e->errors(),
            ]);

            DB::transaction(function () use ($paiement) {
                $paiement->forceFill([
                    'details_paiement' => array_merge($paiement->details_paiement ?? [], [
                        'alerte' => 'STOCK_INDISPONIBLE_APRES_PAIEMENT',
                        'alerte_at' => now()->toDateTimeString(),
                    ]),
                ])->save();
            });

            return [
                'success' => false,
                'statut' => 'PAYE_STOCK_INDISPONIBLE',
                'alerte' => true,
                'message' => 'Paiement reçu mais stock indisponible dans la succursale : réapprovisionner puis relancer la vérification, ou rembourser le client.',
                'errors' => $e->errors(),
            ];
        }
    }

    private function exigerFenetrePaiement(CommandeOccurrence $occurrence): void
    {
        $jours = (int) config('dsa_commandes.fenetre_paiement_jours', 7);

        if ($jours > 0 && $occurrence->date_prevue->gt(Carbon::today()->addDays($jours))) {
            throw ValidationException::withMessages([
                'paiement' => "Occurrence n°{$occurrence->numero} prévue le {$occurrence->date_prevue->format('d/m/Y')} : "
                    ."le paiement (et la réservation du stock) s'ouvre {$jours} jour(s) avant la date.",
            ]);
        }
    }

    private function enregistrerPaiement(
        CommandeClient $commande,
        CommandeOccurrence $occurrence,
        string $mode,
        float $montant,
        string $statut,
        ?Utilisateur $auteur,
        array $extra = [],
    ): Paiement {
        $paiement = new Paiement();
        $paiement->forceFill([
            'reference' => Paiement::genererReference(),
            'commande_id' => $commande->id,
            'client_id' => $commande->client_id,
            'caisse_id' => $extra['caisse_id'] ?? null,
            'utilisateur_id' => $auteur?->id,
            'mode_paiement' => $mode,
            'montant' => $montant,
            'montant_rendu' => $extra['montant_rendu'] ?? 0,
            'date_paiement' => now(),
            'statut' => $statut,
            'reference_externe' => $extra['reference_externe'] ?? null,
            'details_paiement' => array_merge(
                ['occurrence_id' => $occurrence->id, 'occurrence_numero' => $occurrence->numero],
                $extra['details'] ?? []
            ),
            'notes' => $extra['notes'] ?? null,
        ])->save();

        return $paiement;
    }

    private function echecPaiement(Paiement $paiement, array $details): void
    {
        $paiement->forceFill([
            'statut' => 'ECHOUE',
            'details_paiement' => array_merge($paiement->details_paiement ?? [], $details, ['date_echec' => now()->toDateTimeString()]),
        ])->save();
    }

    /** @return Collection<int, Paiement> paiements de CETTE occurrence */
    private function paiementsOccurrence(CommandeClient $commande, CommandeOccurrence $occurrence): Collection
    {
        return Paiement::where('commande_id', $commande->id)
            ->get()
            ->filter(fn (Paiement $p) => (int) ($p->details_paiement['occurrence_id'] ?? 0) === (int) $occurrence->id)
            ->values();
    }

    /** Même résolution de caisse que le POS, dans la succursale de la commande. */
    private function crediterCaisse(CommandeClient $commande, float $montant, ?int $caisseId, Utilisateur $auteur): Caisses
    {
        $caisseId ??= $this->caisseOuverte((int) $commande->succursale_assignee_id);

        $selectionnee = Caisses::where('id', $caisseId)
            ->where('succursale_id', $commande->succursale_assignee_id)
            ->lockForUpdate()
            ->first();

        if (! $selectionnee) {
            throw ValidationException::withMessages(['caisse_id' => 'Caisse introuvable dans la succursale de la commande.']);
        }

        if ($selectionnee->isPrincipale()) {
            $operationnelle = $selectionnee->secondairePhysique();

            if (! $operationnelle) {
                throw ValidationException::withMessages(['caisse_id' => "La caisse principale n'a pas de caisse secondaire physique ouverte."]);
            }

            $principale = $selectionnee;
        } elseif ($selectionnee->isSecondaire()) {
            if ($selectionnee->type_caisse !== 'PHYSIQUE') {
                throw ValidationException::withMessages(['caisse_id' => 'Un paiement en espèces nécessite une caisse physique.']);
            }

            if ($selectionnee->statut != 'OUVERTE') {
                throw ValidationException::withMessages(['caisse_id' => 'La caisse doit être ouverte.']);
            }

            $operationnelle = $selectionnee;
            $principale = $selectionnee->parent ?? $selectionnee;
        } else {
            throw ValidationException::withMessages(['caisse_id' => 'Type de caisse non autorisé pour une vente.']);
        }

        if (! $principale->peut('VENTE')) {
            throw ValidationException::withMessages(['caisse_id' => "Cette caisse n'est pas autorisée à effectuer une vente."]);
        }

        $deviseId = $commande->lignes->first()?->produit?->devise_id ?? 1;

        // Le crédit de caisse participe à la transaction globale : un échec ultérieur le rollback.
        $this->convertir(fn () => $operationnelle->crediter(
            $montant, $deviseId, 'Commande '.$commande->reference, $commande->reference, $auteur->id
        ));

        return $operationnelle;
    }

    private function caisseOuverte(int $succursaleId): int
    {
        $caisse = Caisses::where('succursale_id', $succursaleId)
            ->where('statut', 'OUVERTE')
            ->where('type_caisse', 'PHYSIQUE')
            ->where('categorie', '!=', 'COFFRE')
            ->orderByDesc('id')
            ->first();

        if ($caisse) {
            return $caisse->id;
        }

        $coffre = Caisses::where('succursale_id', $succursaleId)
            ->where('statut', 'OUVERTE')
            ->where('categorie', 'COFFRE')
            ->first();

        $sousCaisse = $coffre?->secondairePhysique();

        if ($sousCaisse && $sousCaisse->statut === 'OUVERTE') {
            return $sousCaisse->id;
        }

        throw ValidationException::withMessages(['caisse_id' => 'Aucune caisse physique ouverte dans la succursale.']);
    }

    /* ═══════════════════════════════════════════════════════════
       4. PRÉPARATION (par l'agent, dans sa succursale)
       ═══════════════════════════════════════════════════════════ */

    public function imeisDisponibles(CommandeClient $commande, int $ligneId, Utilisateur $auteur): array
    {
        $this->exigerAcces($commande, $auteur);

        $ligne = $commande->lignes()->with('produit')->findOrFail($ligneId);

        if (! $ligne->produit->gere_imei) {
            return ['imeis' => [], 'message' => 'Ce produit ne gère pas les IMEI'];
        }

        $imeis = ProduitImei::where('produit_id', $ligne->produit_id)
            ->where('succursale_id', $commande->succursale_assignee_id)
            ->where('statut', ProduitImei::STATUT_EN_STOCK)
            ->orderBy('lot_stock_id')
            ->orderBy('id')
            ->get();

        return [
            'imeis' => $imeis->map(fn ($i) => [
                'id' => $i->id,
                'numero_imei' => $i->numero_imei,
                'numero_serie' => $i->numero_serie,
                'lot_id' => $i->lot_stock_id,
            ])->all(),
            'quantite_disponible' => $imeis->count(),
            'quantite_besoin' => (int) $ligne->quantite,
            'message' => 'IMEI disponibles pour sélection',
        ];
    }

    public function preparer(CommandeClient $commande, ?int $occurrenceId, array $imeiSelections, Utilisateur $auteur): CommandeOccurrence
    {
        $this->exigerAcces($commande, $auteur);

        return DB::transaction(function () use ($commande, $occurrenceId, $imeiSelections, $auteur) {
            // 🔒 Verrou sur la commande AVANT toute lecture
            $commande = CommandeClient::with('lignes.produit')->lockForUpdate()->findOrFail($commande->id);
            $occurrence = $this->occurrence($commande, $occurrenceId, true);

            if ($occurrence->statut !== 'ASSIGNEE') {
                throw ValidationException::withMessages([
                    'statut' => "Occurrence n°{$occurrence->numero} : préparation impossible (statut {$occurrence->statut} ; paiement requis).",
                ]);
            }

            $details = $occurrence->details ?? [];

            foreach ($commande->lignes as $ligne) {
                if (! $ligne->produit->gere_imei) {
                    continue;
                }

                $ids = collect($imeiSelections[$ligne->id] ?? [])->map(fn ($i) => (int) $i)->filter()->unique()->values()->all();

                if (count($ids) !== (int) $ligne->quantite) {
                    throw ValidationException::withMessages([
                        'imeis' => "Sélectionnez exactement {$ligne->quantite} IMEI pour « {$ligne->produit->nom} » (ligne #{$ligne->id}).",
                    ]);
                }

                $imeis = ProduitImei::whereIn('id', $ids)
                    ->where('produit_id', $ligne->produit_id)
                    ->where('succursale_id', $commande->succursale_assignee_id)
                    ->where('statut', ProduitImei::STATUT_EN_STOCK)
                    ->lockForUpdate()
                    ->get();

                if ($imeis->count() !== count($ids)) {
                    throw ValidationException::withMessages([
                        'imeis' => "« {$ligne->produit->nom} » : certains IMEI ne sont plus disponibles ou n'appartiennent pas à la succursale de la commande.",
                    ]);
                }

                $this->exigerLotsConsommables($imeis, (int) $ligne->produit_id, $ligne->produit->nom);

                foreach ($imeis as $imei) {
                    $imei->statut = ProduitImei::STATUT_EN_PREPARATION;
                    $imei->commande_id = $commande->id;
                    $imei->save();
                }

                $details['imeis'][$ligne->id] = $ids;
            }

            $occurrence = $this->transitionner($occurrence, 'EN_PREPARATION', null, $auteur, [
                'date_preparation' => now(),
                'details' => $details,
            ]);

            $this->livraisonDe($occurrence)?->ajouterHistorique('EN_PREPARATION', "Occurrence n°{$occurrence->numero} en préparation");

            return $occurrence;
        });
    }

    public function marquerPrete(CommandeClient $commande, ?int $occurrenceId, Utilisateur $auteur): CommandeOccurrence
    {
        $this->exigerAcces($commande, $auteur);

        return DB::transaction(function () use ($commande, $occurrenceId, $auteur) {
            $commande = CommandeClient::lockForUpdate()->findOrFail($commande->id);
            $occurrence = $this->occurrence($commande, $occurrenceId, true);
            $occurrence = $this->transitionner($occurrence, 'PRETE', null, $auteur);

            $this->livraisonDe($occurrence)?->ajouterHistorique('PRETE', "Occurrence n°{$occurrence->numero} prête");

            return $occurrence;
        });
    }

    /** Les IMEI choisis doivent correspondre à des lots que le FIFO peut réellement consommer. */
    private function exigerLotsConsommables(Collection $imeis, int $produitId, string $nomProduit): void
    {
        foreach ($imeis as $imei) {
            if (! $imei->lot_stock_id) {
                throw ValidationException::withMessages(['imeis' => "L'IMEI {$imei->numero_imei} n'est associé à aucun lot."]);
            }
        }

        $parLot = $imeis->groupBy('lot_stock_id')->map->count();

        $lots = LotStock::whereIn('id', $parLot->keys())
            ->where('produit_id', $produitId)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($parLot as $lotId => $nombre) {
            $lot = $lots->get($lotId);

            if (! $lot || $lot->statut !== 'ACTIF') {
                throw ValidationException::withMessages(['imeis' => "« {$nomProduit} » : le lot #{$lotId} n'est pas disponible."]);
            }

            if ($lot->date_expiration && $lot->date_expiration->isPast()) {
                throw ValidationException::withMessages(['imeis' => "« {$nomProduit} » : le lot #{$lotId} est expiré."]);
            }

            if ((int) $lot->quantite_restante < $nombre) {
                throw ValidationException::withMessages([
                    'imeis' => "« {$nomProduit} » : le lot #{$lotId} ne contient que {$lot->quantite_restante} unité(s) pour {$nombre} IMEI choisis.",
                ]);
            }
        }
    }

    /* ═══════════════════════════════════════════════════════════
       5. EXPÉDITION ET LIVRAISON
       ═══════════════════════════════════════════════════════════ */

    public function expedier(CommandeClient $commande, ?int $occurrenceId, Utilisateur $auteur): CommandeOccurrence
    {
        $this->exigerAcces($commande, $auteur);

        if (! in_array($commande->mode_livraison, self::MODES_AVEC_EXPEDITION, true)) {
            throw ValidationException::withMessages([
                'mode_livraison' => "Retrait en magasin : pas d'expédition, la commande se remet au client avec preuve (livraison).",
            ]);
        }

        return DB::transaction(function () use ($commande, $occurrenceId, $auteur) {
            // 🔒 Verrou sur la commande AVANT toute lecture
            $commande = CommandeClient::with('lignes.produit')->lockForUpdate()->findOrFail($commande->id);
            $occurrence = $this->occurrence($commande, $occurrenceId, true);

            if ($occurrence->statut !== 'PRETE') {
                throw ValidationException::withMessages([
                    'statut' => "Occurrence n°{$occurrence->numero} : expédition impossible (statut {$occurrence->statut}).",
                ]);
            }

            $details = $this->sortirStock($commande, $occurrence, $auteur);

            $occurrence = $this->transitionner($occurrence, 'EN_LIVRAISON', null, $auteur, [
                'date_expedition' => now(),
                'details' => $details,
            ]);

            $this->livraisonDe($occurrence)?->ajouterHistorique('EXPEDIEE', "Occurrence n°{$occurrence->numero} expédiée");

            return $occurrence;
        });
    }

    public function livrerOccurrence(CommandeClient $commande, CommandeOccurrence $occurrence, Utilisateur $auteur): CommandeOccurrence
    {
        $this->exigerAcces($commande, $auteur);

        return DB::transaction(function () use ($commande, $occurrence, $auteur) {
            $commande = CommandeClient::with(['lignes.produit', 'succursaleAssignee.entite'])->lockForUpdate()->findOrFail($commande->id);
            $occurrence = CommandeOccurrence::lockForUpdate()->findOrFail($occurrence->id);

            if ($occurrence->statut === 'PRETE') {
                if (in_array($commande->mode_livraison, self::MODES_AVEC_EXPEDITION, true)) {
                    throw ValidationException::withMessages([
                        'statut' => "Occurrence n°{$occurrence->numero} : expédier la commande avant de la livrer.",
                    ]);
                }

                $details = $this->sortirStock($commande, $occurrence, $auteur);
            } elseif ($occurrence->statut === 'EN_LIVRAISON') {
                $details = $occurrence->details ?? [];
            } else {
                throw ValidationException::withMessages([
                    'statut' => "Occurrence n°{$occurrence->numero} : livraison impossible (statut {$occurrence->statut}).",
                ]);
            }

            $imeiIds = collect(Arr::flatten($details['imeis_expedies'] ?? []))->map(fn ($i) => (int) $i)->filter()->values()->all();

            if ($imeiIds) {
                $this->convertir(fn () => $this->imeiService->marquerImeisLivres($imeiIds, $commande->id));
            }

            $details = $this->creerEcritures($commande, $occurrence, $details);

            $occurrence = $this->transitionner($occurrence, 'LIVREE', null, $auteur, [
                'date_expedition' => $occurrence->date_expedition ?? now(),
                'date_livraison' => now(),
                'details' => $details,
            ]);

            return $occurrence;
        });
    }

    /**
     * Sortie de stock d'une occurrence : lots FIFO imposés par les IMEI choisis, IMEI → EXPEDIE.
     * Idempotent. Atomique : un échec rollback tout le mouvement.
     */
    private function sortirStock(CommandeClient $commande, CommandeOccurrence $occurrence, ?Utilisateur $auteur): array
    {
        $details = $occurrence->details ?? [];

        if (! empty($details['sortie_effectuee'])) {
            return $details;
        }

        foreach ($commande->lignes as $ligne) {
            $produit = $ligne->produit;

            $stock = StockSuccursale::where('succursale_id', $commande->succursale_assignee_id)
                ->where('produit_id', $ligne->produit_id)
                ->lockForUpdate()
                ->first();

            if (! $stock) {
                throw ValidationException::withMessages(['stock' => "Aucun stock enregistré pour « {$produit->nom} »."]);
            }

            if ($stock->quantite_reserve < $ligne->quantite) {
                throw ValidationException::withMessages([
                    'stock' => "Réservation insuffisante pour « {$produit->nom} » (réservé : {$stock->quantite_reserve}, demandé : {$ligne->quantite}).",
                ]);
            }

            $options = [
                'demande_parent_id' => $commande->id,
                'reference_document' => $commande->reference,
                'raison' => "Commande DSA {$commande->reference} — occurrence n°{$occurrence->numero}",
                'type_expedition' => 'COMMANDE_DSA',
                'responsable_id' => $auteur?->id,
                'metadata' => [
                    'source' => 'DSA_COMMANDE',
                    'commande_id' => $commande->id,
                    'occurrence_id' => $occurrence->id,
                    'ligne_commande_id' => $ligne->id,
                ],
            ];

            if ($produit->gere_imei) {
                $ids = collect($details['imeis'][$ligne->id] ?? [])->map(fn ($i) => (int) $i)->all();

                $imeis = ProduitImei::whereIn('id', $ids)
                    ->where('commande_id', $commande->id)
                    ->where('statut', ProduitImei::STATUT_EN_PREPARATION)
                    ->lockForUpdate()
                    ->get();

                if (count($ids) !== (int) $ligne->quantite || $imeis->count() !== count($ids)) {
                    throw ValidationException::withMessages(['stock' => "« {$produit->nom} » : IMEI en préparation invalides."]);
                }

                $options['lots_fifo'] = $this->convertir(fn () => $this->commandes->lotsFifoDepuisImeis($imeis));
                $options['metadata']['imei_ids'] = $ids;

                $mouvement = $this->convertir(fn () => $stock->expedier((int) $ligne->quantite, $options));
                $this->convertir(fn () => $this->imeiService->verifierImeisApresSortie($ids, $mouvement));
                $this->convertir(fn () => $this->commandes->passerImeisEnExpedition($ids, $mouvement, $commande->id));

                $details['imeis_expedies'][$ligne->id] = $ids;
            } else {
                $mouvement = $this->convertir(fn () => $stock->expedier((int) $ligne->quantite, $options));
            }

            $details['mouvements'][$ligne->id] = $mouvement->mouvement_id;
        }

        $details['sortie_effectuee'] = true;
        $details['sortie_effectuee_at'] = now()->toDateTimeString();

        return $details;
    }

    /**
     * Écritures comptables à la livraison, avec le coût FIFO RÉEL des mouvements de l'occurrence.
     * Produits partenaires (hors-caisse) : aucune écriture. Idempotent.
     */
    private function creerEcritures(CommandeClient $commande, CommandeOccurrence $occurrence, array $details): array
    {
        if (array_key_exists('ecritures_creees', $details)) {
            return $details;
        }

        if (($commande->metadata['circuit'] ?? null) === 'HORS_CAISSE') {
            $details['ecritures_creees'] = false;
            $details['ecritures_motif'] = 'PRODUIT_PARTENAIRE';

            return $details;
        }

        $entite = $commande->succursaleAssignee?->entite;

        if (! $entite) {
            throw ValidationException::withMessages(['ecriture' => 'Aucune entité comptable pour la succursale de la commande.']);
        }

        $nombre = 0;

        foreach ($commande->lignes as $ligne) {
            $produit = $ligne->produit;
            $montantVente = (float) ($ligne->total ?: (($produit->prix_vente ?? 0) * $ligne->quantite));

            if ($montantVente <= 0) {
                continue;
            }

            $mouvement = isset($details['mouvements'][$ligne->id])
                ? MouvementStock::where('mouvement_id', $details['mouvements'][$ligne->id])->first()
                : null;

            if ($mouvement && (float) $mouvement->cout_total > 0) {
                $cout = (float) $mouvement->cout_total;
            } elseif ($mouvement && (float) $mouvement->cout_unitaire > 0) {
                $cout = (float) $mouvement->cout_unitaire * $ligne->quantite;
            } else {
                $cout = (float) ($produit->prix_achat ?? 0) * $ligne->quantite;
                Log::warning('[DSA] Coût FIFO absent, repli sur le prix d\'achat', ['commande' => $commande->reference, 'produit' => $produit->nom]);
            }

            $resultat = $this->ecritures->creerEcritureSimple([
                'montant' => $montantVente,
                'entite_id' => $entite->id,
                'succursale_id' => $commande->succursale_assignee_id,
                'code' => 'FIT',
                'operation_libelle' => 'Commande DSA '.$commande->reference.' — occurrence n°'.$occurrence->numero,
                'libelle' => 'Vente de '.$produit->nom,
                'date_ecriture' => now()->format('Y-m-d'),
                'reference' => 'CMD-'.$commande->reference.'-O'.$occurrence->numero.'-'.$produit->id,
                'auto_overrides' => [[
                    'id_auto' => null,
                    'libelle' => 'Déstockage de '.$produit->nom,
                    'use_default' => false,
                    'valeur' => $cout,
                ]],
            ]);

            if (isset($resultat['success']) && $resultat['success'] === false) {
                throw ValidationException::withMessages(['ecriture' => $resultat['message'] ?? 'Erreur création écriture comptable.']);
            }

            $nombre++;
        }

        $details['ecritures_creees'] = true;
        $details['nb_ecritures'] = $nombre;

        return $details;
    }

    /* ═══════════════════════════════════════════════════════════
       6. ANNULATION
       ═══════════════════════════════════════════════════════════ */

    public function annuler(CommandeClient $commande, ?int $occurrenceId, string $motif, Utilisateur $auteur): array
    {
        $this->exigerAcces($commande, $auteur);

        if (blank($motif)) {
            throw ValidationException::withMessages(['motif' => 'Le motif est obligatoire.']);
        }

        return DB::transaction(function () use ($commande, $occurrenceId, $motif, $auteur) {
            $commande = CommandeClient::with('lignes.produit')->lockForUpdate()->findOrFail($commande->id);

            $occurrences = CommandeOccurrence::where('commande_id', $commande->id)->orderBy('numero')->lockForUpdate()->get();

            $cibles = $occurrenceId
                ? $occurrences->where('id', $occurrenceId)->values()
                : $occurrences->reject(fn ($o) => $o->estTerminale())->values();

            if ($cibles->isEmpty()) {
                throw ValidationException::withMessages(['occurrence' => 'Aucune occurrence à annuler.']);
            }

            foreach ($cibles as $o) {
                if ($o->estTerminale()) {
                    throw ValidationException::withMessages(['statut' => "Occurrence n°{$o->numero} déjà {$o->statut}."]);
                }

                if ($o->statut === 'EN_LIVRAISON') {
                    throw ValidationException::withMessages([
                        'statut' => "Occurrence n°{$o->numero} en livraison : annulation impossible (stock déjà sorti).",
                    ]);
                }
            }

            if (! $occurrenceId) {
                $metadata = $commande->metadata ?? [];
                $metadata['annulation_commande'] = true;
                $commande->forceFill(['metadata' => $metadata])->save();
            }

            $remboursements = [];

            foreach ($cibles as $o) {
                $paye = $this->libererOccurrence($commande, $o);

                $details = $o->details ?? [];

                if ($paye) {
                    $details['remboursement_requis'] = true;
                    $details['remboursement_montant'] = (float) $commande->total;
                    $remboursements[] = $o->numero;
                }

                $this->transitionner($o, 'ANNULEE', $motif, $auteur, [
                    'annulee_at' => now(),
                    'motif_annulation' => $motif,
                    'details' => $details,
                ]);

                $this->livraisonDe($o)?->annuler($motif);
            }

            return [
                'success' => true,
                'message' => $remboursements
                    ? 'Annulation enregistrée. Remboursement requis pour l\'occurrence : '.implode(', ', $remboursements).'.'
                    : 'Annulation enregistrée.',
                'remboursement_requis' => $remboursements,
                'commande' => $commande->fresh(['occurrences']),
            ];
        });
    }

    /** Libère réservation de stock et IMEI d'une occurrence payée ; renvoie true si de l'argent a été encaissé. */
    private function libererOccurrence(CommandeClient $commande, CommandeOccurrence $occurrence): bool
    {
        if (! in_array($occurrence->statut, self::STATUTS_RESERVES, true)) {
            return false;
        }

        $ids = collect(Arr::flatten($occurrence->details['imeis'] ?? []))->map(fn ($i) => (int) $i)->filter()->values()->all();

        if ($ids) {
            ProduitImei::whereIn('id', $ids)
                ->where('commande_id', $commande->id)
                ->whereIn('statut', [ProduitImei::STATUT_EN_PREPARATION, ProduitImei::STATUT_RESERVE])
                ->lockForUpdate()
                ->get()
                ->each(function (ProduitImei $imei) {
                    $imei->statut = ProduitImei::STATUT_EN_STOCK;
                    $imei->commande_id = null;
                    $imei->save();
                });
        }

        foreach ($commande->lignes as $ligne) {
            $stock = StockSuccursale::where('succursale_id', $commande->succursale_assignee_id)
                ->where('produit_id', $ligne->produit_id)
                ->lockForUpdate()
                ->first();

            if ($stock && $stock->quantite_reserve >= $ligne->quantite) {
                $stock->libererReservation($ligne->quantite);
            }
        }

        return true;
    }

    /* ═══════════════════════════════════════════════════════════
       7. WORKFLOW : transitions et statut de la commande
       ═══════════════════════════════════════════════════════════ */

    private function transitionner(CommandeOccurrence $occurrence, string $cible, ?string $motif, ?Utilisateur $acteur, array $champs = []): CommandeOccurrence
    {
        return DB::transaction(function () use ($occurrence, $cible, $motif, $acteur, $champs) {
            $occurrence = CommandeOccurrence::lockForUpdate()->findOrFail($occurrence->id);

            $permises = config("dsa_commandes.transitions.{$occurrence->statut}", []);

            if (! in_array($cible, $permises, true)) {
                throw ValidationException::withMessages([
                    'statut' => "Occurrence n°{$occurrence->numero} : transition {$occurrence->statut} → {$cible} non autorisée.",
                ]);
            }

            $historique = $occurrence->historique ?? [];
            $historique[] = $this->evenement($occurrence->statut, $cible, $motif, $acteur?->id);

            $occurrence->forceFill(array_merge($champs, [
                'statut' => $cible,
                'statut_logistique' => config("dsa_commandes.statut_logistique.{$cible}", $occurrence->statut_logistique),
                'historique' => $historique,
            ]))->save();

            $this->synchroniserCommande((int) $occurrence->commande_id);

            return $occurrence->fresh();
        });
    }

    private function synchroniserCommande(int $commandeId): void
    {
        $commande = CommandeClient::lockForUpdate()->findOrFail($commandeId);

        $occurrences = CommandeOccurrence::where('commande_id', $commandeId)->orderBy('numero')->lockForUpdate()->get();

        $courante = $occurrences->first(fn (CommandeOccurrence $o) => ! $o->estTerminale());

        if ($courante && $courante->statut === 'PLANIFIEE') {
            $courante = $this->activer($commande, $courante);
        }

        $metadata = $commande->metadata ?? [];
        $metadata['recurrence_suivi'] = [
            'total' => $occurrences->count(),
            'livrees' => $occurrences->where('statut', 'LIVREE')->count(),
            'annulees' => $occurrences->where('statut', 'ANNULEE')->count(),
            'occurrence_courante' => $courante?->numero,
            'prochaine_date' => $courante?->date_prevue?->toDateString(),
        ];

        if ($courante) {
            $commande->forceFill([
                'statut' => $courante->statut,
                'statut_logistique' => $courante->statut_logistique,
                'metadata' => $metadata,
            ])->save();

            return;
        }

        $annulee = ($metadata['annulation_commande'] ?? false)
            || $occurrences->every(fn (CommandeOccurrence $o) => $o->statut === 'ANNULEE');

        $commande->forceFill([
            'statut' => $annulee ? 'ANNULEE' : 'LIVREE',
            'statut_logistique' => $annulee ? 'EN_ATTENTE' : 'LIVREE',
            'date_livraison' => $annulee ? $commande->date_livraison : now(),
            'metadata' => $metadata,
        ])->save();
    }

    private function activer(CommandeClient $commande, CommandeOccurrence $occurrence): CommandeOccurrence
    {
        $historique = $occurrence->historique ?? [];
        $historique[] = $this->evenement('PLANIFIEE', 'EN_ATTENTE_PAIEMENT', 'Occurrence précédente terminée', null);

        $occurrence->forceFill([
            'statut' => 'EN_ATTENTE_PAIEMENT',
            'statut_logistique' => 'EN_ATTENTE',
            'historique' => $historique,
        ])->save();

        $this->creerLivraison($commande, $occurrence);

        return $occurrence;
    }

    private function evenement(?string $de, string $vers, ?string $motif, ?int $acteurId): array
    {
        return ['de' => $de, 'vers' => $vers, 'motif' => $motif, 'par' => $acteurId, 'at' => now()->toDateTimeString()];
    }

    /* ═══════════════════════════════════════════════════════════
       8. STOCK DE LA SUCCURSALE DE LA COMMANDE
       ═══════════════════════════════════════════════════════════ */

    private function verifierStock(CommandeClient $commande): void
    {
        $erreurs = [];

        foreach ($commande->lignes as $ligne) {
            $produit = $ligne->produit;

            $stock = StockSuccursale::where('succursale_id', $commande->succursale_assignee_id)
                ->where('produit_id', $ligne->produit_id)
                ->first();

            $disponible = $stock ? (int) $stock->stockDisponible() : 0;

            if ($disponible < $ligne->quantite) {
                $erreurs[] = "« {$produit->nom} » : stock disponible {$disponible}, demandé {$ligne->quantite}.";
            }

            if ($produit->gere_imei) {
                $imeis = ProduitImei::where('produit_id', $ligne->produit_id)
                    ->where('succursale_id', $commande->succursale_assignee_id)
                    ->where('statut', ProduitImei::STATUT_EN_STOCK)
                    ->count();

                if ($imeis < $ligne->quantite) {
                    $erreurs[] = "« {$produit->nom} » : IMEI en stock {$imeis}, demandé {$ligne->quantite}.";
                }
            }
        }

        if ($erreurs) {
            throw ValidationException::withMessages(['stock' => $erreurs]);
        }
    }

    private function reserverStock(CommandeClient $commande): void
    {
        $erreurs = [];
        $stocks = [];

        foreach ($commande->lignes as $ligne) {
            $produit = $ligne->produit;

            $stock = StockSuccursale::where('succursale_id', $commande->succursale_assignee_id)
                ->where('produit_id', $ligne->produit_id)
                ->lockForUpdate()
                ->first();

            $disponible = $stock ? (int) $stock->stockDisponible() : 0;

            if ($disponible < $ligne->quantite) {
                $erreurs[] = "« {$produit->nom} » : stock disponible {$disponible}, demandé {$ligne->quantite}.";
            }

            if ($produit->gere_imei) {
                $imeis = ProduitImei::where('produit_id', $ligne->produit_id)
                    ->where('succursale_id', $commande->succursale_assignee_id)
                    ->where('statut', ProduitImei::STATUT_EN_STOCK)
                    ->lockForUpdate()
                    ->count();

                if ($imeis < $ligne->quantite) {
                    $erreurs[] = "« {$produit->nom} » : IMEI en stock {$imeis}, demandé {$ligne->quantite}.";
                }
            }

            $stocks[] = [$stock, (int) $ligne->quantite];
        }

        if ($erreurs) {
            throw ValidationException::withMessages(['stock' => $erreurs]);
        }

        foreach ($stocks as [$stock, $quantite]) {
            $stock->reserver($quantite);
        }
    }

    /* ═══════════════════════════════════════════════════════════
       9. OUTILS
       ═══════════════════════════════════════════════════════════ */

    private function occurrence(CommandeClient $commande, ?int $id, bool $verrou = false): CommandeOccurrence
    {
        $requete = CommandeOccurrence::where('commande_id', $commande->id);

        if ($verrou) {
            $requete->lockForUpdate();
        }

        if ($id) {
            $occurrence = (clone $requete)->where('id', $id)->first();

            if (! $occurrence) {
                throw ValidationException::withMessages(['occurrence_id' => 'Occurrence introuvable pour cette commande.']);
            }

            return $occurrence;
        }

        $occurrence = $requete->orderBy('numero')->get()->first(fn (CommandeOccurrence $o) => ! $o->estTerminale());

        if (! $occurrence) {
            throw ValidationException::withMessages(['occurrence' => 'Aucune occurrence en cours pour cette commande.']);
        }

        return $occurrence;
    }

    private function livraisonDe(CommandeOccurrence $occurrence): ?Livraison
    {
        return Livraison::where('occurrence_id', $occurrence->id)->first();
    }

    private function resultat(CommandeClient $commande, CommandeOccurrence $occurrence, string $message): array
    {
        $commande = $commande->fresh(['occurrences', 'lignes.produit', 'client']);
    
        return [
            'success'              => true,
            'statut'               => $occurrence->statut,
            'message'              => $message,
            'commande'             => array_merge(
                $commande->toArray(),
                ['lignes' => $this->enrichirLignesPourFront($commande->lignes)]
            ),
            'occurrence'           => $occurrence->fresh(),
            'necessite_activation' => $commande->lignes->contains(fn ($l) => $l->produit?->estCarteSim()),
            'cartes_sim_a_activer' => $commande->lignes
                ->filter(fn ($l) => $l->produit?->estCarteSim())
                ->map(fn ($l) => [
                    'ligne_id'    => $l->id,
                    'produit_id'  => $l->produit_id,
                    'produit_nom' => $l->produit->nom,
                    'quantite'    => $l->quantite,
                ])
                ->values()
                ->all(),
        ];
    }

    private function convertir(callable $action): mixed
    {
        try {
            return $action();
        } catch (\Exception $e) {
            if ($e::class === \Exception::class) {
                throw ValidationException::withMessages(['stock' => $e->getMessage()]);
            }

            throw $e;
        }
    }
    
    /**
     * Clôture une occurrence DSA (transition → LIVREE) et resynchronise la commande.
     * Idempotent : si l'occurrence est déjà LIVREE, rien n'est fait.
     *
     * ⚠️ Appelée depuis LivraisonDsaService::livrer() DANS la transaction existante.
     */
    public function clôturerOccurrence(CommandeOccurrence $occurrence, Utilisateur $auteur): CommandeOccurrence
    {
        return DB::transaction(function () use ($occurrence, $auteur) {
            $occurrence = CommandeOccurrence::lockForUpdate()->findOrFail($occurrence->id);
    
            if ($occurrence->statut === 'LIVREE') {
                return $occurrence;
            }
    
            // ⚠️ Garde : mode avec expédition → PRETE interdit, il faut EN_LIVRAISON
            if ($occurrence->statut === 'PRETE') {
                $commande = $occurrence->commande()->first();
                $mode = strtoupper($commande->mode_livraison ?? '');
    
                if (in_array($mode, self::MODES_AVEC_EXPEDITION, true)) {
                    throw ValidationException::withMessages([
                        'statut' => "Occurrence n°{$occurrence->numero} : expédier la commande avant de la livrer (mode {$mode}).",
                    ]);
                }
            }
    
            // Seules PRETE (retrait) et EN_LIVRAISON (expédiée) peuvent aller en LIVREE
            if (! in_array($occurrence->statut, ['PRETE', 'EN_LIVRAISON'], true)) {
                throw ValidationException::withMessages([
                    'statut' => "Occurrence n°{$occurrence->numero} : livraison impossible (statut {$occurrence->statut}).",
                ]);
            }
    
            return $this->transitionner($occurrence, 'LIVREE', null, $auteur, [
                'date_livraison' => now(),
            ]);
        });
    }
    
    /**
     * Fallback : commande DSA sans occurrence (héritage / cas e-commerce).
     * Marque la commande LIVREE directement, sans toucher à un éventuel statut logistique
     * déjà terminal. Idempotent.
     *
     * ⚠️ Appelée depuis LivraisonDsaService::livrer() DANS la transaction existante.
     */
    public function cloturerCommandeSansOccurrence(CommandeClient $commande): CommandeClient
    {
        return DB::transaction(function () use ($commande) {
            $commande = CommandeClient::lockForUpdate()->findOrFail($commande->id);
    
            if (in_array($commande->statut, ['LIVREE', 'ANNULEE'], true)) {
                return $commande; // idempotent
            }
    
            // Sécurité : on ne "livre" que ce qui a été payé au moins une fois.
            if (! $commande->date_paiement) {
                throw ValidationException::withMessages([
                    'commande' => "Commande {$commande->reference} : paiement non confirmé, livraison impossible.",
                ]);
            }
    
            $commande->forceFill([
                'statut' => 'LIVREE',
                'statut_logistique' => 'LIVREE',
                'date_livraison' => $commande->date_livraison ?? now(),
            ])->save();
    
            return $commande->fresh();
        });
    }

    /**
     * Enrichit une collection de lignes (CommandeClient::lignes) avec les flags
     * utiles au front : type de produit, est_carte_sim, necessite_activation.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\LigneCommande>  $lignes
     * @return array<int, array<string, mixed>>
     */
    private function enrichirLignesPourFront(Collection $lignes): array
    {
        return $lignes->map(function ($ligne) {
            $produit = $ligne->produit;
    
            $type = null;
            if ($produit) {
                $type = is_array($produit->type)
                    ? ($produit->type[0] ?? null)
                    : $produit->type;
            }
    
            $estCarteSim = $produit && $produit->estCarteSim();
    
            return array_merge($ligne->toArray(), [
                'produit' => $produit ? array_merge($produit->toArray(), [
                    'type'             => $type,
                    'est_carte_sim'    => (bool) $estCarteSim,
                ]) : null,
                'est_carte_sim'      => (bool) $estCarteSim,
                'necessite_activation' => (bool) $estCarteSim,
            ]);
        })->all();
    }
}