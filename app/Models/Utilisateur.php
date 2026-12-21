<?php

namespace App\Models;

use App\Mail\TwoFactorCodeMail;
use App\Models\AgentDsa\AgentDsa;
use App\Traits\Auditable;
use App\Traits\HasRole;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use PragmaRX\Google2FA\Google2FA;

class Utilisateur extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes, Auditable, HasRole;

    private const SENSIBLES = [
        'password_hash', 'salt', 'two_factor_secret',
        'two_factor_recovery_codes', 'remember_token',
    ];

    protected $table = 'utilisateurs';
    protected $guard_name = 'api';
    protected $primaryKey = 'id';

    // role_id, statut et password_hash restent assignables tant que le
    // contrôleur de gestion des utilisateurs n'a pas été audité.
    protected $fillable = [
        'matricule', 'nom_complet', 'email', 'telephone', 'role_id', 'succursale_id',
        'nom_utilisateur', 'password_hash', 'salt', 'two_factor_authentification',
        'two_factor_email_enabled', 'date_derniere_connexion', 'date_expiration_mdp',
        'compte_verrouille', 'tentatives_echec', 'statut', 'photo_profil',
        'preferences', 'email_verified_at',
    ];

    protected $hidden = self::SENSIBLES;

    protected $casts = [
        'two_factor_secret' => 'encrypted',
        'two_factor_authentification' => 'boolean',
        'two_factor_email_enabled' => 'boolean',
        'compte_verrouille' => 'boolean',
        'date_derniere_connexion' => 'datetime',
        'date_expiration_mdp' => 'date',
        'email_verified_at' => 'datetime',
        'two_factor_confirmed_at' => 'datetime',
        'verrouille_jusqua' => 'datetime',
        'preferences' => 'array',
        'tentatives_echec' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    protected $attributes = [
        'statut' => 'ACTIF',
        'tentatives_echec' => 0,
        'compte_verrouille' => false,
        'two_factor_authentification' => false,
        'two_factor_email_enabled' => false,
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($u) {
            $u->matricule = $u->matricule ?: static::genererMatricule();
            $u->date_expiration_mdp = $u->date_expiration_mdp ?: now()->addDays(90);
            $u->salt = $u->salt ?: bin2hex(random_bytes(16));
        });

        static::created(function ($u) {
            $u->logAudit('CREATION', null, Arr::except($u->getAttributes(), self::SENSIBLES));

            if ($u->succursale_id) {
                Succursale::where('id', $u->succursale_id)->increment('nombre_employes');
            }
        });

        static::updated(function ($u) {
            $changes = Arr::except($u->getChanges(), self::SENSIBLES);
            $original = [];
            foreach (array_keys($changes) as $key) {
                $original[$key] = $u->getOriginal($key);
            }
            $u->logAudit('MODIFICATION', $original, $changes);

            if ($u->wasChanged('succursale_id')) {
                if ($ancienne = $u->getOriginal('succursale_id')) {
                    Succursale::where('id', $ancienne)->decrement('nombre_employes');
                }
                if ($u->succursale_id) {
                    Succursale::where('id', $u->succursale_id)->increment('nombre_employes');
                }
            }
        });

        static::deleted(function ($u) {
            $u->logAudit('SUPPRESSION', Arr::except($u->getAttributes(), self::SENSIBLES), null);
            $u->revokeAllTokens();

            if ($u->succursale_id) {
                Succursale::where('id', $u->succursale_id)->decrement('nombre_employes');
            }
        });
    }

    public static function genererMatricule(): string
    {
        return 'EMP' . now()->format('ymdHis') . str_pad(random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }

    public function getAuthPassword()
    {
        return $this->password_hash;
    }

    public function getAuthPasswordName()
    {
        return 'password_hash';
    }

    // RELATIONS
    public function role() { return $this->belongsTo(Role::class, 'role_id'); }
    public function succursale() { return $this->belongsTo(Succursale::class, 'succursale_id'); }
    public function audits() { return $this->hasMany(AuditSysteme::class, 'id_utilisateur'); }
    public function caisses() { return $this->hasMany(Caisses::class, 'caissier_attribue', 'id'); }
    public function ecrituresComptables() { return $this->hasMany(EcrituresComptable::class, 'id_utilisateur', 'id'); }
    public function notificationsComptables() { return $this->hasMany(NotificationComptable::class, 'utilisateur_id'); }
    public function notificationsNonLues() { return $this->notificationsComptables()->unread(); }
    public function systemLogs() { return $this->hasMany(SysLogComptable::class, 'utilisateur_id'); }
    public function budgets() { return $this->hasMany(Budget::class, 'utilisateur_id'); }
    public function periodesComptables() { return $this->hasMany(PeriodesComptable::class, 'utilisateur_id'); }
    public function previsionsBudgetaires() { return $this->hasMany(PrevisionBudgetaire::class, 'utilisateur_id'); }
    public function validations() { return $this->hasMany(ValidationPrevision::class, 'validateur_id'); }
    public function ecrituresValidees() { return $this->hasMany(EcrituresComptable::class, 'valide_par'); }
    public function rapprochementsBancaires() { return $this->hasMany(RapprochementBancaire::class, 'utilisateur_id'); }
    public function immobilisations() { return $this->hasMany(Immobilisation::class, 'utilisateur_id'); }
    public function declarationsTva() { return $this->hasMany(DeclarationTva::class, 'utilisateur_id'); }
    public function bilans() { return $this->hasMany(Bilan::class, 'utilisateur_id'); }
    public function sessions() { return $this->hasMany(SessionUtilisateur::class, 'utilisateur_id'); }
    public function agentDsa() { return $this->hasOne(AgentDsa::class, 'utilisateur_id'); }

    // ATTRIBUTS
    public function getInitialesAttribute(): string
    {
        $initiales = '';
        foreach (explode(' ', (string) $this->nom_complet) as $mot) {
            if ($mot !== '') {
                $initiales .= mb_strtoupper(mb_substr($mot, 0, 1));
            }
        }

        return mb_substr($initiales, 0, 2);
    }

    public static function getUtilisateursByIds(array $ids)
    {
        $ids = collect($ids)->flatten()->filter(fn ($v) => is_numeric($v))
            ->map(fn ($v) => (int) $v)->unique()->toArray();

        if (empty($ids)) {
            return collect();
        }

        return self::whereIn('id', $ids)
            ->select('id', 'nom_complet', 'nom_utilisateur', 'matricule')
            ->get()->keyBy('id');
    }

    public function getEstActifAttribute(): bool
    {
        return $this->statut === 'ACTIF' && !$this->compte_verrouille;
    }

    public function getEstEnLigneAttribute(): bool
    {
        return Cache::has('user-is-online-' . $this->id);
    }

    public function getDerniereActiviteAttribute()
    {
        return $this->date_derniere_connexion;
    }

    public function getPermissionsListeAttribute()
    {
        if (!$this->relationLoaded('role')) {
            return collect();
        }

        return $this->role ? $this->role->permissions->pluck('permission_code') : collect();
    }

    public function getQrCode2faAttribute()
    {
        if (!$this->two_factor_secret) {
            return null;
        }

        return (new Google2FA())->getQRCodeUrl(config('app.name'), $this->email, $this->two_factor_secret);
    }

    public function getNombreNotificationsNonLuesAttribute() { return $this->notificationsNonLues()->count(); }
    public function getHasNotificationsNonLuesAttribute() { return $this->notificationsNonLues()->exists(); }
    public function getDernieresNotificationsAttribute() { return $this->notificationsComptables()->orderBy('created_at', 'desc')->limit(5)->get(); }
    public function getNombreEcrituresAttribute() { return $this->ecrituresComptables()->count(); }
    public function getNombreEcrituresEnAttenteAttribute() { return $this->ecrituresComptables()->count(); }
    public function getNiveauAccesAttribute(): int { return $this->role?->niveau_acces ?? 0; }

    // SCOPES
    public function scopeActifs($query) { return $query->where('statut', 'ACTIF')->where('compte_verrouille', false); }
    public function scopeParSuccursale($query, $id) { return $query->where('succursale_id', $id); }
    public function scopeParRole($query, $id) { return $query->where('role_id', $id); }
    public function scopeAvecNotificationsNonLues($query) { return $query->whereHas('notificationsComptables', fn ($q) => $q->whereNull('read_at')); }
    public function scopeEnLigne($query) { return $query->where('date_derniere_connexion', '>=', now()->subMinutes(5)); }
    public function scopeCompteExpire($query) { return $query->where('date_expiration_mdp', '<', now()); }

    // AUTHENTIFICATION
    public function verifierMotDePasse($password): bool
    {
        return Hash::check($password, $this->password_hash);
    }

    public function setMotDePasse($password): void
    {
        $this->password_hash = Hash::make($password);
        $this->date_expiration_mdp = now()->addDays(90);
        $this->tentatives_echec = 0;
        $this->verrouille_jusqua = null;
        $this->remember_token = Str::random(60);
        $this->save();

        $this->logAudit('CHANGEMENT_MDP', null, ['date_expiration' => $this->date_expiration_mdp]);
    }

    public function estTemporairementBloque(): bool
    {
        return $this->verrouille_jusqua !== null && $this->verrouille_jusqua->isFuture();
    }

    public function incrementerTentatives(): self
    {
        $this->increment('tentatives_echec');
        $max = (int) config('auth.max_login_attempts', 5);

        if ($this->tentatives_echec % $max === 0) {
            $minutes = min(15 * (2 ** min(intdiv($this->tentatives_echec, $max) - 1, 7)), 1440);
            $this->verrouille_jusqua = now()->addMinutes($minutes);
            $this->save();

            $this->logAudit('COMPTE_VERROUILLE', null, ['minutes' => $minutes]);
        }

        return $this;
    }

    // Ne lève jamais un blocage posé par un administrateur.
    public function resetTentatives(): self
    {
        $this->tentatives_echec = 0;
        $this->verrouille_jusqua = null;
        $this->save();

        return $this;
    }

    // À réserver au déblocage par un administrateur.
    public function deverrouiller(): self
    {
        $this->compte_verrouille = false;

        return $this->resetTentatives();
    }

    public function enregistrerConnexion($request): void
    {
        $this->date_derniere_connexion = now();
        $this->save();

        $this->logAudit('CONNEXION', null, ['ip' => $request->ip(), 'user_agent' => $request->userAgent()]);
        Cache::put('user-is-online-' . $this->id, true, now()->addMinutes(5));
    }

    public function deconnecter($request): void
    {
        $this->logAudit('DECONNEXION', null, ['ip' => $request->ip()]);
        Cache::forget('user-is-online-' . $this->id);
    }

    public function deconnecterToutesSessions($exceptCurrent = true): void
    {
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $this->id)
                ->when($exceptCurrent && request()->hasSession(),
                    fn ($q) => $q->where('id', '!=', request()->session()->getId()))
                ->delete();
        }

        $this->logAudit('DECONNEXION_TOTALE', null, ['except_current' => $exceptCurrent]);
        Cache::forget('user-is-online-' . $this->id);
    }

    public function revokeCurrentToken()
    {
        $token = $this->currentAccessToken();

        return $token ? $this->tokens()->where('id', $token->id)->delete() : false;
    }

    public function revokeAllTokens()
    {
        RefreshToken::where('utilisateur_id', $this->id)->update(['revoked_at' => now()]);

        return $this->tokens()->delete();
    }

    // 2FA - TOTP
    public function activer2FA($secret): void
    {
        $this->two_factor_secret = $secret;
        $this->two_factor_authentification = false;
        $this->save();
        $this->logAudit('2FA_ACTIVEE', null, null);
    }

    public function confirmer2FA(): void
    {
        $this->two_factor_authentification = true;
        $this->two_factor_confirmed_at = now();
        $this->save();
        $this->logAudit('2FA_CONFIRMEE', null, null);
    }

    public function desactiver2FA(): void
    {
        $this->two_factor_secret = null;
        $this->two_factor_authentification = false;
        $this->two_factor_confirmed_at = null;
        $this->two_factor_recovery_codes = null;
        $this->save();
        $this->logAudit('2FA_DESACTIVEE', null, null);
    }

    public function verifier2FA($code): bool
    {
        return $this->two_factor_secret
            ? (bool) (new Google2FA())->verifyKey($this->two_factor_secret, $code)
            : false;
    }

    public function verifier2FAActive($code): bool
    {
        if (!$this->two_factor_authentification || !$this->two_factor_secret) {
            return true;
        }

        return $this->verifier2FA($code);
    }

    public function genererCodesRecuperation(): array
    {
        $codes = [];
        for ($i = 0; $i < 8; $i++) {
            $codes[] = strtoupper(Str::random(10));
        }

        $this->two_factor_recovery_codes = json_encode(
            array_map(fn ($c) => hash('sha256', $c), $codes)
        );
        $this->save();

        return $codes;
    }

    public function verifierCodeRecuperation($code): bool
    {
        $codes = json_decode((string) $this->two_factor_recovery_codes, true) ?: [];
        $key = array_search(hash('sha256', strtoupper($code)), $codes, true);

        if ($key === false) {
            return false;
        }

        unset($codes[$key]);
        $this->two_factor_recovery_codes = json_encode(array_values($codes));
        $this->save();

        return true;
    }

    // 2FA - EMAIL
    public function activer2FAEmail(): void
    {
        $this->two_factor_email_enabled = true;
        $this->save();
        $this->logAudit('2FA_EMAIL_ACTIVEE', null, null);
    }

    public function desactiver2FAEmail(): void
    {
        $this->two_factor_email_enabled = false;
        Cache::forget('2fa_email_' . $this->id);
        $this->save();
        $this->logAudit('2FA_EMAIL_DESACTIVEE', null, null);
    }

    public function genererEtEnvoyerCode2FAEmail()
    {
        $code = sprintf('%06d', random_int(0, 999999));

        Cache::put('2fa_email_' . $this->id, [
            'code' => Hash::make($code),
            'expires_at' => now()->addMinutes(10),
        ], now()->addMinutes(10));

        dispatch(function () use ($code) {
            try {
                Mail::to($this->email)->send(new TwoFactorCodeMail($code, $this));
            } catch (\Exception $e) {
                Log::error('Erreur envoi email 2FA', ['user_id' => $this->id, 'error' => $e->getMessage()]);
            }
        })->afterResponse();

        return true;
    }

    public function verifierCode2FAEmail($code): bool
    {
        $cached = Cache::get('2fa_email_' . $this->id);

        if (!$cached || now()->gt($cached['expires_at']) || !Hash::check($code, $cached['code'])) {
            Log::warning('Code 2FA refusé', ['user_id' => $this->id]);

            return false;
        }

        Cache::forget('2fa_email_' . $this->id);

        return true;
    }

    // RÔLES
    public function isSuperAdmin(): bool { return $this->role?->code === 'SUPER_ADMIN'; }
    public function isAuditeur(): bool { return $this->role?->code === 'AUDITEUR'; }
    public function isComptableHolding(): bool { return $this->role?->code === 'COMPTABLE_HOLDING'; }
    public function isChefAgence(): bool { return $this->role?->code === 'CHEF_AGENCE'; }
    public function isCaissier(): bool { return $this->role?->code === 'CAISSIER'; }
    public function isChefOperation(): bool { return $this->role?->code === 'CHEF_OPERATIONS'; }

    public function peutAccederSuccursale($succursaleId): bool
    {
        return $this->canAccessSuccursale($succursaleId);
    }

    // NOTIFICATIONS
    public function marquerToutesNotificationsLues() { return $this->notificationsComptables()->unread()->update(['read_at' => now()]); }
    public function nettoyerVieillesNotifications() { return $this->notificationsComptables()->shouldDelete()->delete(); }
    public function creerNotification($data) { return $this->notificationsComptables()->create($data); }
    public function envoyerNotificationTempsReel($notification) { broadcast(new \App\Events\NotificationComptableEvent($notification, $this->id)); }

    public function toArray()
    {
        $array = parent::toArray();
        $array['initiales'] = $this->initiales;
        $array['est_actif'] = $this->est_actif;
        $array['est_en_ligne'] = $this->est_en_ligne;
        $array['derniere_activite'] = $this->derniere_activite;
        $array['permissions'] = $this->permissions_liste;
        $array['nombre_notifications_non_lues'] = $this->nombre_notifications_non_lues;
        $array['nombre_ecritures_en_attente'] = $this->nombre_ecritures_en_attente;

        return $array;
    }

    public static function extrairePrenom(string $nomComplet): string
    {
        return Str::before($nomComplet, ' ');
    }

    public static function extraireServiceCoffre(string $nomCoffre): string
    {
        return self::extrairePrenom(Str::after($nomCoffre, ' '));
    }
}
