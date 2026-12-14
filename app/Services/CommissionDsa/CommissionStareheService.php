<?php

namespace App\Services\CommissionDsa;

use App\Models\{
    CommissionDsa\CommissionStarehe, Transaction\TransactionEpargne, Epargne\CompteEpargne,
    CommissionDsa\RegleCommission, AgentDsa\RemunerationDsa,
};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CommissionStareheService
{
    /**
     * Crée la commission STAREHE (= les frais perçus sur un produit interne).
     */
    public function creerPourTransaction(
        TransactionEpargne $tx,
        float $f
    ): ?CommissionStarehe {
        if ($f <= 0) return null;

        $compte  = CompteEpargne::find($tx->compte_epargne_id);
        if (!$compte) return null;

        $produit = $compte->produit;
        if (!$produit || $produit->partenaire_id !== null) {
            return null;   // sécurité : pas de CS sur produit partenaire
        }

        $isCash = $tx->mode_paiement === 'CASH';

        return CommissionStarehe::create([
            'transaction_epargne_id' => $tx->id,
            'produit_epargne_id'     => $produit->id,
            'type_operation'         => $tx->type_operation,
            'devise_id'              => $tx->devise_id,
            'agent_dsa_id'           => $tx->agent_dsa_id,
            'base_calcul'            => (float) $tx->montant,
            'taux'                   => (float) $produit->frais_depot_pct
                                            ?: (float) $produit->frais_retrait_pct,
            'montant_theorique'      => $f,
            'montant_recu'           => $isCash ? $f : null,
            'ecart'                  => 0,
            'statut'                 => $isCash ? 'RECUE' : 'CALCULEE',
            'periode'                => now()->format('Y-m'),
            'date_reception'         => $isCash ? now()->toDateString() : null,
        ]);
    }

    public function enregistrerReception(
        CommissionStarehe $cs,
        float $montantRecu,
        int $userId,
        ?string $commentaire = null
    ): CommissionStarehe {
        return DB::transaction(function () use ($cs, $montantRecu, $userId, $commentaire) {
            $cs = CommissionStarehe::lockForUpdate()->findOrFail($cs->id);

            if (in_array($cs->statut, ['RECUE', 'ANNULEE'], true)) {
                throw ValidationException::withMessages([
                    'statut' => "Cette commission est déjà {$cs->statut}.",
                ]);
            }

            $ecart = round((float) $cs->montant_theorique - $montantRecu, 4);

            $cs->update([
                'montant_recu'   => $montantRecu,
                'ecart'          => $ecart,
                'statut'         => 'RECUE',
                'date_reception' => now()->toDateString(),
                'valide_par'     => $userId,
                'commentaire'    => $commentaire,
            ]);

            $this->recalculerRemuneration($cs);

            $cs->logAudit('UPDATE', null, $cs->fresh()->toArray(),
                "Réception commission STAREHE ({$montantRecu})");

            return $cs->fresh();
        });
    }

    protected function recalculerRemuneration(CommissionStarehe $cs): void
    {
        $remunerations = RemunerationDsa::where('commission_starehe_id', $cs->id)->get();

        foreach ($remunerations as $remu) {
            $regleAgent = RegleCommission::resoudre(
                'AGENT_DSA',
                $cs->type_operation,
                null,
                $cs->produit_epargne_id
            );

            if (!$regleAgent) continue;

            if ($regleAgent->base_calcul === 'COMMISSION_RECUE') {
                $nouveauMontant = $regleAgent->calculer(
                    (float) $cs->base_calcul,
                    (float) $cs->montant_recu
                );
            } else {
                $nouveauMontant = $regleAgent->calculer((float) $cs->base_calcul);
            }

            $remu->update([
                'base_calcul'      => (float) $cs->montant_recu,
                'taux'             => (float) $regleAgent->taux,
                'montant_du'       => $nouveauMontant,
                'provisoire'       => false,
                'base_calcul_type' => $regleAgent->base_calcul,
            ]);
        }
    }
}