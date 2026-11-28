<?php

namespace App\Services\Agent;

use App\Models\AgentDsa\RemunerationDsa;
use App\Models\Epargne\CompteEpargne;
use App\Models\Transaction\TransactionEpargne;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RemunerationService
{
    /**
     * Crée une rémunération théorique pour une transaction épargne confirmée.
     * Appelée automatiquement dans EpargneService::appliquerConfirmation()
     * si commission_dsa > 0.
     */
    public function creerPourTransaction(TransactionEpargne $tx, float $montantCommission): ?RemunerationDsa
    {
        if ($montantCommission <= 0) return null;

        $compte = CompteEpargne::find($tx->compte_epargne_id);
        if (!$compte) return null;

        // Taux effectif appliqué sur la base (montant de la transaction)
        $taux = (float) $tx->montant > 0
            ? round(($montantCommission / (float) $tx->montant) * 100, 4)
            : 0;

        return RemunerationDsa::create([
            'agent_dsa_id'         => $tx->agent_dsa_id,
            'transaction_epargne_id' => $tx->id,
            'partenaire_id'        => $compte->partenaire_id,
            'produit_epargne_id'   => $compte->produit_epargne_id,
            'type_operation'       => $tx->type_operation,
            'base_calcul'          => (float) $tx->montant,
            'taux'                 => $taux,
            'montant_du'           => $montantCommission,
            'montant_paye'         => 0,
            'statut'               => 'CALCULEE',
            'periode'              => now()->format('Y-m'),
        ]);
    }

    /**
     * Valide une rémunération (statut CALCULEE → VALIDEE).
     */
    public function valider(RemunerationDsa $r, int $validateurId): RemunerationDsa
    {
        //  GARDE-FOU principale : rémunération provisoire
        if ($r->provisoire) {
            throw ValidationException::withMessages([
                'provisoire' => "Impossible de valider/payer une rémunération provisoire. "
                    . "Attendez la réception de la commission partenaire.",
            ]);
        }

        // 2. Garde secondaire : si FK renseigné, la commission doit être reçue
        if ($r->commission_partenaire_id) {
            $cp = $r->commissionPartenaire;
            if ($cp && !in_array($cp->statut, ['RECUE', 'ECART'], true)) {
                throw ValidationException::withMessages([
                    'commission_partenaire' => "La commission partenaire liée n'est pas encore reçue "
                        . "(statut actuel : {$cp->statut}).",
                ]);
            }
        }

        if ($r->statut !== 'CALCULEE') {
            throw ValidationException::withMessages([
                'statut' => "Seule une rémunération CALCULEE peut être validée.",
            ]);
        }
        $avant = $r->toArray();
        $r->update([
            'statut'          => 'VALIDEE',
            'date_validation' => now()->toDateString(),
            'valide_par'      => $validateurId,
        ]);
        $r->logAudit('VALIDATE', $avant, $r->fresh()->toArray(), 'Validation rémunération DSA');
        return $r->fresh();
    }

    /**
     * Marque une rémunération comme payée.
     */
    public function payer(RemunerationDsa $r, int $payeurId, ?float $montantPaye = null): RemunerationDsa
    {
        //  GARDE-FOU principale : rémunération provisoire
        if ($r->provisoire) {
            throw ValidationException::withMessages([
                'provisoire' => "Impossible de valider/payer une rémunération provisoire. "
                    . "Attendez la réception de la commission partenaire.",
            ]);
        }

        // 2. Garde secondaire : si FK renseigné, la commission doit être reçue
        if ($r->commission_partenaire_id) {
            $cp = $r->commissionPartenaire;
            if ($cp && !in_array($cp->statut, ['RECUE', 'ECART'], true)) {
                throw ValidationException::withMessages([
                    'commission_partenaire' => "La commission partenaire liée n'est pas encore reçue "
                        . "(statut actuel : {$cp->statut}).",
                ]);
            }
        }

        if (!in_array($r->statut, ['VALIDEE', 'CALCULEE'], true)) {
            throw ValidationException::withMessages([
                'statut' => "Seule une rémunération CALCULEE ou VALIDEE peut être payée.",
            ]);
        }
        $montant = $montantPaye ?? (float) $r->montant_du;
        if ($montant > (float) $r->montant_du) {
            throw ValidationException::withMessages([
                'montant_paye' => "Le montant payé ne peut pas dépasser le montant dû ({$r->montant_du}).",
            ]);
        }
        $avant = $r->toArray();
        $r->update([
            'statut'        => 'PAYEE',
            'montant_paye'  => $montant,
            'date_paiement' => now()->toDateString(),
            'paye_par'      => $payeurId,
        ]);
        $r->logAudit('PAY', $avant, $r->fresh()->toArray(), "Paiement rémunération DSA ({$montant})");
        return $r->fresh();
    }

    /**
     * Annule une rémunération (si non payée).
     */
    public function annuler(RemunerationDsa $r, int $userId, string $motif): RemunerationDsa
    {
        if ($r->statut === 'PAYEE') {
            throw ValidationException::withMessages([
                'statut' => "Impossible d'annuler une rémunération déjà payée.",
            ]);
        }
        $avant = $r->toArray();
        $r->update([
            'statut'           => 'ANNULEE',
            'motif_annulation' => $motif,
        ]);
        $r->logAudit('CANCEL', $avant, $r->fresh()->toArray(), "Annulation : {$motif}");
        return $r->fresh();
    }

    /**
     * Paiement en masse (bulk) pour un agent et une période.
     */
    public function payerMasse(int $agentDsaId, string $periode, int $deviseId, int $payeurId): array
    {
        $remunerations = RemunerationDsa::where('agent_dsa_id', $agentDsaId)
            ->where('periode', $periode)
            ->where('devise_id', $deviseId)          // ← filtre devise
            ->whereIn('statut', ['CALCULEE', 'VALIDEE'])
            ->lockForUpdate()
            ->get();
        return DB::transaction(function () use ($agentDsaId, $periode, $deviseId, $payeurId) {
            $remunerations = RemunerationDsa::where('agent_dsa_id', $agentDsaId)
                ->where('periode', $periode)
                ->where('devise_id', $deviseId)
                ->whereIn('statut', ['CALCULEE','VALIDEE'])
                ->lockForUpdate()
                ->get();

            $total = 0;
            foreach ($remunerations as $r) {
                $this->payer($r, $payeurId);
                $total += (float) $r->montant_paye;
            }
            return [
                'nb_payees' => $remunerations->count(),
                'total_paye'=> round($total, 4),
            ];
        });
    }
}