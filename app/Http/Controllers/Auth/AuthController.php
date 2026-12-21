<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\RefreshToken;
use App\Models\Utilisateur;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    private const ECHEC_LOGIN = 'Identifiants incorrects ou compte temporairement bloqué';

    public function login(Request $request)
    {
        return $this->authentifier($request, 'web');
    }

    public function loginMobile(Request $request)
    {
        return $this->authentifier($request, 'mobile');
    }

    private function authentifier(Request $request, string $canal)
    {
        $request->validate([
            'nom_utilisateur' => 'required|string|max:191',
            'mot_de_passe' => 'required|string|max:255',
            'two_factor_code' => 'nullable|string|max:10',
            'request_email_code' => 'nullable|boolean',
            'remember' => 'nullable|boolean',
        ]);

        $user = $this->findUser($request->nom_utilisateur);

        // Hash factice : temps de réponse proche si le compte n'existe pas.
        $hash = $user?->password_hash ?? Cache::rememberForever(
            'auth_dummy_hash',
            fn () => Hash::make(Str::random(40))
        );
        $motDePasseValide = Hash::check($request->mot_de_passe, $hash);

        if ($user && $user->estTemporairementBloque()) {
            return $this->reponseErreur(self::ECHEC_LOGIN, 401);
        }

        if (!$user || !$motDePasseValide) {
            $user?->incrementerTentatives();

            return $this->reponseErreur(self::ECHEC_LOGIN, 401);
        }

        if ($erreur = $this->checkAccountStatus($user)) {
            return $erreur;
        }

        $type = $this->typeDeuxFacteurs($user);

        if ($type !== null) {
            $code = $request->input('two_factor_code');

            if ($type === 'email' && $request->boolean('request_email_code')) {
                if (!$this->envoyerCode($user)) {
                    return $this->reponseErreur('Trop de codes demandés, patientez', 429);
                }

                return $this->twoFactorRequired($user, $type, $canal, $request);
            }

            if (!$code) {
                return $this->twoFactorRequired($user, $type, $canal, $request);
            }

            if (!$this->verifierSecondFacteur($user, $type, $code)) {
                return $this->reponseErreur('Code de vérification invalide ou expiré', 401);
            }
        }

        return $canal === 'web'
            ? $this->completeWebLogin($user, $request, $request->boolean('remember'))
            : $this->completeMobileLogin($user, $request);
    }

    public function verifyEmail2faCode(Request $request)
    {
        return $this->verifierChallenge($request, 'web');
    }

    public function verifyMobileEmail2faCode(Request $request)
    {
        return $this->verifierChallenge($request, 'mobile');
    }

    private function verifierChallenge(Request $request, string $canal)
    {
        $request->validate([
            'challenge_token' => 'required|string|size:64',
            'code' => 'required|string|max:10',
        ]);

        [$user, $challenge] = $this->lireChallenge($request->challenge_token);

        if (!$user || $challenge['canal'] !== $canal || $user->estTemporairementBloque()) {
            return $this->reponseErreur('Session de vérification expirée', 401);
        }

        if ($erreur = $this->checkAccountStatus($user)) {
            return $erreur;
        }

        if (!$this->verifierSecondFacteur($user, $challenge['type'], $request->code)) {
            Log::warning('Code 2FA invalide', ['user_id' => $user->id, 'ip' => $request->ip()]);

            return $this->reponseErreur('Code invalide ou expiré', 401);
        }

        // Usage unique, même en cas de requêtes simultanées.
        if (!Cache::pull($this->cleChallenge($request->challenge_token))) {
            return $this->reponseErreur('Session de vérification expirée', 401);
        }

        return $canal === 'web'
            ? $this->completeWebLogin($user, $request, $challenge['remember'])
            : $this->completeMobileLogin($user, $request);
    }

    public function requestEmail2faCode(Request $request)
    {
        $request->validate(['challenge_token' => 'required|string|size:64']);

        [$user, $challenge] = $this->lireChallenge($request->challenge_token);

        if (!$user || $challenge['type'] !== 'email') {
            return $this->reponseErreur('Session de vérification expirée', 401);
        }

        if (!$this->envoyerCode($user)) {
            return $this->reponseErreur('Trop de codes demandés, patientez', 429);
        }

        return response()->json([
            'success' => true,
            'message' => 'Code de vérification envoyé',
            'email_masque' => $this->masquerEmail($user->email),
        ]);
    }

    private function completeWebLogin(Utilisateur $user, Request $request, bool $remember)
    {
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();
        $this->recordSuccessfulLogin($user, $request);
        $user->load(['succursale', 'role.permissions', 'agentDsa']);

        return response()->json([
            'success' => true,
            'message' => 'Connexion réussie',
            'user' => $this->formatUserResponse($user),
            'permissions' => $this->getUserPermissions($user),
        ]);
    }

    private function completeMobileLogin(Utilisateur $user, Request $request)
    {
        $this->recordSuccessfulLogin($user, $request);
        $user->load(['succursale', 'role.permissions', 'agentDsa']);

        return response()->json([
            'success' => true,
            'message' => 'Connexion mobile réussie',
        ] + $this->emettreTokens($user, (string) Str::uuid()) + [
            'user' => $this->formatUserResponse($user),
            'permissions' => $this->getUserPermissions($user),
        ]);
    }

    private function emettreTokens(Utilisateur $user, string $famille): array
    {
        $token = $user->createToken(
            'mobile_auth:' . $famille,
            $this->getUserPermissions($user),
            now()->addHours(8)
        );

        $refresh = Str::random(80);

        RefreshToken::create([
            'utilisateur_id' => $user->id,
            'famille' => $famille,
            'token_hash' => hash('sha256', $refresh),
            'expires_at' => now()->addDays(30),
        ]);

        return [
            'access_token' => $token->plainTextToken,
            'refresh_token' => $refresh,
            'token_type' => 'Bearer',
            'expires_in' => 28800,
        ];
    }

    public function refreshToken(Request $request)
    {
        $request->validate(['refresh_token' => 'required|string|max:255']);

        // La transaction renvoie null au lieu de lever une exception,
        // pour que les révocations soient bien enregistrées.
        $tokens = DB::transaction(function () use ($request) {
            $ancien = RefreshToken::where('token_hash', hash('sha256', $request->refresh_token))
                ->lockForUpdate()
                ->first();

            if (!$ancien || $ancien->revoked_at || $ancien->expires_at->isPast()) {
                return null;
            }

            $user = Utilisateur::find($ancien->utilisateur_id);

            // Réutilisation ou compte bloqué : toute la famille est révoquée.
            if ($ancien->used_at || !$user || $this->checkAccountStatus($user)) {
                RefreshToken::where('famille', $ancien->famille)->update(['revoked_at' => now()]);
                $user?->tokens()->where('name', 'mobile_auth:' . $ancien->famille)->delete();

                return null;
            }

            $ancien->update(['used_at' => now()]);
            $user->tokens()->where('name', 'mobile_auth:' . $ancien->famille)->delete();
            $user->load(['role.permissions']);

            return $this->emettreTokens($user, $ancien->famille);
        });

        if (!$tokens) {
            return $this->reponseErreur('Refresh token invalide ou expiré', 401);
        }

        return response()->json(['success' => true] + $tokens);
    }

    public function logout(Request $request)
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            if (str_starts_with($token->name, 'mobile_auth:')) {
                RefreshToken::where('famille', Str::after($token->name, ':'))
                    ->update(['revoked_at' => now()]);
            }
            $user->deconnecter($request);
            $token->delete();

            return response()->json(['success' => true, 'message' => 'Déconnexion mobile réussie']);
        }

        $user?->deconnecter($request);
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['success' => true, 'message' => 'Déconnexion Web réussie']);
    }

    public function logoutAll(Request $request)
    {
        $user = $request->user();
        $user->revokeAllTokens();
        $user->deconnecterToutesSessions(false);

        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['success' => true, 'message' => 'Déconnexion globale réussie']);
    }

    public function user(Request $request)
    {
        return $this->me($request);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        $user->load(['role.permissions', 'succursale', 'agentDsa']);

        return response()->json([
            'success' => true,
            'user' => $this->formatUserResponse($user),
            'permissions' => $this->getUserPermissions($user),
            'roles' => [$user->role?->code],
        ]);
    }

    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required|string',
            'new_password' => ['required', 'confirmed', 'different:current_password', $this->regleMotDePasse()],
        ]);

        $user = $request->user();

        if (!Hash::check($request->current_password, $user->password_hash)) {
            return $this->reponseErreur('Mot de passe actuel incorrect', 400);
        }

        $user->setMotDePasse($request->new_password);

        $token = $user->currentAccessToken();
        $courant = $token instanceof PersonalAccessToken ? $token : null;

        $user->tokens()->when($courant, fn ($q) => $q->where('id', '!=', $courant->id))->delete();
        RefreshToken::where('utilisateur_id', $user->id)
            ->when($courant, fn ($q) => $q->where('famille', '!=', Str::after($courant->name, ':')))
            ->update(['revoked_at' => now()]);
        $user->deconnecterToutesSessions(true);

        return response()->json(['success' => true, 'message' => 'Mot de passe modifié avec succès']);
    }

    public function forgotPassword(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        $user = Utilisateur::where('email', $request->email)->first();

        if ($user && $user->statut === 'ACTIF') {
            $token = Str::random(64);
            Cache::put('password_reset_' . $user->id, hash('sha256', $token), now()->addMinutes(30));
            $lien = config('security.reset_url') . '?' . http_build_query([
                'token' => $token,
                'email' => $user->email,
            ]);

            dispatch(function () use ($user, $lien) {
                Mail::raw(
                    "Réinitialisez votre mot de passe (valable 30 minutes) : {$lien}",
                    fn ($m) => $m->to($user->email)->subject('Réinitialisation du mot de passe')
                );
            })->afterResponse();
        }

        return response()->json([
            'success' => true,
            'message' => 'Si ce compte existe, un email a été envoyé',
        ]);
    }

    public function verifyResetToken(Request $request)
    {
        $request->validate(['email' => 'required|email', 'token' => 'required|string']);

        $valide = $this->utilisateurDuReset($request->email, $request->token) !== null;

        return response()->json(['valid' => $valide], $valide ? 200 : 400);
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'token' => 'required|string',
            'password' => ['required', 'confirmed', $this->regleMotDePasse()],
        ]);

        $user = $this->utilisateurDuReset($request->email, $request->token);

        if (!$user || !Cache::pull('password_reset_' . $user->id)) {
            return $this->reponseErreur('Lien invalide ou expiré', 400);
        }

        $user->setMotDePasse($request->password);
        $user->revokeAllTokens();
        $user->deconnecterToutesSessions(false);

        return response()->json(['success' => true, 'message' => 'Mot de passe réinitialisé']);
    }

    public function enableEmail2fa(Request $request)
    {
        $user = $request->user();

        if ($user->two_factor_email_enabled) {
            return $this->reponseErreur('2FA par email déjà activé', 400);
        }

        $user->activer2FAEmail();

        return response()->json(['success' => true, 'message' => '2FA par email activé avec succès']);
    }

    public function disableEmail2fa(Request $request)
    {
        $request->validate(['mot_de_passe' => 'required|string']);

        $user = $request->user();

        if (!Hash::check($request->mot_de_passe, $user->password_hash)) {
            return $this->reponseErreur('Mot de passe incorrect', 400);
        }

        $user->desactiver2FAEmail();

        return response()->json(['success' => true, 'message' => '2FA par email désactivé avec succès']);
    }

    public function getEmail2faStatus(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'enabled' => (bool) $user->two_factor_email_enabled,
            'email' => $this->masquerEmail($user->email),
            'email_verifie' => $user->email_verified_at !== null,
            'two_factor_email' => $user->two_factor_email_enabled,
        ]);
    }

    private function findUser(string $identifiant): ?Utilisateur
    {
        return Utilisateur::where('nom_utilisateur', $identifiant)
            ->orWhere('email', $identifiant)
            ->first();
    }

    private function utilisateurDuReset(string $email, string $token): ?Utilisateur
    {
        $user = Utilisateur::where('email', $email)->first();
        $hash = $user ? Cache::get('password_reset_' . $user->id) : null;

        return $hash && hash_equals($hash, hash('sha256', $token)) ? $user : null;
    }

    private function regleMotDePasse(): Password
    {
        return Password::min(12)->mixedCase()->numbers()->symbols();
    }

    private function checkAccountStatus(Utilisateur $user)
    {
        if ($user->compte_verrouille) {
            return $this->reponseErreur('Compte verrouillé', 403);
        }

        if ($user->statut !== 'ACTIF') {
            return $this->reponseErreur('Compte désactivé', 403);
        }

        if (config('security.enforce_password_expiry') && $user->date_expiration_mdp?->isPast()) {
            return $this->reponseErreur('Mot de passe expiré, veuillez le réinitialiser', 403);
        }

        return null;
    }

    private function typeDeuxFacteurs(Utilisateur $user): ?string
    {
        if ($user->two_factor_authentification) {
            return 'totp';
        }

        return $user->two_factor_email_enabled ? 'email' : null;
    }

    private function verifierSecondFacteur(Utilisateur $user, string $type, string $code): bool
    {
        $cle = '2fa_echecs:' . $user->id;

        if (RateLimiter::tooManyAttempts($cle, 5)) {
            return false;
        }

        $valide = $type === 'totp'
            ? (strlen($code) === 6 ? $user->verifier2FA($code) : $user->verifierCodeRecuperation($code))
            : $user->verifierCode2FAEmail($code);

        if ($valide) {
            RateLimiter::clear($cle);

            return true;
        }

        RateLimiter::hit($cle, 900);

        if (RateLimiter::tooManyAttempts($cle, 5)) {
            Cache::forget('2fa_email_' . $user->id);
        }

        return false;
    }

    private function envoyerCode(Utilisateur $user): bool
    {
        return (bool) RateLimiter::attempt(
            '2fa_envoi:' . $user->id,
            3,
            fn () => $user->genererEtEnvoyerCode2FAEmail(),
            600
        );
    }

    private function cleChallenge(string $token): string
    {
        return 'auth_challenge_' . hash('sha256', $token);
    }

    private function lireChallenge(string $token): array
    {
        $challenge = Cache::get($this->cleChallenge($token));
        $user = $challenge ? Utilisateur::find($challenge['user_id']) : null;

        // Invalide si le mot de passe a changé depuis l'émission.
        if (!$user || !hash_equals($challenge['empreinte'], hash('sha256', $user->password_hash))) {
            return [null, null];
        }

        return [$user, $challenge];
    }

    private function twoFactorRequired(Utilisateur $user, string $type, string $canal, Request $request)
    {
        $token = Str::random(64);

        Cache::put($this->cleChallenge($token), [
            'user_id' => $user->id,
            'canal' => $canal,
            'type' => $type,
            'remember' => $request->boolean('remember'),
            'empreinte' => hash('sha256', $user->password_hash),
        ], now()->addMinutes(10));

        return response()->json([
            'success' => false,
            'requires_2fa' => true,
            'type' => $type,
            'challenge_token' => $token,
            'message' => 'Un code de vérification est requis',
            'email_masque' => $this->masquerEmail($user->email),
        ]);
    }

    private function recordSuccessfulLogin(Utilisateur $user, Request $request): void
    {
        $user->resetTentatives();
        $user->enregistrerConnexion($request);
    }

    private function getUserPermissions(Utilisateur $user): array
    {
        return $user->role?->permissions->pluck('permission_code')->toArray() ?? [];
    }

    private function formatUserResponse(Utilisateur $user): array
    {
        return [
            'id' => $user->id,
            'agent_dsa_id' => $user->agentDsa?->id,
            'matricule' => $user->matricule,
            'nom_complet' => $user->nom_complet,
            'email' => $user->email,
            'telephone' => $user->telephone,
            'nom_utilisateur' => $user->nom_utilisateur,
            'statut' => $user->statut,
            'compte_verrouille' => $user->compte_verrouille,
            'tentatives_echec' => $user->tentatives_echec,
            'date_derniere_connexion' => $user->date_derniere_connexion?->toISOString(),
            'created_at' => $user->created_at?->toISOString(),
            'updated_at' => $user->updated_at?->toISOString(),
            'two_factor_authentification' => $user->two_factor_authentification,
            'two_factor_email_enabled' => $user->two_factor_email_enabled,
            'two_factor_confirmed_at' => $user->two_factor_confirmed_at?->toISOString(),
            'role' => $user->role ? [
                'id' => $user->role->id,
                'code' => $user->role->code,
                'nom_role' => $user->role->nom_role,
                'niveau_acces' => $user->role->niveau_acces ?? 0,
            ] : null,
            'succursale' => $user->succursale?->only([
                'id', 'code', 'nom', 'type', 'ville', 'province', 'telephone', 'email', 'adresse',
            ]),
            'initiales' => $user->initiales,
            'est_actif' => $user->est_actif,
            'est_en_ligne' => $user->est_en_ligne,
            'derniere_activite' => $user->derniere_activite?->toISOString(),
            'photo_profil' => $user->photo_profil ? asset('storage/' . $user->photo_profil) : null,
            'preferences' => $user->preferences,
            'permissions' => $this->getUserPermissions($user),
        ];
    }

    private function masquerEmail(string $email): string
    {
        [$nom, $domaine] = array_pad(explode('@', $email, 2), 2, '');

        return substr($nom, 0, 2) . str_repeat('*', max(0, strlen($nom) - 2)) . '@' . $domaine;
    }

    private function reponseErreur(string $message, int $code = 400)
    {
        return response()->json(['success' => false, 'error' => $message], $code);
    }
}
