<?php

namespace App\Models\CommissionDsa;

use Illuminate\Database\Eloquent\Model;
use App\Models\{
    Partenaire\Partenaire, 
    Epargne\ProduitEpargne
};

class RegleCommission extends Model
{
    protected $table = 'regles_commissions';

    protected $fillable = [
        'partenaire_id', 'produit_epargne_id',
        'type_beneficiaire', 'type_operation', 'base_calcul',
        'taux', 'montant_fixe',
        'actif',
    ];

    protected $casts = [
        'taux'         => 'decimal:4',
        'montant_fixe' => 'decimal:4',
        'actif'        => 'boolean',
    ];

    public function partenaire() { return $this->belongsTo(Partenaire::class); }
    public function produit()    { return $this->belongsTo(ProduitEpargne::class, 'produit_epargne_id'); }

    public function scopeActif($q)
    {
        return $q->where('actif', true);
    }

    /**
     * Cascade du plus spécifique au plus général :
     *   1. (partenaire, produit)
     *   2. (NULL,       produit)   ← produit prime
     *   3. (partenaire, NULL)
     *   4. (NULL,       NULL)
     *
     * Une seule règle active par périmètre (contrainte applicative
     * dans RegleCommissionController::store). Si doublon accidentel,
     * la plus récente gagne.
     */
    public static function resoudre(
        string $typeBeneficiaire,
        string $typeOperation,
        ?int $partenaireId,
        ?int $produitId
    ): ?self {
        $candidats = [
            ['p' => $partenaireId, 'pr' => $produitId],
            ['p' => null,          'pr' => $produitId],
            ['p' => $partenaireId, 'pr' => null],
            ['p' => null,          'pr' => null],
        ];

        foreach ($candidats as $c) {
            $query = self::query()
                ->actif()
                ->where('type_beneficiaire', $typeBeneficiaire)
                ->where('type_operation', $typeOperation);

            $query = $c['p'] === null
                ? $query->whereNull('partenaire_id')
                : $query->where('partenaire_id', $c['p']);

            $query = $c['pr'] === null
                ? $query->whereNull('produit_epargne_id')
                : $query->where('produit_epargne_id', $c['pr']);

            $regle = $query->latest('id')->first();
            if ($regle) return $regle;
        }

        return null;
    }

    /**
     * Calcule un montant selon le mode :
     *   MONTANT_TRANSACTION → taux% × montant_tx
     *   COMMISSION_RECUE    → taux% × base_recue (frais client / montant reçu)
     *   MONTANT_FIXE        → montant_fixe
     */
    public function calculer(float $montantTransaction, ?float $baseRecue = null): float
    {
        return match ($this->base_calcul) {
            'MONTANT_TRANSACTION' => round($montantTransaction * (float) $this->taux / 100, 4),
            'COMMISSION_RECUE'    => $baseRecue !== null
                                        ? round($baseRecue * (float) $this->taux / 100, 4)
                                        : 0,
            'MONTANT_FIXE'        => (float) $this->montant_fixe,
            default               => 0,
        };
    }
}