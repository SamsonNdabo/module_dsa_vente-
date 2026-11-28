<?php

namespace App\Models\Epargne;

use Illuminate\Database\Eloquent\Model;
use App\Models\{
    ProduitEpargne, 
    Partenaire\Partenaire
};

class ParametreEpargne extends Model
{
    protected $table = 'parametres_epargne';

    protected $fillable = [
        'produit_epargne_id',
        'type_limite',
        'valeur_max',
        'role_cible',
        'actif',
        'partenaire_id',
    ];

    protected $casts = [
        'valeur_max' => 'decimal:4',
        'actif'      => 'boolean',
    ];

    // ============================================================
    // RELATIONS
    // ============================================================

    public function produit()
    {
        return $this->belongsTo(ProduitEpargne::class, 'produit_epargne_id');
    }

    public function partenaire()
    {
        return $this->belongsTo(Partenaire::class, 'partenaire_id');
    }

    // ============================================================
    // SCOPES
    // ============================================================

    public function scopeActif($q)
    {
        return $q->where('actif', true);
    }

    public function scopeParType($q, string $type)
    {
        return $q->where('type_limite', $type);
    }

    public function scopePourProduit($q, ?int $produitId)
    {
        return $produitId ? $q->where('produit_epargne_id', $produitId) : $q->whereNull('produit_epargne_id');
    }

    public function scopePourRole($q, ?string $role)
    {
        return $role ? $q->where('role_cible', $role) : $q->whereNull('role_cible');
    }

    // ============================================================
    // LOGIQUE MÉTIER — Récupérer le plafond applicable
    // ============================================================

    /**
     * Résout le plafond applicable selon la cascade de priorité :
     *   Du plus spécifique (produit + partenaire + rôle) au plus global (NULL + NULL + NULL).
     *
     * @param  string      $type        DEPOT_JOURNALIER | RETRAIT_JOURNALIER | SOLDE_MAX
     * @param  int|null    $produitId
     * @param  int|null    $partenaireId
     * @param  string|null $role        DSA | SUPERVISEUR | CLIENT | null
     */
    public static function plafondApplicable(
        string $type,
        ?int $produitId = null,
        ?int $partenaireId = null,
        ?string $role = null
    ): ?float {
        // Ordre de priorité (du plus spécifique au plus général)
        $candidats = [
            // 3 critères
            ['produit' => $produitId,    'partenaire' => $partenaireId, 'role' => $role],
            ['produit' => $produitId,    'partenaire' => $partenaireId, 'role' => null],
            ['produit' => $produitId,    'partenaire' => null,          'role' => $role],
            ['produit' => null,          'partenaire' => $partenaireId, 'role' => $role],

            // 2 critères
            ['produit' => $produitId,    'partenaire' => null,          'role' => null],
            ['produit' => null,          'partenaire' => $partenaireId, 'role' => null],
            ['produit' => null,          'partenaire' => null,          'role' => $role],

            // 1 critère (défaut global)
            ['produit' => null,          'partenaire' => null,          'role' => null],
        ];

        foreach ($candidats as $c) {
            $param = self::query()
                ->actif()
                ->parType($type)
                ->when($c['produit']    !== null, fn($q) => $q->where('produit_epargne_id', $c['produit']))
                ->when($c['produit']    === null, fn($q) => $q->whereNull('produit_epargne_id'))
                ->when($c['partenaire'] !== null, fn($q) => $q->where('partenaire_id', $c['partenaire']))
                ->when($c['partenaire'] === null, fn($q) => $q->whereNull('partenaire_id'))
                ->when($c['role']       !== null, fn($q) => $q->where('role_cible', $c['role']))
                ->when($c['role']       === null, fn($q) => $q->whereNull('role_cible'))
                ->first();

            if ($param) {
                return (float) $param->valeur_max;
            }
        }

        return null;
    }
}