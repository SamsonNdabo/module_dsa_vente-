<?php

namespace App\Models\Transaction;

use Illuminate\Database\Eloquent\Model;
use App\Models\transaction_globale; 
use App\Models\Devise; 
use App\Models\Role;

class Seuil_Transactionnels extends Model
{
    protected $table      = 'seuil_transactionnels';
    public    $timestamps = false;

    protected $fillable = [
        'type_transaction',
        'devise_id',
        'role_id',
        'montant_min',
        'montant_max',
        'niveau_alerte',
    ];

    protected $casts = [
        'montant_min' => 'decimal:4',
        'montant_max' => 'decimal:4',
    ];


    public function devise()
    {
        return $this->belongsTo(Devise::class);
    }

    public function role()
    {
        return $this->belongsTo(Role::class); // ou Spatie\Permission\Models\Role
    }

    public function transactions()
    {
        return $this->hasMany(transaction_globale::class, 'id_seuil_transaction');
    }

    // ============================================================
    // SCOPES
    // ============================================================

    public function scopeParType($query, string $type)
    {
        return $query->where('type_transaction', $type);
    }

    // ============================================================
    // LOGIQUE MÉTIER
    // ============================================================

/**
 * Détecte le seuil applicable selon la nouvelle logique.
 * Priorités :
 * 1) type + devise + rôle + montant valide → retourne le seuil trouvé
 * 2) type + devise + rôle (sans montant) → retourne un seuil factice avec niveau_alerte = 'CRITIQUE'
 * 3) type + devise (ou type+rôle, devise+rôle) + montant valide → retourne le seuil trouvé
 * 4) sinon → null
 */
public static function detecter(string $type, float $montant, ?int $deviseId = null, ?int $roleId = null)
{
    // 1. Recherche avec les 3 critères + intervalle
    $seuil = self::where('type_transaction', $type)
        ->where('montant_min', '<=', $montant)
        ->where(function ($q) use ($montant) {
            $q->where('montant_max', '>=', $montant)
              ->orWhereNull('montant_max');
        })
        ->when($deviseId !== null, function ($q) use ($deviseId) {
            return $q->where('devise_id', $deviseId);
        })
        ->when($roleId !== null, function ($q) use ($roleId) {
            return $q->where('role_id', $roleId);
        })
        ->orderBy('montant_max', 'ASC')
        ->first();

    if ($seuil) {
        return $seuil;
    }

    // 2. Vérifier s'il existe un seuil avec les 3 critères (sans intervalle)
    $seuilCritique = self::where('type_transaction', $type)
        ->when($deviseId !== null, function ($q) use ($deviseId) {
            return $q->where('devise_id', $deviseId);
        })
        ->when($roleId !== null, function ($q) use ($roleId) {
            return $q->where('role_id', $roleId);
        })
        ->first();

    if ($seuilCritique) {
        // Créer une instance factice du modèle avec niveau_alerte = 'CRITIQUE'
        $fake = new self();
        $fake->id = $seuilCritique->id;
        $fake->type_transaction = $seuilCritique->type_transaction;
        $fake->devise_id = $seuilCritique->devise_id;
        $fake->role_id = $seuilCritique->role_id;
        $fake->montant_min = $seuilCritique->montant_min;
        $fake->montant_max = $seuilCritique->montant_max;
        $fake->niveau_alerte = 'CRITIQUE';
        return $fake;
    }

    // 3. Recherche avec 2 critères (combinaisons) + intervalle
    $combinaisons = [];

    if ($deviseId !== null && $roleId !== null) {
        $combinaisons[] = ['devise_id' => $deviseId, 'role_id' => null];
        $combinaisons[] = ['devise_id' => null, 'role_id' => $roleId];
    } elseif ($deviseId !== null) {
        $combinaisons[] = ['devise_id' => $deviseId, 'role_id' => null];
    } elseif ($roleId !== null) {
        $combinaisons[] = ['devise_id' => null, 'role_id' => $roleId];
    }

    foreach ($combinaisons as $comb) {
        $seuil = self::where('type_transaction', $type)
            ->where('montant_min', '<=', $montant)
            ->where(function ($q) use ($montant) {
                $q->where('montant_max', '>=', $montant)
                  ->orWhereNull('montant_max');
            })
            ->when($comb['devise_id'] !== null, function ($q) use ($comb) {
                return $q->where('devise_id', $comb['devise_id']);
            })
            ->when($comb['role_id'] !== null, function ($q) use ($comb) {
                return $q->where('role_id', $comb['role_id']);
            })
            ->orderBy('montant_max', 'ASC')
            ->first();

        if ($seuil) {
            return $seuil;
        }
    }

    return null;
}


    // Savoir si un montant est critique
    public static function estCritique(
        string $type,
        float $montant,
        ?int $deviseId = null,
        ?int $roleId = null
    ): bool {
        $seuil = self::detecter($type, $montant, $deviseId, $roleId);
        return $seuil && $seuil->niveau_alerte === 'CRITIQUE';
    }

    public static function necessiteAlerte(
        string $type,
        float $montant,
        ?int $deviseId = null,
        ?int $roleId = null
    ): bool {
        $seuil = self::detecter($type, $montant, $deviseId, $roleId);
        return $seuil && in_array($seuil->niveau_alerte, ['ELEVE', 'CRITIQUE', 'MOYEN']);
    }
}