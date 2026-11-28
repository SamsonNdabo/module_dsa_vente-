<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Utilisateur;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | AUTHENTIFICATION WEB
    |--------------------------------------------------------------------------
    | React Web : Session Laravel + Cookies
    | Aucun Bearer Token n'est généré.
    */

    public function login(Request $request)
    {
        $request->validate([
            'nom_utilisateur' => 'required|string',
            'mot_de_passe' => 'required|string',
            'two_factor_code' => 'nullable|string|size:6',
            'request_email_code' => 'nullable|boolean',
            'remember' => 'nullable|boolean',
        ]);

        $user = $this->findUser($request->nom_utilisateur);

        if (!$user || !Hash::check(
            $request->mot_de_passe,
            $user->password_hash
        )) {
            $this->incrementFailedAttempts($user);

            return $this->reponseErreur(
                'Identifiants incorrects',
                401
            );
        }

        $accountError = $this->checkAccountStatus($user);

        if ($accountError) {
            return $accountError;
        }

        // Vérification 2FA AVANT toute authentification.
        if ($user->two_factor_email_enabled) {

            if ($request->boolean('request_email_code')) {

                $sent = $user->genererEtEnvoyerCode2FAEmail();

                if (!$sent) {
                    return $this->reponseErreur(
                        'Erreur lors de l\'envoi du code',
                        500
                    );
                }

                return $this->twoFactorRequired($user);
            }

            if (!$request->filled('two_factor_code')) {
                return $this->twoFactorRequired($user);
            }

            if (!$user->verifierCode2FAEmail(
                $request->two_factor_code
            )) {
                return $this->reponseErreur(
                    'Code de vérification invalide ou expiré',
                    401
                );
            }
        }

        return $this->completeWebLogin($user, $request);
    }


    /*
    |--------------------------------------------------------------------------
    | AUTHENTIFICATION MOBILE
    |--------------------------------------------------------------------------
    | Application mobile : Sanctum Bearer Token
    | Aucune session Laravel n'est nécessaire.
    */

    public function loginMobile(Request $request)
    {
        $request->validate([
            'nom_utilisateur' => 'required|string',
            'mot_de_passe' => 'required|string',
            'two_factor_code' => 'nullable|string|size:6',
            'request_email_code' => 'nullable|boolean',
        ]);

        $user = $this->findUser($request->nom_utilisateur);

        if (!$user || !Hash::check(
            $request->mot_de_passe,
            $user->password_hash
        )) {
            $this->incrementFailedAttempts($user);

            return $this->reponseErreur(
                'Identifiants incorrects',
                401
            );
        }

        $accountError = $this->checkAccountStatus($user);

        if ($accountError) {
            return $accountError;
        }

        // Le mobile doit également valider la 2FA.
        if ($user->two_factor_email_enabled) {

            if ($request->boolean('request_email_code')) {

                $sent = $user->genererEtEnvoyerCode2FAEmail();

                if (!$sent) {
                    return $this->reponseErreur(
                        'Erreur lors de l\'envoi du code',
                        500
                    );
                }

                return $this->twoFactorRequired($user);
            }

            if (!$request->filled('two_factor_code')) {
                return $this->twoFactorRequired($user);
            }

            if (!$user->verifierCode2FAEmail(
                $request->two_factor_code
            )) {
                return $this->reponseErreur(
                    'Code de vérification invalide ou expiré',
                    401
                );
            }
        }

        return $this->completeMobileLogin($user, $request);
    }


    /*
    |--------------------------------------------------------------------------
    | FINALISATION AUTHENTIFICATION WEB
    |--------------------------------------------------------------------------
    */

    private function completeWebLogin(
        Utilisateur $user,
        Request $request
    ) {
        Auth::guard('web')->login(
            $user,
            $request->boolean('remember')
        );

        // Protection contre la fixation de session.
        $request->session()->regenerate();

        $this->recordSuccessfulLogin($user, $request);

        $user->load(['succursale', 'role']);

        return response()->json([
            'success' => true,
            'message' => 'Connexion réussie',
            'user' => $this->formatUserResponse($user),
            'permissions' => $this->getUserPermissions($user),
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | FINALISATION AUTHENTIFICATION MOBILE
    |--------------------------------------------------------------------------
    */

    private function completeMobileLogin(
        Utilisateur $user,
        Request $request
    ) {
        $this->recordSuccessfulLogin($user, $request);

        $user->load(['succursale', 'role']);

        $permissions = $this->getUserPermissions($user);

        // Génération du Bearer Token mobile.
        $token = $user->createToken(
            'mobile_auth',
            $permissions,
            now()->addHours(8)
        );

        // Génération d'un refresh token indépendant.
        $refreshToken = Str::random(80);

        Cache::put(
            'mobile_refresh_' . hash('sha256', $refreshToken),
            $user->id,
            now()->addDays(30)
        );

        return response()->json([
            'success' => true,
            'message' => 'Connexion mobile réussie',

            'access_token' => $token->plainTextToken,
            'refresh_token' => $refreshToken,
            'token_type' => 'Bearer',
            'expires_in' => 28800,

            'user' => $this->formatUserResponse($user),
            'permissions' => $permissions,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | VÉRIFICATION 2FA WEB
    |--------------------------------------------------------------------------
    */

    public function verifyEmail2faCode(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'code' => 'required|string|size:6',
            'remember' => 'nullable|boolean',
        ]);

        $user = Utilisateur::where(
            'email',
            $request->email
        )->first();

        if (!$user) {
            return $this->reponseErreur(
                'Utilisateur non trouvé',
                404
            );
        }

        $accountError = $this->checkAccountStatus($user);

        if ($accountError) {
            return $accountError;
        }

        if (!$user->two_factor_email_enabled) {
            return $this->reponseErreur(
                'La vérification par email n\'est pas activée',
                400
            );
        }

        if (!$user->verifierCode2FAEmail($request->code)) {

            Log::warning('Code 2FA Web invalide', [
                'user_id' => $user->id,
                'ip' => $request->ip(),
            ]);

            return $this->reponseErreur(
                'Code invalide ou expiré',
                401
            );
        }

        return $this->completeWebLogin($user, $request);
    }


    /*
    |--------------------------------------------------------------------------
    | VÉRIFICATION 2FA MOBILE
    |--------------------------------------------------------------------------
    */

    public function verifyMobileEmail2faCode(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'code' => 'required|string|size:6',
        ]);

        $user = Utilisateur::where(
            'email',
            $request->email
        )->first();

        if (!$user) {
            return $this->reponseErreur(
                'Utilisateur non trouvé',
                404
            );
        }

        $accountError = $this->checkAccountStatus($user);

        if ($accountError) {
            return $accountError;
        }

        if (!$user->two_factor_email_enabled) {
            return $this->reponseErreur(
                'La vérification par email n\'est pas activée',
                400
            );
        }

        if (!$user->verifierCode2FAEmail($request->code)) {

            Log::warning('Code 2FA Mobile invalide', [
                'user_id' => $user->id,
                'ip' => $request->ip(),
            ]);

            return $this->reponseErreur(
                'Code invalide ou expiré',
                401
            );
        }

        // Le token est délivré uniquement après validation 2FA.
        return $this->completeMobileLogin($user, $request);
    }


    /*
    |--------------------------------------------------------------------------
    | DÉCONNEXION
    |--------------------------------------------------------------------------
    */

    public function logout(Request $request)
    {
        $user = $request->user();

        if ($user) {

            Log::info('Déconnexion', [
                'user_id' => $user->id,
                'ip' => $request->ip(),
            ]);

            $token = $user->currentAccessToken();

            // Suppression uniquement du véritable token Sanctum.
            if ($token instanceof PersonalAccessToken) {

                $token->delete();

                return response()->json([
                    'success' => true,
                    'message' => 'Déconnexion mobile réussie',
                ]);
            }
        }

        // Déconnexion de la session Web.
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json([
            'success' => true,
            'message' => 'Déconnexion Web réussie',
        ])->withCookie(cookie()->forget('session_token'))
          ->withCookie(cookie()->forget('starehe_session'))
          ->withCookie(cookie()->forget('pos_session'))
          ->withCookie(cookie()->forget('laravel_session'));
    }


    /*
    |--------------------------------------------------------------------------
    | UTILISATEUR CONNECTÉ
    |--------------------------------------------------------------------------
    */

    public function user(Request $request)
    {
        return $this->me($request);
    }

    public function me(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return $this->reponseErreur(
                'Non authentifié',
                401
            );
        }

        $user->load(['role', 'succursale']);

        return response()->json([
            'success' => true,
            'user' => $this->formatUserResponse($user),
            'permissions' => $this->getUserPermissions($user),
            'roles' => [$user->role?->code],
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | RENOUVELLEMENT TOKEN MOBILE
    |--------------------------------------------------------------------------
    | Cette route doit être publique.
    | Le refresh token est rotatif et utilisable une seule fois.
    */

    public function refreshToken(Request $request)
    {
        $request->validate([
            'refresh_token' => 'required|string',
        ]);

        $refreshToken = $request->refresh_token;

        $cacheKey = 'mobile_refresh_' .
            hash('sha256', $refreshToken);

        $userId = Cache::get($cacheKey);

        if (!$userId) {
            return $this->reponseErreur(
                'Refresh token invalide ou expiré',
                401
            );
        }

        $user = Utilisateur::find($userId);

        if (!$user) {
            Cache::forget($cacheKey);

            return $this->reponseErreur(
                'Utilisateur non trouvé',
                401
            );
        }

        $accountError = $this->checkAccountStatus($user);

        if ($accountError) {
            Cache::forget($cacheKey);

            return $accountError;
        }

        // Consommation du refresh token précédent.
        Cache::forget($cacheKey);

        $permissions = $this->getUserPermissions($user);

        // Nouveau token d'accès.
        $token = $user->createToken(
            'mobile_auth',
            $permissions,
            now()->addHours(8)
        );

        // Nouveau refresh token.
        $newRefreshToken = Str::random(80);

        Cache::put(
            'mobile_refresh_' . hash(
                'sha256',
                $newRefreshToken
            ),
            $user->id,
            now()->addDays(30)
        );

        return response()->json([
            'success' => true,
            'access_token' => $token->plainTextToken,
            'refresh_token' => $newRefreshToken,
            'token_type' => 'Bearer',
            'expires_in' => 28800,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | DÉCONNEXION DE TOUS LES APPAREILS
    |--------------------------------------------------------------------------
    */

    public function logoutAll(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return $this->reponseErreur(
                'Non authentifié',
                401
            );
        }

        // Révocation de toutes les sessions personnalisées.
        $user->deconnecterToutesSessions(false);

        // Révocation de tous les tokens Sanctum.
        $user->revokeAllTokens();

        // Invalidation du refresh token mobile.
        Cache::forget(
            'mobile_refresh_' . hash(
                'sha256',
                Cache::get('mobile_refresh_' . $user->id, '')
            )
        );

        Cache::forget('mobile_refresh_' . $user->id);

        Log::info('Déconnexion globale', [
            'user_id' => $user->id,
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Déconnexion globale réussie',
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | CHANGEMENT MOT DE PASSE
    |--------------------------------------------------------------------------
    */

    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:8|confirmed',
        ]);

        $user = $request->user();

        if (!$user) {
            return $this->reponseErreur(
                'Non authentifié',
                401
            );
        }

        if (!Hash::check(
            $request->current_password,
            $user->password_hash
        )) {
            return $this->reponseErreur(
                'Mot de passe actuel incorrect',
                400
            );
        }

        if (Hash::check(
            $request->new_password,
            $user->password_hash
        )) {
            return $this->reponseErreur(
                'Le nouveau mot de passe doit être différent',
                400
            );
        }

        $user->setMotDePasse($request->new_password);

        Log::info('Mot de passe modifié', [
            'user_id' => $user->id,
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Mot de passe modifié avec succès',
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | ACTIVATION 2FA EMAIL
    |--------------------------------------------------------------------------
    */

    public function enableEmail2fa(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return $this->reponseErreur(
                'Non authentifié',
                401
            );
        }

        if ($user->two_factor_email_enabled) {
            return $this->reponseErreur(
                '2FA par email déjà activé',
                400
            );
        }

        $user->activer2FAEmail();

        Log::info('2FA email activé', [
            'user_id' => $user->id,
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'message' => '2FA par email activé avec succès',
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | DÉSACTIVATION 2FA EMAIL
    |--------------------------------------------------------------------------
    */

    public function disableEmail2fa(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $user = $request->user();

        if (!$user) {
            return $this->reponseErreur(
                'Non authentifié',
                401
            );
        }

        if (
            strtolower(trim($user->email)) !==
            strtolower(trim($request->email))
        ) {
            Log::warning(
                'Tentative de désactivation 2FA avec email incorrect',
                [
                    'user_id' => $user->id,
                    'ip' => $request->ip(),
                ]
            );

            return $this->reponseErreur(
                'L\'adresse email ne correspond pas à votre compte',
                400
            );
        }

        $user->desactiver2FAEmail();

        Log::info('2FA email désactivé', [
            'user_id' => $user->id,
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'message' => '2FA par email désactivé avec succès',
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | DEMANDE CODE 2FA
    |--------------------------------------------------------------------------
    */

    public function requestEmail2faCode(Request $request)
    {
        $request->validate([
            'email' => 'required|email|exists:utilisateurs,email',
        ]);

        $user = Utilisateur::where(
            'email',
            $request->email
        )->first();

        if (!$user->two_factor_email_enabled) {
            return $this->reponseErreur(
                '2FA par email non activé pour ce compte',
                400
            );
        }

        $sent = $user->genererEtEnvoyerCode2FAEmail();

        if (!$sent) {
            return $this->reponseErreur(
                'Erreur lors de l\'envoi du code',
                500
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Code de vérification envoyé',
            'email_masque' => $this->masquerEmail($user->email),
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | STATUT 2FA
    |--------------------------------------------------------------------------
    */

    public function getEmail2faStatus(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return $this->reponseErreur(
                'Non authentifié',
                401
            );
        }

        return response()->json([
            'success' => true,
            'enabled' => (bool) $user->two_factor_email_enabled,
            'email' => $this->masquerEmail($user->email),
            'email_verifie' => $user->email_verified_at !== null,
            'two_factor_email' => $user->two_factor_email_enabled,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | VÉRIFICATION TOKEN RÉINITIALISATION MOT DE PASSE
    |--------------------------------------------------------------------------
    */

    public function verifyResetToken(Request $request)
    {
        $request->validate([
            'email' => 'required|email|exists:utilisateurs,email',
            'token' => 'required|string',
        ]);

        $user = Utilisateur::where(
            'email',
            $request->email
        )->first();

        $cachedToken = Cache::get(
            'password_reset_' . $user->id
        );

        if (
            !$cachedToken ||
            !hash_equals($cachedToken, $request->token)
        ) {
            return response()->json([
                'valid' => false,
            ], 400);
        }

        return response()->json([
            'valid' => true,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | MÉTHODES PRIVÉES : AUTHENTIFICATION
    |--------------------------------------------------------------------------
    */

    private function findUser(string $identifier): ?Utilisateur
    {
        return Utilisateur::where(
            'nom_utilisateur',
            $identifier
        )->orWhere(
            'email',
            $identifier
        )->first();
    }


    private function incrementFailedAttempts(?Utilisateur $user): void
    {
        if ($user) {
            $user->incrementerTentatives();
        }
    }


    private function checkAccountStatus(Utilisateur $user)
    {
        if ($user->compte_verrouille) {
            return $this->reponseErreur(
                'Compte verrouillé',
                403
            );
        }

        if ($user->statut !== 'ACTIF') {
            return $this->reponseErreur(
                'Compte désactivé',
                403
            );
        }

        return null;
    }


    private function twoFactorRequired(Utilisateur $user)
    {
        return response()->json([
            'success' => false,
            'requires_2fa' => true,
            'type' => 'email',
            'message' => 'Un code de vérification est requis',
            'user_id' => $user->id,
            'email_masque' => $this->masquerEmail($user->email),
        ]);
    }


    private function recordSuccessfulLogin(
        Utilisateur $user,
        Request $request
    ): void {
        $user->resetTentatives();
        $user->enregistrerConnexion($request);
    }


    /*
    |--------------------------------------------------------------------------
    | PERMISSIONS
    |--------------------------------------------------------------------------
    */

    private function getUserPermissions(Utilisateur $user): array
    {
        if (method_exists($user, 'getAllPermissions')) {
            return $user->getAllPermissions()
                ->pluck('name')
                ->toArray();
        }

        if (method_exists(
            $user,
            'getPermissionsListeAttribute'
        )) {
            return $user->permissions_liste->toArray();
        }

        if (
            $user->role &&
            method_exists($user->role, 'permissions')
        ) {
            return $user->role->permissions
                ->pluck('permission_code')
                ->toArray();
        }

        return [];
    }


    /*
    |--------------------------------------------------------------------------
    | FORMATAGE UTILISATEUR
    |--------------------------------------------------------------------------
    */

    private function formatUserResponse(Utilisateur $user): array
    {
        return [
            'id' => $user->id,
            'matricule' => $user->matricule,
            'nom_complet' => $user->nom_complet,
            'email' => $user->email,
            'telephone' => $user->telephone,
            'nom_utilisateur' => $user->nom_utilisateur,
            'statut' => $user->statut,
            'compte_verrouille' => $user->compte_verrouille,
            'tentatives_echec' => $user->tentatives_echec,

            'date_derniere_connexion' =>
                $user->date_derniere_connexion?->toISOString(),

            'created_at' => $user->created_at?->toISOString(),
            'updated_at' => $user->updated_at?->toISOString(),

            'two_factor_authentification' =>
                $user->two_factor_authentification,

            'two_factor_email_enabled' =>
                $user->two_factor_email_enabled,

            'two_factor_confirmed_at' =>
                $user->two_factor_confirmed_at?->toISOString(),

            'role' => $user->role ? [
                'id' => $user->role->id,
                'code' => $user->role->code,
                'nom_role' => $user->role->nom_role,
                'niveau_acces' =>
                    $user->role->niveau_acces ?? 0,
            ] : null,

            'succursale' => $user->succursale ? [
                'id' => $user->succursale->id,
                'code' => $user->succursale->code,
                'nom' => $user->succursale->nom,
                'type' => $user->succursale->type,
                'ville' => $user->succursale->ville,
                'province' => $user->succursale->province,
                'telephone' => $user->succursale->telephone,
                'email' => $user->succursale->email,
                'adresse' => $user->succursale->adresse,
            ] : null,

            'initiales' => $user->initiales,
            'est_actif' => $user->est_actif,
            'est_en_ligne' => $user->est_en_ligne,

            'derniere_activite' =>
                $user->derniere_activite?->toISOString(),

            'photo_profil' => $user->photo_profil
                ? asset('storage/' . $user->photo_profil)
                : null,

            'preferences' => $user->preferences,

            'permissions' =>
                $user->permissions_liste->toArray(),
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | MASQUAGE EMAIL
    |--------------------------------------------------------------------------
    */

    private function masquerEmail(string $email): string
    {
        $parts = explode('@', $email);

        $name = $parts[0];
        $domain = $parts[1] ?? '';

        $maskedName = substr($name, 0, 2) .
            str_repeat('*', max(0, strlen($name) - 2));

        return $maskedName . '@' . $domain;
    }


    /*
    |--------------------------------------------------------------------------
    | RÉPONSE ERREUR
    |--------------------------------------------------------------------------
    */

    private function reponseErreur(
        string $message,
        int $code = 400
    ) {
        return response()->json([
            'success' => false,
            'error' => $message,
        ], $code);
    }
}
