<?php

namespace App\Services\Epargne;


use App\Models\{
    Epargne\CompteEpargne, Epargne\ProduitEpargne, Transaction\TransactionEpargne,
    Epargne\ParametreEpargne, Transaction\Transaction_Globale,
    Client,AgentDsa\RemunerationDsa,CommissionDsa\RegleCommission
};
use App\Services\Numero\NumeroService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EpargneService
{
    public function __construct(
        protected NumeroService $numeroService
    ) {}

    // ============================================================
    // 1) OUVERTURE DE COMPTE
    // ============================================================

    public function ouvrirCompte(array $data, int $userId): CompteEpargne
    {
        return DB::transaction(function () use ($data, $userId) {
            $client  = Client::findOrFail($data['client_id']);
            $produit = ProduitEpargne::findOrFail($data['produit_epargne_id']);

            if (!$produit->actif) {
                throw ValidationException::withMessages([
                    'produit_epargne_id' => 'Ce produit d\'épargne est inactif.',
                ]);
            }

            if ($produit->date_fin_validite && now()->greaterThan($produit->date_fin_validite)) {
                throw ValidationException::withMessages([
                    'produit_epargne_id' => 'Ce produit est expiré.',
                ]);
            }

            $numero = $this->numeroService->generer('EPARGNE_COMPTE', 'Y');

            $partenaireId = $produit->partenaire_id
                ? ($data['partenaire_id'] ?? $produit->partenaire_id)
                : null;

            $compte = CompteEpargne::create([
                'numero_compte'       => $numero,
                'client_id'           => $client->id,
                'produit_epargne_id'  => $produit->id,
                'agent_dsa_id'        => $data['agent_dsa_id'] ?? null,
                'succursale_id'       => $data['succursale_id'] ?? null,
                'partenaire_id'       => $partenaireId,
                'devise_id'           => $produit->devise_id,
                'solde'               => 0,
                'solde_bloque'        => 0,
                'statut'              => 'OUVERT',
                'date_ouverture'      => now()->toDateString(),
                'created_by'          => $userId,
            ]);

            $compte->logAudit('CREATE', null, $compte->toArray(), 'Ouverture compte épargne');

            return $compte;
        });
    }

    // ============================================================
    // 2) DÉPÔT
    // ============================================================

    public function deposer(CompteEpargne $compte, array $data, int $userId): TransactionEpargne
    {
        return DB::transaction(function () use ($compte, $data, $userId) {
            $compte = CompteEpargne::lockForUpdate()->findOrFail($compte->id);
            $produit = $compte->produit;

            $this->verifierCompteOuvert($compte);

            $montant = (float) $data['montant'];

            // ----- Contrôles produit -----
            if ($montant < (float) $produit->montant_min_depot) {
                throw ValidationException::withMessages([
                    'montant' => "Montant minimum de dépôt : {$produit->montant_min_depot}",
                ]);
            }

            if ($produit->plafond_maximum && ($compte->solde + $montant) > (float) $produit->plafond_maximum) {
                throw ValidationException::withMessages([
                    'montant' => "Plafond maximum du compte dépassé ({$produit->plafond_maximum}).",
                ]);
            }

            $this->verifierPlafondJournalier($compte, 'DEPOT', $montant);

            // ----- Calculs -----
            $frais         = round($montant * (float) $produit->frais_depot_pct / 100, 4);
            $commissionDsa = 0;
            $soldeAvant    = (float) $compte->solde;
            $soldeApres    = $soldeAvant + $montant - $frais;

            // ----- Statut -----
            $isCash   = ($data['mode_paiement'] ?? 'CASH') === 'CASH';
            $statut   = $isCash ? 'CONFIRMEE' : 'INITIEE';

            $reference = $this->numeroService->generer('TRANSACTION_EPARGNE', 'Ymd');

            $transaction = TransactionEpargne::create([
                'reference'          => $reference,
                'compte_epargne_id'  => $compte->id,
                'agent_dsa_id'       => $data['agent_dsa_id'] ?? $compte->agent_dsa_id,
                'type_operation'     => 'DEPOT',
                'montant'            => $montant,
                'frais'              => $frais,
                'commission_dsa'     => $commissionDsa,
                'devise_id'          => $compte->devise_id,
                'mode_paiement'      => $data['mode_paiement'],
                'reference_paiement' => $data['reference_paiement'] ?? null,
                'solde_avant'        => $soldeAvant,
                'solde_apres'        => $soldeAvant,
                'statut'             => 'INITIEE',
                'latitude'           => $data['latitude'],
                'longitude'          => $data['longitude'],
                'date_operation'     => now(),
                'id_local_mobile'    => $data['id_local_mobile'] ?? null,
                'synchronise'        => false,
            ]);

            $transaction->logAudit('CREATE', null, $transaction->toArray(), 'Dépôt épargne');

            //  CASH = confirmation immédiate
            if ($isCash && !$produit->validation_depot_obligatoire) {
                $this->appliquerConfirmation($transaction, $userId);
            }

            return $transaction->fresh(['compte']);
        });
    }

    // ============================================================
    // 3) RETRAIT (validation superviseur obligatoire)
    // ============================================================


    public function retirer(CompteEpargne $compte, array $data, int $userId): TransactionEpargne
    {
        return DB::transaction(function () use ($compte, $data, $userId) {
            // 1. Verrou + vérifications
            $compte  = CompteEpargne::lockForUpdate()->findOrFail($compte->id);
            $produit = $compte->produit;

            $this->verifierCompteOuvert($compte);

            $montant      = (float) $data['montant'];
            $modePaiement = $data['mode_paiement'] ?? 'CASH';

            // 2. Contrôles montant
            if ($montant < (float) $produit->montant_min_retrait) {
                throw ValidationException::withMessages([
                    'montant' => "Montant minimum de retrait : {$produit->montant_min_retrait}",
                ]);
            }

            // 3. Calculs
            $frais         = round($montant * (float) $produit->frais_retrait_pct / 100, 4);
            $totalDebit    = $montant + $frais;
            $commissionDsa = 0;

            // 4. Contrôles solde
            if ((float) $compte->solde < $totalDebit) {
                throw ValidationException::withMessages([
                    'montant' => 'Solde insuffisant pour couvrir le retrait et les frais.',
                ]);
            }

            $soldeApres = (float) $compte->solde - $totalDebit;
            if ($soldeApres < (float) $produit->solde_minimum) {
                throw ValidationException::withMessages([
                    'montant' => "Le solde après retrait serait inférieur au minimum autorisé ({$produit->solde_minimum}).",
                ]);
            }

            // 5. Plafond journalier
            $this->verifierPlafondJournalier($compte, 'RETRAIT', $montant);

            // 6. Règle d'autorisation paramétrable
            $doitEtreValidee = false;
            if ($produit->validation_retrait_obligatoire) {
                $doitEtreValidee = true;
            } elseif ($produit->seuil_validation_retrait !== null
                    && $montant > (float) $produit->seuil_validation_retrait) {
                $doitEtreValidee = true;
            }
            if ($modePaiement !== 'CASH') {
                $doitEtreValidee = true;
            }

            // 7. Référence unique
            $reference = $this->numeroService->generer('TRANSACTION_EPARGNE', 'Ymd');

            // 8. Création — TOUJOURS en INITIEE
            $transaction = TransactionEpargne::create([
                'reference'          => $reference,
                'compte_epargne_id'  => $compte->id,
                'agent_dsa_id'       => $data['agent_dsa_id'] ?? $compte->agent_dsa_id,
                'type_operation'     => 'RETRAIT',
                'montant'            => $montant,
                'frais'              => $frais,
                'commission_dsa'     => $commissionDsa,
                'devise_id'          => $compte->devise_id,
                'partenaire_id'      => $compte->partenaire_id,
                'mode_paiement'      => $modePaiement,
                'reference_paiement' => $data['reference_paiement'] ?? null,
                'solde_avant'        => $compte->solde,
                'solde_apres'        => $compte->solde,     // sera mis à jour par appliquerConfirmation
                'statut'             => 'INITIEE',          //  toujours INITIEE
                'latitude'           => $data['latitude']  ?? null,
                'longitude'          => $data['longitude'] ?? null,
                'date_operation'     => now(),
                'date_confirmation'  => null,               //  sera défini à la confirmation
                'confirme_par'       => null,               //  idem
                'id_local_mobile'    => $data['id_local_mobile'] ?? null,
                'synchronise'        => false,
            ]);

            // 9. Audit
            $transaction->logAudit(
                'CREATE',
                null,
                $transaction->toArray(),
                $doitEtreValidee
                    ? 'Retrait épargne initié (attente validation)'
                    : 'Retrait épargne initié (confirmation immédiate)'
            );

            // 10. Confirmation immédiate si pas de validation requise
            if (!$doitEtreValidee) {
                $this->appliquerConfirmation($transaction, $userId);
            }

            return $transaction->fresh(['compte']);
        });
    }

    // ============================================================
    // 4) CONFIRMATION (dépôt externe / retrait validé)
    // ============================================================

    public function confirmer(TransactionEpargne $transaction, int $validateurId): TransactionEpargne
    {
        return DB::transaction(function () use ($transaction, $validateurId) {
            $transaction = TransactionEpargne::lockForUpdate()->findOrFail($transaction->id);

            if ($transaction->statut !== 'INITIEE') {
                throw ValidationException::withMessages([
                    'statut' => 'Seule une transaction INITIEE peut être confirmée.',
                ]);
            }

            $this->appliquerConfirmation($transaction, $validateurId);

            return $transaction->fresh(['compte']);
        });
    }

    // ============================================================
    // 5) REJET
    // ============================================================

    public function rejeter(TransactionEpargne $transaction, int $userId, string $motif): TransactionEpargne
    {
        return DB::transaction(function () use ($transaction, $userId, $motif) {
            $transaction = TransactionEpargne::lockForUpdate()->findOrFail($transaction->id);

            if ($transaction->statut !== 'INITIEE') {
                throw ValidationException::withMessages([
                    'statut' => 'Seule une transaction INITIEE peut être rejetée.',
                ]);
            }

            $avant = $transaction->toArray();
            $transaction->update([
                'statut'          => 'REJETEE',
                'motif_rejet'     => $motif,
                'date_confirmation' => now(),
                'confirme_par'    => $userId,
            ]);

            $transaction->logAudit('REJECT', $avant, $transaction->fresh()->toArray(), "Rejet : {$motif}");

            return $transaction->fresh(['compte']);
        });
    }

    // ============================================================
    // 6) LOGIQUE INTERNE
    // ============================================================

    /**
     * Applique réellement la transaction sur le solde du compte + crée
     * la Transaction_Globale + la commission DSA.
     */
    protected function appliquerConfirmation(TransactionEpargne $tx, int $userId): void
    {
        //  1. Garde d'idempotence
        if ($tx->statut === 'CONFIRMEE') {
            throw new \RuntimeException(
                "La transaction {$tx->reference} est déjà confirmée."
            );
        }

        $compte = CompteEpargne::lockForUpdate()->findOrFail($tx->compte_epargne_id);

        //  2. Vérif succursale
        if (!$compte->succursale_id) {
            throw new \RuntimeException(
                "Le compte épargne {$compte->numero_compte} n'a pas de succursale rattachée."
            );
        }

        // 3. Calcul + update solde
        $soldeAvant = (float) $compte->solde;
        $soldeApres = $tx->type_operation === 'DEPOT'
            ? $soldeAvant + (float) $tx->montant - (float) $tx->frais
            : $soldeAvant - (float) $tx->montant - (float) $tx->frais;

        $compte->update([
            'solde'                   => $soldeApres,
            'date_derniere_operation' => now(),
        ]);

        $avant = $tx->toArray();
        $tx->update([
            'statut'            => 'CONFIRMEE',
            'solde_apres'       => $soldeApres,
            'date_confirmation' => now(),
            'confirme_par'      => $userId,
        ]);

        // 4. Détection seuil
        $typeSeuil = $tx->type_operation === 'DEPOT' ? 'EPARGNE_DEPOT' : 'EPARGNE_RETRAIT';
        $user      = \App\Models\Utilisateur::find($userId);
        $roleId    = $user?->role_id;

        $seuil = \App\Models\Seuil_Transactionnels::detecter(
            $typeSeuil,
            (float) $tx->montant,
            $tx->devise_id,
            $roleId
        );

        if (!$seuil) {
            throw new \RuntimeException(
                "Aucun seuil transactionnel configuré pour {$typeSeuil} "
                . "(montant {$tx->montant}, devise {$tx->devise_id})."
            );
        }

        // 5. Transaction_Globale (statut toujours CONFIRMEE, seuil = alerte)
        $txGlobale = Transaction_Globale::create([
            'reference'            => $this->numeroService->generer('TRANSACTION_GLOBALE', 'Ymd'),
            'type'                 => $typeSeuil,
            'montant_local'        => $tx->montant,
            'frais_client'         => $tx->frais,
            'devise_id'            => $tx->devise_id,
            'client_id'            => $compte->client_id,
            'date_transaction'     => now()->toDateString(),
            'statut'               => 'CONFIRMEE', 
            'source_payement'      => $tx->mode_paiement === 'CASH' ? 'INTERNE' : 'EXTERNE',
            'commission_starehe'   => '0',
            'id_succursale'        => $compte->succursale_id,
            'id_seuil_transaction' => $seuil->id,
            'id_creator'           => $userId,
            'description'          => "Épargne {$tx->type_operation} — compte {$compte->numero_compte}",
        ]);

        //  6. Lien AVANT audit
        $tx->update(['transaction_globale_id' => $txGlobale->id]);

        // ============================================================
        // 6. Détermination de F (ce que STAREHE doit recevoir)
        // ============================================================
        $produit = $compte->produit;
        if (!$produit) {
            throw new \RuntimeException("Compte {$compte->numero_compte} : produit introuvable.");
        }

        $fraisClient = (float) $tx->frais;

        $cp = null;   // CommissionPartenaire
        $cs = null;   // CommissionStarehe
        $f  = 0;      // ce que le partenaire doit reverser à STAREHE
        $estProvisoire = false;

        if ($produit->partenaire_id !== null) {
            // ---- Produit PARTENAIRE ----
            $reglePartenaire = RegleCommission::resoudre(
                'PARTENAIRE',
                $tx->type_operation,
                $produit->partenaire_id,
                $produit->id
            );

            //  Interprétation A : le produit prime dès qu'il y a des frais
            if ($fraisClient > 0) {
                $f = $fraisClient;                 // les frais remplacent la règle
            } elseif ($reglePartenaire) {
                $f = $reglePartenaire->calculer((float) $tx->montant, $fraisClient);
            } else {
                $f = 0;
            }

            if ($f > 0) {
                $cp = app(\App\Services\CommissionDsa\CommissionPartenaireService::class)
                    ->creerPourTransaction($tx, $f, $reglePartenaire);
            }

            $estProvisoire = ($cp !== null);

        } else {
            // ---- Produit STAREHE ----
            $f = $fraisClient;

            if ($f > 0) {
                $cs = app(\App\Services\CommissionStareheService::class)
                    ->creerPourTransaction($tx, $f);
            }

            $estProvisoire = false;
        }

        // ============================================================
        // 7. Rémunération DSA
        // ============================================================
        $regleAgent = RegleCommission::resoudre(
            'AGENT_DSA',
            $tx->type_operation,
            $produit->partenaire_id,
            $produit->id
        );

        $montantRemu    = 0;
        $baseCalculType = null;
        $baseCalcul     = 0;

        if ($regleAgent) {
            if ($regleAgent->base_calcul === 'COMMISSION_RECUE') {
                // Seul ce mode dépend des frais perçus / commission reçue
                if ($f > 0) {
                    if ($cp !== null) {
                        $basePourAgent = (float) ($cp->montant_recu ?? $cp->montant_theorique);
                    } else {
                        $basePourAgent = $f;
                    }
                    $montantRemu    = $regleAgent->calculer((float) $tx->montant, $basePourAgent);
                    $baseCalcul     = $basePourAgent;
                    $baseCalculType = 'COMMISSION_RECUE';
                }
            } else {
                // MONTANT_TRANSACTION / MONTANT_FIXE — indépendant des frais
                $montantRemu    = $regleAgent->calculer((float) $tx->montant);
                $baseCalcul     = (float) $tx->montant;
                $baseCalculType = $regleAgent->base_calcul;
            }

            if ($montantRemu > 0) {
                RemunerationDsa::create([
                    'agent_dsa_id'             => $tx->agent_dsa_id,
                    'commission_partenaire_id' => $cp?->id,
                    'commission_starehe_id'    => $cs?->id,
                    'transaction_epargne_id'   => $tx->id,
                    'devise_id'                => $tx->devise_id,
                    'partenaire_id'            => $produit->partenaire_id,
                    'produit_epargne_id'       => $produit->id,
                    'type_operation'           => $tx->type_operation,
                    'base_calcul'              => $baseCalcul,
                    'base_calcul_type'         => $baseCalculType,
                    'taux'                     => (float) $regleAgent->taux,
                    'montant_du'               => $montantRemu,
                    'provisoire'               => $estProvisoire,
                    'montant_paye'             => 0,
                    'statut'                   => 'CALCULEE',
                    'periode'                  => now()->format('Y-m'),
                ]);
            }
        }

        // ============================================================
        // 8. Net STAREHE
        // ============================================================
        $recuStarehe = $cp?->montant_recu
            ?? $cp?->montant_theorique
            ?? $cs?->montant_theorique
            ?? 0;

        $netStarehe = round((float) $recuStarehe - $montantRemu, 4);

        $txGlobale->update([
            'frais_client'       => (string) $fraisClient,
            'commission_starehe' => (string) $netStarehe,
        ]);


        // 9. Audit final
        $tx->logAudit('VALIDATE', $avant, $tx->fresh()->toArray(),
            "Confirmation épargne (seuil: {$seuil->niveau_alerte},
                net STAREHE: {$netStarehe})");

        // 10. Alerte si CRITIQUE (non bloquant)
        if ($seuil->niveau_alerte === 'CRITIQUE') {
            \Log::warning('Transaction épargne CRITIQUE', [
                'reference' => $tx->reference,
                'montant'   => $tx->montant,
                'devise_id' => $tx->devise_id,
                'seuil_id'  => $seuil->id,
                'user_id'   => $userId,
            ]);
        }
    }

    protected function verifierCompteOuvert(CompteEpargne $compte): void
    {
        if ($compte->statut !== 'OUVERT') {
            throw ValidationException::withMessages([
                'compte' => "Le compte n'est pas ouvert (statut : {$compte->statut}).",
            ]);
        }
    }

    /**
     * Vérifie le plafond journalier (parametres_epargne + cumul du jour).
     */
    protected function verifierPlafondJournalier(CompteEpargne $compte, string $type, float $montant): void
    {
        $typeLimite = $type === 'DEPOT' ? 'DEPOT_JOURNALIER' : 'RETRAIT_JOURNALIER';

        $user   = auth()->user();
        $role   = $user?->role?->code;
        $roleCible = match ($role) {
            'AGENT_DSA'   => 'DSA',
            'SUPERVISEUR' => 'SUPERVISEUR',
            default       => null,
        };

        // ============================================================
        // 1. Plafond journalier (bloquant seulement si configuré)
        // ============================================================
        $limite = ParametreEpargne::plafondApplicable(
            $typeLimite,
            $compte->produit_epargne_id,
            $compte->partenaire_id,
            $roleCible
        );

        if ($limite !== null) {
            $cumulJour = TransactionEpargne::where('compte_epargne_id', $compte->id)
                ->where('type_operation', $type)
                ->whereIn('statut', ['CONFIRMEE', 'INITIEE'])
                ->whereDate('date_operation', today())
                ->sum('montant');

            if (($cumulJour + $montant) > $limite) {
                throw ValidationException::withMessages([
                    'montant' => "Plafond journalier {$type} dépassé. Cumul du jour : {$cumulJour}, limite : {$limite}, tentative : {$montant}.",
                ]);
            }
        }

        // ============================================================
        // 2. SOLDE_MAX — vérification INDÉPENDANTE
        // ============================================================
        if ($type === 'DEPOT') {
            $soldeMax = ParametreEpargne::plafondApplicable(
                'SOLDE_MAX',
                $compte->produit_epargne_id,
                $compte->partenaire_id,
                $roleCible
            );

            if ($soldeMax !== null && ((float) $compte->solde + $montant) > $soldeMax) {
                throw ValidationException::withMessages([
                    'montant' => "Solde maximum du compte serait dépassé ({$soldeMax}).",
                ]);
            }
        }
    }

    public function cloturer(CompteEpargne $compte, int $userId, ?string $motif = null): CompteEpargne
    {
        return DB::transaction(function () use ($compte, $userId, $motif) {
            $compte = CompteEpargne::lockForUpdate()->findOrFail($compte->id);

            // ============================================================
            // 1. Déjà clôturé ?
            // ============================================================
            if ($compte->statut === 'CLOTURE') {
                throw ValidationException::withMessages([
                    'statut' => 'Ce compte est déjà clôturé.',
                ]);
            }

            // ============================================================
            // 2. Solde doit être à zéro
            // ============================================================
            if ((float) $compte->solde > 0) {
                throw ValidationException::withMessages([
                    'solde' => 'Le solde doit être à zéro avant clôture. Effectuez un retrait au préalable.',
                ]);
            }

            // ============================================================
            // 3. Durée minimale du produit (épargne bloquée)
            // ============================================================
            $produit = $compte->produit;

            if ($produit && $produit->duree_min_mois) {
                $dateOuverture  = $compte->date_ouverture instanceof \Carbon\Carbon
                    ? $compte->date_ouverture
                    : \Carbon\Carbon::parse($compte->date_ouverture);
                $dateMinCloture = $dateOuverture->copy()->addMonths((int) $produit->duree_min_mois);

                if (now()->lessThan($dateMinCloture)) {
                    throw ValidationException::withMessages([
                        'duree' => "Ce produit impose une durée minimale de {$produit->duree_min_mois} mois. "
                            . "Clôture possible à partir du {$dateMinCloture->format('d/m/Y')}.",
                    ]);
                }
            }

            // ============================================================
            // 4. Clôture effective
            // ============================================================
            $avant = $compte->toArray();
            $compte->update([
                'statut'       => 'CLOTURE',
                'date_cloture' => now()->toDateString(),
            ]);

            $compte->logAudit(
                'CLOSE',
                $avant,
                $compte->fresh()->toArray(),
                'Clôture compte épargne' . ($motif ? " — {$motif}" : '')
            );

            return $compte->fresh();
        });
    }

    /**
     * Annule une transaction épargne.
     *
     * Règles :
     *  - Une transaction INITIEE peut être annulée par son créateur (ou un superviseur).
     *  - Une transaction CONFIRMEE peut être annulée UNIQUEMENT par un superviseur,
     *    dans les 24h suivant la confirmation, avec contre-passation automatique du solde.
     */
    public function annuler(
        TransactionEpargne $transaction,
        int $userId,
        string $motif,
        bool $estSuperviseur = false
    ): TransactionEpargne {
        return DB::transaction(function () use ($transaction, $userId, $motif, $estSuperviseur) {

            // ============================================================
            // 1. Verrou + vérifications
            // ============================================================
            $transaction = TransactionEpargne::lockForUpdate()->findOrFail($transaction->id);
            $compte      = CompteEpargne::lockForUpdate()->findOrFail($transaction->compte_epargne_id);

            if (in_array($transaction->statut, ['ANNULEE', 'REJETEE'], true)) {
                throw ValidationException::withMessages([
                    'statut' => "Cette transaction est déjà {$transaction->statut}.",
                ]);
            }

            // ============================================================
            // 2. Cas INITIEE → simple annulation, pas de mouvement de solde
            // ============================================================
            if ($transaction->statut === 'INITIEE') {
                $avant = $transaction->toArray();

                $transaction->update([
                    'statut'            => 'ANNULEE',
                    'motif_rejet'       => $motif,
                    'date_confirmation' => now(),
                    'confirme_par'      => $userId,
                ]);

                $transaction->logAudit(
                    'CANCEL',
                    $avant,
                    $transaction->fresh()->toArray(),
                    "Annulation (avant validation) — {$motif}"
                );

                return $transaction->fresh(['compte']);
            }

            // ============================================================
            // 3. Cas CONFIRMEE → contre-passation (superviseur uniquement)
            // ============================================================
            if ($transaction->statut === 'CONFIRMEE') {

                // a) Seul un superviseur peut le faire
                if (!$estSuperviseur) {
                    throw ValidationException::withMessages([
                        'autorisation' => 'Seul un superviseur peut annuler une transaction confirmée.',
                    ]);
                }

                // b) Fenêtre de 24h
                $heuresEcoulees = $transaction->date_confirmation
                    ? $transaction->date_confirmation->diffInHours(now())
                    : null;

                if ($heuresEcoulees !== null && $heuresEcoulees > 24) {
                    throw ValidationException::withMessages([
                        'delai' => 'Le délai d\'annulation de 24h est dépassé. Utilisez une transaction de rectification.',
                    ]);
                }

                // c) Contrôle : si retrait confirmé, il faut que le compte ait assez pour re-créditer ? Non, on recrédite.
                //    Si dépôt confirmé, on doit pouvoir re-débiter → il faut vérifier que le solde le permet.
                $montant    = (float) $transaction->montant;
                $frais      = (float) $transaction->frais;
                $soldeAvant = (float) $compte->solde;

                if ($transaction->type_operation === 'RETRAIT') {
                    // Annulation d'un retrait → on re-crédite le compte
                    $montantReverse = $montant + $frais;
                    $soldeApres     = $soldeAvant + $montantReverse;
                } else {
                    // Annulation d'un dépôt → on re-débite le compte
                    $montantReverse = $montant - $frais;
                    $soldeApres     = $soldeAvant - $montantReverse;

                    if ($soldeApres < (float) $compte->produit->solde_minimum) {
                        throw ValidationException::withMessages([
                            'solde' => 'Impossible d\'annuler ce dépôt : le solde résultant serait inférieur au minimum du produit.',
                        ]);
                    }
                    if ($soldeApres < 0) {
                        throw ValidationException::withMessages([
                            'solde' => 'Impossible d\'annuler ce dépôt : le client a déjà utilisé les fonds.',
                        ]);
                    }
                }

                // d) Mise à jour du solde
                $compte->update([
                    'solde'                   => $soldeApres,
                    'date_derniere_operation' => now(),
                ]);

                // e) On marque la transaction originale ANNULEE
                $avant = $transaction->toArray();
                $transaction->update([
                    'statut'            => 'ANNULEE',
                    'motif_rejet'       => $motif,
                    'date_confirmation' => now(),
                    'confirme_par'      => $userId,
                ]);

                // f) On crée une transaction de contre-passation (traçabilité)
                $reference = $this->numeroService->generer('TRANSACTION_EPARGNE', 'Ymd');

                $contreTx = TransactionEpargne::create([
                    'reference'          => $reference,
                    'compte_epargne_id'  => $compte->id,
                    'agent_dsa_id'       => $transaction->agent_dsa_id,
                    'partenaire_id'      => $compte->partenaire_id,
                    'type_operation'     => $transaction->type_operation === 'DEPOT' ? 'RETRAIT' : 'DEPOT',
                    'montant'            => $transaction->montant,
                    'frais'              => $transaction->frais,
                    'commission_dsa'     => 0, // pas de commission sur contre-passation
                    'devise_id'          => $transaction->devise_id,
                    'mode_paiement'      => $transaction->mode_paiement,
                    'reference_paiement' => $transaction->reference,
                    'solde_avant'        => $soldeAvant,
                    'solde_apres'        => $soldeApres,
                    'statut'             => 'CONFIRMEE',
                    'latitude'           => $transaction->latitude,
                    'longitude'          => $transaction->longitude,
                    'date_operation'     => now(),
                    'date_confirmation'  => now(),
                    'confirme_par'       => $userId,
                ]);

                // g) Annuler la rémunération DSA liée
                $remuneration = RemunerationDsa::where('transaction_epargne_id', $transaction->id)->first();
                if ($remuneration) {
                    $remuneration->update([
                        'statut'           => 'ANNULEE',
                        'motif_annulation' => $motif ?? 'Annulation de la transaction d\'origine',
                    ]);
                }

                // h) Audit
                $transaction->logAudit(
                    'CANCEL',
                    $avant,
                    $transaction->fresh()->toArray(),
                    "Contre-passation (superviseur #{$userId}) — {$motif}"
                );

                $contreTx->logAudit(
                    'CREATE',
                    null,
                    $contreTx->toArray(),
                    "Contre-passation de {$transaction->reference} — {$motif}"
                );

                return $contreTx->fresh(['compte']);
            }

            throw ValidationException::withMessages([
                'statut' => "Statut non annulable : {$transaction->statut}.",
            ]);
        });
    }
}