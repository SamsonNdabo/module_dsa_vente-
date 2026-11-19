<?php

namespace App\Traits;

use App\Models\Utilisateur;
use Illuminate\Database\Eloquent\Builder;

trait HasVisibilityScope
{
    /**
     * Filtre automatiquement les requêtes selon le rôle de l'utilisateur connecté.
     */
    public function scopeVisiblePour(Builder $query, ?Utilisateur $user): Builder
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        // 1. Le SUPER_ADMIN voit tout sans restriction
        if ($user->hasRole(['SUPER_ADMIN'])) {
            return $query;
        }

        $table = $this->getTable();
        $colonnes = $this->getConnection()->getSchemaBuilder()->getColumnListing($table);

        // 2. Superviseur / Chef d'agence : voit ce qui est lié à lui ou à sa succursale
        if ($user->hasRole(['SUPERVISEUR', 'CHEF_AGENCE'])) {
            return $query->where(function (Builder $q) use ($user, $colonnes) {
                $aUnFiltre = false;

                if (in_array('superviseur_id', $colonnes)) {
                    $q->orWhere('superviseur_id', $user->id);
                    $aUnFiltre = true;
                }

                if (in_array('succursale_id', $colonnes) && $user->succursale_id) {
                    $q->orWhere('succursale_id', $user->succursale_id);
                    $aUnFiltre = true;
                }

                if (method_exists($this, 'zone')) {
                    $q->orWhereHas('zone', fn ($z) => $z->where('superviseur_id', $user->id));
                    $aUnFiltre = true;
                }

                if (! $aUnFiltre) {
                    $q->whereRaw('1 = 0');
                }
            });
        }

        // 3. Agent DSA : ne voit que ses propres enregistrements
        if ($user->hasRole(['AGENT_DSA'])) {
            if (in_array('utilisateur_id', $colonnes)) {
                return $query->where('utilisateur_id', $user->id);
            }

            if (method_exists($this, 'agentsDsa')) {
                return $query->whereHas('agentsDsa', fn ($a) => $a->where('utilisateur_id', $user->id));
            }
        }

        return $query->whereRaw('1 = 0');
    }
}