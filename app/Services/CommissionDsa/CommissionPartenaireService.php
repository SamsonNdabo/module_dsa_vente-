<?php

namespace App\Services\CommissionDsa;

use App\Models\{
    CommissionDsa\CommissionPartenaire, CommissionDsa\RegleCommission, Transaction\TransactionEpargne,
    Epargne\CompteEpargne, AgentDsa\RemunerationDsa, Epargne\ProduitEpargne
};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CommissionPartenaireService
{
    /**
     * Crée la commission partenaire (ce que le partenaire DOIT reverser à STAREHE).
     *
     * @param float              $f             montant que le partenaire doit reverser
     * @param RegleCommission|null $regle        règle utilisée (pour traçabilité)
     */
    public function creerPourTransaction(
        TransactionEpargne $tx,
        ?float $f = null,
        ?RegleCommission $regle = null
    ): ?CommissionPartenaire {
        $compte = CompteEpargne::find($tx->compte_epargne_id);
        if (!$compte) return null;

        $produit = $compte->produit;
        if (!$produit || $produit->partenaire_id === null) {
            return null;
        }

        $fraisClient = (float) $tx->frais;

        // Auto-dérivation si $f absent (compat tests / usage simple)
        if ($f === null) {
            $regle = $regle ?: RegleCommission::resoudre(
                'PARTENAIRE',
                $tx->type_operation,
                $produit->partenaire_id,
                $produit->id
            );

            // Même règle : le produit prime dès qu'il y a des frais
            if ($fraisClient > 0) {
                $f = $fraisClient;
            } elseif ($regle) {
                $f = $regle->calculer((float) $tx->montant, $fraisClient);
            } else {
                $f = 0;
            }
        }

        if ($f <= 0) return null;

        // Traçabilité : base_calcul et taux doivent refléter la SOURCE réelle de F
        $sourceEstFrais = ($fraisClient > 0 && abs($f - $fraisClient) < 0.0001);

        if ($sourceEstFrais) {
            $baseCalcul = $fraisClient;
            $taux       = (float) $tx->montant > 0
                ? round(($fraisClient / (float) $tx->montant) * 100, 4)
                : 0;
        } elseif ($regle?->base_calcul === 'MONTANT_FIXE') {
            $baseCalcul = (float) $regle->montant_fixe;
            $taux       = (float) $regle->taux;
        } elseif ($regle?->base_calcul === 'MONTANT_TRANSACTION') {
            $baseCalcul = (float) $tx->montant;
            $taux       = (float) $regle->taux;
        } else {
            // fallback : règle COMMISSION_RECUE sur frais (mais frais = 0 ici)
            $baseCalcul = $fraisClient;
            $taux       = (float) ($regle?->taux ?? 0);
        }

        return CommissionPartenaire::create([
            'partenaire_id'          => $produit->partenaire_id,
            'transaction_epargne_id' => $tx->id,
            'produit_epargne_id'     => $produit->id,
            'type_operation'         => $tx->type_operation,
            'devise_id'              => $tx->devise_id,
            'base_calcul'            => $baseCalcul,
            'taux'                   => $taux,
            'montant_theorique'      => $f,
            'statut'                 => 'CALCULEE',
            'periode'                => now()->format('Y-m'),
        ]);
    }

    /**
     * Enregistre la réception effective (C) et l'écart F − C.
     * Recalcule rémunération + net STAREHE.
     */
    public function enregistrerReception(
        CommissionPartenaire $cp,
        float $montantRecu,
        int $userId,
        ?string $commentaire = null
    ): CommissionPartenaire {
        return DB::transaction(function () use ($cp, $montantRecu, $userId, $commentaire) {
            $cp = CommissionPartenaire::lockForUpdate()->findOrFail($cp->id);

            if (in_array($cp->statut, ['RECUE', 'ANNULEE'], true)) {
                throw ValidationException::withMessages([
                    'statut' => "Cette commission est déjà {$cp->statut}.",
                ]);
            }

            $ecart = round((float) $cp->montant_theorique - $montantRecu, 4);

            $cp->update([
                'montant_confirme' => $montantRecu,
                'montant_recu'     => $montantRecu,
                'ecart'            => $ecart,
                'statut'           => abs($ecart) > 0.01 ? 'ECART' : 'RECUE',
                'date_reception'   => now()->toDateString(),
                'valide_par'       => $userId,
                'commentaire'      => $commentaire,
            ]);

            $this->recalculerRemuneration($cp);

            $cp->logAudit('UPDATE', null, $cp->fresh()->toArray(),
                "Réception commission partenaire ({$montantRecu}, écart {$ecart})");

            return $cp->fresh();
        });
    }

    /**
     * Recalcule la rémunération DSA sur le montant réellement reçu (C).
     */
    protected function recalculerRemuneration(CommissionPartenaire $cp): void
    {
        $remunerations = RemunerationDsa::where('commission_partenaire_id', $cp->id)->get();

        foreach ($remunerations as $remu) {
            $regleAgent = RegleCommission::resoudre(
                'AGENT_DSA',
                $cp->type_operation,
                $cp->partenaire_id,
                $cp->produit_epargne_id
            );

            if (!$regleAgent) continue;

            if ($regleAgent->base_calcul === 'COMMISSION_RECUE') {
                $nouveauMontant = $regleAgent->calculer(
                    (float) $cp->base_calcul,
                    (float) $cp->montant_recu
                );
            } else {
                $nouveauMontant = $regleAgent->calculer((float) $cp->base_calcul);
            }

            $remu->update([
                'base_calcul'      => (float) $cp->montant_recu,
                'taux'             => (float) $regleAgent->taux,
                'montant_du'       => $nouveauMontant,
                'provisoire'       => false,
                'base_calcul_type' => $regleAgent->base_calcul,
            ]);
        }

        // Net STAREHE = C − Σ remu
        $tx = $cp->transactionEpargne;
        if ($tx && $tx->transaction_globale_id) {
            $txGlobale = \App\Models\Transaction_Globale::find($tx->transaction_globale_id);
            if ($txGlobale) {
                $totalRemu = RemunerationDsa::where('commission_partenaire_id', $cp->id)
                    ->sum('montant_du');

                $netReel = round((float) ($cp->montant_recu ?? 0) - (float) $totalRemu, 4);

                $txGlobale->update(['commission_starehe' => (string) $netReel]);
            }
        }
    }
}