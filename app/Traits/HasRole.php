<?php

namespace App\Traits;

use App\Models\Role;
use Illuminate\Auth\Access\AuthorizationException;

trait HasRole
{
    public function role()
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function hasRole($roleCode): bool
    {
        if (!$this->role) {
            return false;
        }
        if ($roleCode instanceof Role) {
            return $this->role->id === $roleCode->id;
        }

        return in_array($this->role->code, (array) $roleCode, true);
    }

    public function hasAnyRole(array $roleCodes): bool
    {
        return $this->hasRole($roleCodes);
    }

    public function hasAllRoles(array $roleCodes): bool
    {
        return count($roleCodes) === 1 && $this->hasRole($roleCodes);
    }

    public function assignRole($role): self
    {
        if (is_string($role)) {
            $role = Role::where('code', $role)->first();
        }
        if (!$role) {
            throw new \Exception('Rôle non trouvé');
        }

        $this->verifierDroitSurRole($role->niveau_acces ?? 0);
        $this->role_id = $role->id;
        $this->save();
        $this->unsetRelation('role');

        return $this;
    }

    public function removeRole(): self
    {
        $this->verifierDroitSurRole(0);
        $this->role_id = null;
        $this->save();
        $this->unsetRelation('role');

        return $this;
    }

    public function syncRoles($role): self
    {
        return $this->assignRole($role);
    }

    private function verifierDroitSurRole(int $niveauCible): void
    {
        $acteur = auth()->user();

        // Seeders et commandes console : aucun acteur connecté.
        if (!$acteur) {
            if (!app()->runningInConsole()) {
                throw new AuthorizationException('Action non autorisée');
            }

            return;
        }

        if ($acteur->id === $this->id) {
            throw new AuthorizationException('Vous ne pouvez pas modifier votre propre rôle');
        }

        if ($acteur->hasRole('SUPER_ADMIN')) {
            return;
        }

        if ($niveauCible >= $acteur->role_level || $this->role_level >= $acteur->role_level) {
            throw new AuthorizationException('Niveau de rôle insuffisant');
        }
    }

    public function getRoleNameAttribute(): ?string { return $this->role?->nom_role; }
    public function getRoleCodeAttribute(): ?string { return $this->role?->code; }
    public function getRoleLevelAttribute(): int { return $this->role?->niveau_acces ?? 0; }

    public function isAdmin(): bool
    {
        return $this->hasAnyRole(['ADMIN_SYSTEME', 'CHEF_AGENCE', 'SUPER_ADMIN']);
    }

    public function isSupervisor(): bool { return $this->hasRole('SUPERVISEUR'); }
    public function isCashier(): bool { return $this->hasRole('CAISSIER'); }

    public function hasPermission($permissionCode): bool
    {
        return $this->role && $this->role->hasPermission($permissionCode);
    }

    public function hasAnyPermission($permissionCodes): bool
    {
        foreach ($permissionCodes as $code) {
            if ($this->hasPermission($code)) {
                return true;
            }
        }

        return false;
    }

    public function hasAllPermissions($permissionCodes): bool
    {
        foreach ($permissionCodes as $code) {
            if (!$this->hasPermission($code)) {
                return false;
            }
        }

        return true;
    }

    public function getPermissionsAttribute() { return $this->role?->permissions ?? collect(); }
    public function getPermissionCodesAttribute() { return $this->permissions->pluck('permission_code'); }
    public function hasMinimumLevel(int $requiredLevel): bool { return $this->role_level >= $requiredLevel; }

    public function canAccessSuccursale($succursaleId): bool
    {
        if ($this->hasAnyRole(['SUPER_ADMIN', 'ADMIN_SYSTEME'])
            || $this->hasAnyPermission(['view-all-succursales', 'view-all-agences'])) {
            return true;
        }

        return $this->succursale_id !== null && $this->succursale_id == $succursaleId;
    }

    public function canManageUsers(): bool { return $this->hasAnyPermission(['create-users', 'edit-users', 'delete-users']); }
    public function canManageCaisses(): bool { return $this->hasAnyPermission(['create-caisses', 'edit-caisses', 'delete-caisses']); }
    public function canOperateCaisse(): bool { return $this->hasPermission('operate-caisses') || $this->isCashier(); }
}
