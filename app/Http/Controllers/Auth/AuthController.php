<?php
// app/Http/Controllers/Auth/AuthController.php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Utilisateur;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Mail;
use App\Mail\PasswordResetMail;
use App\Mail\TwoFactorCodeMail;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;

class AuthController extends Controller
{
    /**
     * POST /api/auth/login
     * Connexion API → émet un token Sanctum (Bearer).
     */
    public function login(Request $request)
    {
        $request->validate([
            'nom_utilisateur'    => 'required|string',
            'mot_de_passe'       => 'required|string',
            'two_factor_code'    => 'nullable|string|size:6',
            'request_email_code' => 'nullable|boolean',
            'remember'           => 'nullable|boolean',
            'device_name'        => 'nullable|string|max:100',
        ]);

        // ─── Recherche utilisateur (par nom_utilisateur OU email)
        $user = Utilisateur::where('nom_utilisateur', $request->nom_utilisateur)
            ->orWhere('email', $request->nom_utilisateur)
            ->first();

        if (! $user || ! Hash::check($request->mot_de_passe, $user->password_hash)) {
            if ($user) {
                $user->incrementerTentatives();
            }
            return $this->reponseErreur('Identifiants incorrects', 401);
        }

        // ─── Verrouillage
        if ($user->compte_verrouille) {
            return $this->reponseErreur('Compte verrouillé', 403);
        }

        // ─── Statut
        if ($user->statut !== 'ACTIF') {
            return $this->reponseErreur('Compte désactivé', 403);
        }

        // ─── 2FA Email
        if ($user->two_factor_email_enabled) {

            // Demande d'envoi du code
            if ($request->boolean('request_email_code')) {
                $user->genererEtEnvoyerCode2FAEmail();

                return response()->json([
                    'success'      => false,
                    'requires_2fa' => true,
                    'type'         => 'email',
                    'message'      => 'Code envoyé par email',
                    'user_id'      => $user->id,
                ], 200);
            }

            // Code non fourni
            if (! $request->filled('two_factor_code')) {
                // Envoie automatiquement le code la première fois
                $user->genererEtEnvoyerCode2FAEmail();

                return response()->json([
                    'success'      => false,
                    'requires_2fa' => true,
                    'type'         => 'email',
                    'message'      => 'Code requis',
                    'user_id'      => $user->id,
                ], 200);
            }

            // Vérification du code
            if (! $user->verifierCode2FAEmail($request->two_factor_code)) {
                return $this->reponseErreur('Code invalide', 401);
            }
        }

        // ─── Sécurité : reset tentatives + enregistrer connexion
        $user->resetTentatives();
        $user->enregistrerConnexion($request);

        // ─── Chargement des relations
        $user->load(['succursale', 'role']);

        // ─── Permissions
        $permissions = $this->getUserPermissions($user);

        // ═══════════════════════════════════════════════════════
        // ✅ ÉMISSION DU TOKEN SANCTUM (c'est la clé du fix)
        // ═══════════════════════════════════════════════════════
        $deviceName = $request->input('device_name', 'web');

        // Supprime les anciens tokens du même device (optionnel mais propre)
        $user->tokens()->where('name', $deviceName)->delete();

        $token = $user->createToken(
            $deviceName,
            ['*'],
            now()->addHours(12)
        )->plainTextToken;

        // ═══════════════════════════════════════════════════════
        // Réponse : on renvoie access_token ET les infos user
        // ═══════════════════════════════════════════════════════
        return response()->json([
            'success'       => true,
            'message'       => 'Connexion réussie',
            'access_token'  => $token,                 // ⬅️ clé attendue par auth.js
            'token'         => $token,                 // ⬅️ alias pour compatibilité
            'token_type'    => 'Bearer',
            'expires_in'    => 12 * 3600,
            'user'          => $this->formatUserResponse($user),
            'permissions'   => $permissions,
        ]);
    }

    /**
     * POST /api/auth/logout
     * Supprime le token Sanctum courant.
     */
    public function logout(Request $request)
    {
        $user = $request->user();

        if ($user) {
            Log::info('Déconnexion', [
                'user_id' => $user->id,
                'ip'      => $request->ip(),
            ]);

            // Supprime UNIQUEMENT le token courant (pas tous)
            $token = $user->currentAccessToken();

            if ($token instanceof \Laravel\Sanctum\PersonalAccessToken) {
                $token->delete();
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Déconnexion réussie',
        ]);
    }

    /**
     * GET /api/auth/me — utilisateur connecté
     */
    public function me(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Non authentifié',
            ], 401);
        }

        $user->load(['role', 'succursale']);
        $permissions = $this->getUserPermissions($user);

        return response()->json([
            'success'     => true,
            'user'        => $user,
            'permissions' => $permissions,
            'roles'       => [$user->role?->code],
        ]);
    }

    /**
     * Alias GET /api/auth/user
     */
    public function user(Request $request)
    {
        return $this->me($request);
    }

    /**
     * POST /api/auth/change-password
     */
    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required|string',
            'new_password'     => 'required|string|min:8|confirmed',
        ]);

        $user = $request->user();

        if (! Hash::check($request->current_password, $user->password_hash)) {
            return $this->reponseErreur('Mot de passe actuel incorrect', 400);
        }

        if (Hash::check($request->new_password, $user->password_hash)) {
            return $this->reponseErreur('Le nouveau mot de passe doit être différent', 400);
        }

        $user->setMotDePasse($request->new_password);

        Log::info('Mot de passe modifié', [
            'user_id' => $user->id,
            'ip'      => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Mot de passe modifié avec succès',
        ]);
    }

    // ============================================================
    // 2FA EMAIL
    // ============================================================

    public function enableEmail2fa(Request $request)
    {
        $user = $request->user();

        if ($user->two_factor_email_enabled) {
            return $this->reponseErreur('2FA par email déjà activé', 400);
        }

        $user->activer2FAEmail();

        return response()->json([
            'success' => true,
            'message' => '2FA par email activé avec succès',
        ]);
    }

    public function disableEmail2fa(Request $request)
    {
        $request->validate(['email' => 'required|email']);
        $user = $request->user();

        if (strtolower(trim($user->email)) !== strtolower(trim($request->email))) {
            return $this->reponseErreur('L\'adresse email ne correspond pas à votre compte', 400);
        }

        $user->desactiver2FAEmail();

        return response()->json([
            'success' => true,
            'message' => '2FA par email désactivé avec succès',
        ]);
    }

    public function requestEmail2faCode(Request $request)
    {
        $request->validate(['email' => 'required|email|exists:utilisateurs,email']);

        $user = Utilisateur::where('email', $request->email)->first();

        if (! $user->two_factor_email_enabled) {
            return $this->reponseErreur('2FA par email non activé pour ce compte', 400);
        }

        $user->genererEtEnvoyerCode2FAEmail();

        return response()->json([
            'success'       => true,
            'message'       => 'Code de vérification envoyé à votre adresse email',
            'email_masque'  => $this->masquerEmail($user->email),
        ]);
    }

    /**
     * POST /api/auth/verify-email-code
     * Vérifie le code 2FA et émet le token Sanctum.
     */
    public function verifyEmail2faCode(Request $request)
    {
        try {
            $request->validate([
                'email'    => 'required|email',
                'code'     => 'required|string|size:6',
                'remember' => 'nullable|boolean',
            ]);

            $user = Utilisateur::where('email', $request->email)->first();

            if (! $user) {
                return response()->json(['success' => false, 'message' => 'Utilisateur non trouvé'], 404);
            }

            if (! $user->two_factor_email_enabled) {
                return response()->json([
                    'success' => false,
                    'message' => 'La vérification par email n\'est pas activée pour cet utilisateur',
                ], 400);
            }

            if (! $user->verifierCode2FAEmail($request->code)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Code de vérification invalide ou expiré',
                ], 401);
            }

            // ─── Succès : reset + connexion + TOKEN SANCTUM
            $user->resetTentatives();
            $user->enregistrerConnexion($request);
            $user->load('succursale', 'role');

            $permissions = $this->getUserPermissions($user);

            $deviceName = $request->input('device_name', 'web');
            $user->tokens()->where('name', $deviceName)->delete();
            $token = $user->createToken($deviceName, ['*'], now()->addHours(12))->plainTextToken;

            Log::info('Connexion réussie via 2FA email', [
                'user_id' => $user->id,
                'ip'      => $request->ip(),
            ]);

            return response()->json([
                'success'      => true,
                'message'      => 'Code vérifié avec succès',
                'access_token' => $token,
                'token'        => $token,
                'token_type'   => 'Bearer',
                'expires_in'   => 12 * 3600,
                'user'         => $this->formatUserResponse($user),
                'permissions'  => $permissions,
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur de validation',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            Log::error('Erreur vérification 2FA email', [
                'email' => $request->email,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Erreur : ' . $e->getMessage(),
            ], 500);
        }
    }

    public function getEmail2faStatus(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'success'            => true,
            'enabled'            => (bool) $user->two_factor_email_enabled,
            'email'              => $this->masquerEmail($user->email),
            'email_verifie'      => $user->email_verified_at !== null,
            'two_factor_email'   => $user->two_factor_email_enabled,
        ]);
    }

    // ============================================================
    // RESET PASSWORD
    // ============================================================

    public function forgotPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email|exists:utilisateurs,email',
        ]);

        $user = Utilisateur::where('email', $request->email)->first();
        $token = $this->genererResetToken($user);

        try {
            Mail::to($user->email)->send(new PasswordResetMail($token, $user));
        } catch (\Exception $e) {
            Log::error('Erreur envoi email reset: ' . $e->getMessage());
            return $this->reponseErreur('Erreur lors de l\'envoi de l\'email', 500);
        }

        return response()->json([
            'success'     => true,
            'message'     => 'Email de réinitialisation envoyé',
            'debug_token' => app()->environment('local') ? $token : null,
        ]);
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'email'    => 'required|email|exists:utilisateurs,email',
            'token'    => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $user = Utilisateur::where('email', $request->email)->first();
        $cachedToken = Cache::get('password_reset_' . $user->id);

        if (! $cachedToken || $cachedToken !== $request->token) {
            return $this->reponseErreur('Token invalide ou expiré', 400);
        }

        $user->setMotDePasse($request->password);
        $user->compte_verrouille = false;
        $user->tentatives_echec  = 0;
        $user->save();

        Cache::forget('password_reset_' . $user->id);

        return response()->json([
            'success' => true,
            'message' => 'Mot de passe réinitialisé avec succès',
        ]);
    }

    public function verifyResetToken(Request $request)
    {
        $request->validate([
            'email' => 'required|email|exists:utilisateurs,email',
            'token' => 'required|string',
        ]);

        $user = Utilisateur::where('email', $request->email)->first();
        $cachedToken = Cache::get('password_reset_' . $user->id);

        if (! $cachedToken || $cachedToken !== $request->token) {
            return response()->json(['valid' => false], 400);
        }

        return response()->json(['valid' => true]);
    }

    // ============================================================
    // REFRESH / LOGOUT ALL
    // ============================================================

    public function refreshToken(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return $this->reponseErreur('Non authentifié', 401);
        }

        // Supprime l'ancien token courant
        $currentToken = $user->currentAccessToken();
        if ($currentToken instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $currentToken->delete();
        }

        $abilities = $this->getUserPermissions($user);
        $token = $user->createToken('auth_token', $abilities, now()->addHours(12))->plainTextToken;

        return response()->json([
            'success'      => true,
            'access_token' => $token,
            'token'        => $token,
            'token_type'   => 'Bearer',
            'expires_in'   => 12 * 3600,
        ]);
    }

    public function logoutAll(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Non authentifié'], 401);
        }

        $user->deconnecterToutesSessions(false);
        $user->revokeAllTokens();
        Cache::forget('refresh_token_' . $user->id);

        return response()->json([
            'success' => true,
            'message' => 'Déconnexion de toutes les sessions réussie',
        ]);
    }

    // ============================================================
    // MÉTHODES PRIVÉES
    // ============================================================

    private function getUserPermissions(Utilisateur $user): array
    {
        if (method_exists($user, 'getAllPermissions')) {
            return $user->getAllPermissions()->pluck('name')->toArray();
        }
        if (method_exists($user, 'getPermissionsListeAttribute')) {
            return $user->permissions_liste->toArray();
        }
        if ($user->role && method_exists($user->role, 'permissions')) {
            return $user->role->permissions->pluck('permission_code')->toArray();
        }
        return [];
    }

    private function genererResetToken(Utilisateur $user): string
    {
        $token = Str::random(60) . bin2hex(random_bytes(32));
        Cache::put('password_reset_' . $user->id, $token, now()->addHours(24));
        return $token;
    }

    private function masquerEmail(string $email): string
    {
        $parts = explode('@', $email);
        $name = $parts[0];
        $domain = $parts[1] ?? '';
        $nameMasque = substr($name, 0, 2) . str_repeat('*', max(0, strlen($name) - 2));
        return $nameMasque . '@' . $domain;
    }

    private function formatUserResponse($user): array
    {
        return [
            'id'                          => $user->id,
            'matricule'                   => $user->matricule,
            'nom_complet'                 => $user->nom_complet,
            'email'                       => $user->email,
            'telephone'                   => $user->telephone,
            'nom_utilisateur'             => $user->nom_utilisateur,
            'statut'                      => $user->statut,
            'compte_verrouille'           => $user->compte_verrouille,
            'tentatives_echec'            => $user->tentatives_echec,
            'date_derniere_connexion'     => $user->date_derniere_connexion?->toISOString(),
            'created_at'                  => $user->created_at?->toISOString(),
            'updated_at'                  => $user->updated_at?->toISOString(),
            'two_factor_authentification' => $user->two_factor_authentification,
            'two_factor_email_enabled'    => $user->two_factor_email_enabled,
            'two_factor_confirmed_at'     => $user->two_factor_confirmed_at?->toISOString(),
            'role' => $user->role ? [
                'id'           => $user->role->id,
                'code'         => $user->role->code,
                'nom_role'     => $user->role->nom_role,
                'niveau_acces' => $user->role->niveau_acces ?? 0,
            ] : null,
            'succursale' => $user->succursale ? [
                'id'        => $user->succursale->id,
                'code'      => $user->succursale->code,
                'nom'       => $user->succursale->nom,
                'type'      => $user->succursale->type,
                'ville'     => $user->succursale->ville,
                'province'  => $user->succursale->province,
                'telephone' => $user->succursale->telephone,
                'email'     => $user->succursale->email,
                'adresse'   => $user->succursale->adresse,
            ] : null,
            'initiales'        => $user->initiales,
            'est_actif'        => $user->est_actif,
            'est_en_ligne'     => $user->est_en_ligne,
            'derniere_activite'=> $user->derniere_activite?->toISOString(),
            'photo_profil'     => $user->photo_profil ? asset('storage/' . $user->photo_profil) : null,
            'preferences'      => $user->preferences,
            'permissions'      => $user->permissions_liste->toArray(),
        ];
    }

    private function reponseErreur(string $message, int $code = 400)
    {
        return response()->json([
            'success' => false,
            'error'   => $message,
        ], $code);
    }
}