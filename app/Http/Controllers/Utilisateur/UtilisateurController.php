<?php
// app/Http/Controllers/Utilisateur/UtilisateurController.php

namespace App\Http\Controllers\Utilisateur;

use App\Http\Controllers\Controller;
use App\Models\AgentDsa;
use App\Models\Role;
use App\Models\Succursale;
use App\Models\Utilisateur;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class UtilisateurController extends Controller
{
    private const ROLES_FULL_ACCESS = ['SUPER_ADMIN', 'AUDITEUR'];

    private const CHAMPS_SENSIBLES = [
        'password_hash', 'salt', 'two_factor_secret',
        'two_factor_recovery_codes', 'remember_token',
    ];

    // ============================================================
    // CRUD UTILISATEURS
    // ============================================================

    public function index(Request $request)
    {
        $user = $request->user();

        if (!$user->role) {
            Log::warning('Utilisateur sans rôle', ['user_id' => $user->id]);
            return $this->reponseVide();
        }

        $query = Utilisateur::select([
            'id', 'matricule', 'nom_complet', 'email', 'telephone',
            'nom_utilisateur', 'role_id', 'succursale_id', 'statut',
            'compte_verrouille', 'date_derniere_connexion', 'created_at', 'two_factor_email_enabled',
        ])->with([
            'role' => fn($q) => $q->select('id', 'code', 'nom_role', 'niveau_acces'),
            'succursale' => fn($q) => $q->select('id', 'nom', 'code'),
        ]);

        $this->applyUserRestrictions($query, $user);
        $this->appliquerFiltres($query, $request);

        return response()->json([
            'success' => true,
            'data'    => $query->orderBy('created_at', 'desc')->paginate($this->parPage($request)),
            'stats'   => $this->getFilteredStats($user, $request),
        ]);
    }

    public function show($id)
    {
        $utilisateur = Utilisateur::select([
            'id', 'matricule', 'nom_complet', 'email', 'telephone',
            'nom_utilisateur', 'role_id', 'succursale_id', 'statut',
            'compte_verrouille', 'tentatives_echec', 'photo_profil',
            'preferences', 'date_derniere_connexion', 'date_expiration_mdp',
            'two_factor_authentification', 'two_factor_email_enabled',
            'created_at', 'updated_at',
        ])->with([
            'role' => fn($q) => $q->select('id', 'code', 'nom_role', 'niveau_acces'),
            'succursale' => fn($q) => $q->select('id', 'nom', 'code'),
            'audits' => fn($q) => $q->select('id', 'id_utilisateur', 'type_action', 'table_type', 'created_at')
                                    ->latest()->limit(10),
        ])->findOrFail($id);

        if (!$this->canViewUser(auth()->user(), $utilisateur)) {
            return response()->json(['error' => 'Non autorisé à voir cet utilisateur'], 403);
        }

        return response()->json([
            'success' => true,
            'data'    => $utilisateur,
            'stats'   => [
                'nombre_connexions'  => $utilisateur->audits()->whereIn('type_action', ['LOGIN', 'CONNEXION'])->count(),
                'derniere_connexion' => $utilisateur->date_derniere_connexion,
                'en_ligne'           => Cache::has('user-is-online-' . $utilisateur->id),
                'est_systeme'        => $utilisateur->est_systeme ?? false,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $user = auth()->user();

        if (!$user->hasPermission('create-users')) {
            return $this->refus('Vous n\'avez pas les droits pour créer des utilisateurs');
        }

        $role = $request->filled('role_code')
            ? Role::where('code', $request->role_code)->first()
            : Role::find($request->role_id);

        if (!$role) {
            return response()->json(['success' => false, 'error' => 'Rôle invalide'], 400);
        }

        $restriction = $this->checkRoleRestrictions($user, $role, $request);
        if ($restriction !== true) return $restriction;

        $validator = $this->validateStore($request);
        if ($validator !== true) return $validator;

        if (!$this->dansPerimetre($user, $request->succursale_id)) {
            return $this->refus('Succursale hors de votre périmètre');
        }

        $utilisateur = DB::transaction(fn() => $this->createUser($request, $role, $user));

        return response()->json([
            'success' => true,
            'message' => 'Utilisateur créé avec succès',
            'data'    => $utilisateur->load([
                'role' => fn($q) => $q->select('id', 'code', 'nom_role'),
                'succursale' => fn($q) => $q->select('id', 'nom', 'code'),
            ]),
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $utilisateur = Utilisateur::findOrFail($id);
        $acteur = auth()->user();
        $soiMeme = $acteur->id === $utilisateur->id;

        if (!$soiMeme) {
            if (!$acteur->hasPermission('manage-all-users') || !$this->peutGerer($utilisateur)) {
                return $this->refus();
            }
        }

        $validator = $this->validateUpdate($request, $utilisateur);
        if ($validator !== true) return $validator;

        $changeRole = $request->filled('role_id') && $request->role_id != $utilisateur->role_id;
        $changeSuccursale = $request->filled('succursale_id')
            && $request->succursale_id != $utilisateur->succursale_id;

        if ($changeRole) {
            $role = Role::findOrFail($request->role_id);
            if ($soiMeme || !$acteur->hasPermission('change-users-role') || !$this->peutAttribuer($role)) {
                return $this->refus('Non autorisé à modifier le rôle');
            }
        }

        if ($changeSuccursale
            && (($soiMeme && !$acteur->isSuperAdmin()) || !$this->dansPerimetre($acteur, $request->succursale_id))) {
            return $this->refus('Non autorisé à modifier la succursale');
        }

        // Changer son propre email exige le mot de passe actuel.
        if ($soiMeme && $request->filled('email') && $request->email !== $utilisateur->email
            && !Hash::check((string) $request->mot_de_passe_actuel, $utilisateur->password_hash)) {
            throw ValidationException::withMessages([
                'mot_de_passe_actuel' => 'Mot de passe actuel requis pour changer l\'email.',
            ]);
        }

        DB::transaction(function () use ($request, $utilisateur, $changeRole, $changeSuccursale) {
            if ($changeRole) {
                $this->handleRoleChange($utilisateur, $request);
                $utilisateur->role_id = $request->role_id;
                $utilisateur->unsetRelation('role');
            }

            if ($changeSuccursale) {
                $utilisateur->succursale_id = $request->succursale_id;
            }

            $utilisateur->fill($request->only(['nom_complet', 'email', 'telephone', 'preferences']));

            if ($request->hasFile('photo_profil')) {
                $this->handlePhotoUpload($utilisateur, $request);
            }

            $utilisateur->save();

            if ($changeSuccursale) {
                $this->handleSuccursaleChange($utilisateur, $request);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Utilisateur mis à jour',
            'data'    => $utilisateur->fresh([
                'role' => fn($q) => $q->select('id', 'code', 'nom_role'),
                'succursale' => fn($q) => $q->select('id', 'nom', 'code'),
            ]),
        ]);
    }

    public function destroy($id)
    {
        $utilisateur = Utilisateur::findOrFail($id);

        if (!auth()->user()->hasPermission('manage-all-users')) {
            return $this->refus('Non autorisé à supprimer des utilisateurs');
        }

        if ($raison = $this->raisonNonSupprimable($utilisateur)) {
            return response()->json(['error' => $raison], 400);
        }

        $utilisateur->delete();

        return response()->json(['success' => true, 'message' => 'Utilisateur supprimé']);
    }

    public function bulkDestroy(Request $request)
    {
        if (!auth()->user()->hasPermission('manage-all-users')) {
            return $this->refus();
        }

        $request->validate([
            'ids'   => 'required|array|max:100',
            'ids.*' => 'integer|exists:utilisateurs,id',
        ]);

        $count = 0;
        $errors = [];

        foreach ($request->ids as $id) {
            $utilisateur = Utilisateur::find($id);

            if (!$utilisateur || $this->raisonNonSupprimable($utilisateur)) {
                $errors[] = "Impossible de supprimer l'utilisateur ID: {$id}";
                continue;
            }

            $utilisateur->delete();
            $count++;
        }

        return response()->json([
            'success' => true,
            'message' => "{$count} utilisateur(s) supprimé(s)",
            'errors'  => $errors,
        ]);
    }

    // ============================================================
    // ACTIVATION / DÉSACTIVATION
    // ============================================================

    public function activate($id)
    {
        $utilisateur = Utilisateur::findOrFail($id);

        if (!auth()->user()->hasPermission('block-users') || !$this->peutGerer($utilisateur)) {
            return $this->refus('Non autorisé à activer cet utilisateur');
        }

        $utilisateur->statut = 'ACTIF';
        $utilisateur->deverrouiller();

        return response()->json(['success' => true, 'message' => 'Utilisateur activé']);
    }

    public function deactivate($id)
    {
        $utilisateur = Utilisateur::findOrFail($id);

        if (!auth()->user()->hasPermission('block-users') || !$this->peutGerer($utilisateur)) {
            return $this->refus('Non autorisé à désactiver cet utilisateur');
        }

        $utilisateur->update(['statut' => 'INACTIF']);
        $utilisateur->revokeAllTokens();
        $utilisateur->deconnecterToutesSessions(false);

        return response()->json(['success' => true, 'message' => 'Utilisateur désactivé']);
    }

    // ============================================================
    // MOTS DE PASSE / RÔLES
    // ============================================================

    public function resetPassword(Request $request, $id)
    {
        $utilisateur = Utilisateur::findOrFail($id);

        if (!auth()->user()->hasPermission('reset-user-password') || !$this->peutGerer($utilisateur)) {
            return $this->refus('Non autorisé à réinitialiser ce mot de passe');
        }

        $request->validate([
            'nouveau_mot_de_passe' => ['required', 'confirmed', $this->regleMotDePasse()],
        ]);

        $utilisateur->setMotDePasse($request->nouveau_mot_de_passe);
        $utilisateur->revokeAllTokens();
        $utilisateur->deconnecterToutesSessions(false);

        return response()->json(['success' => true, 'message' => 'Mot de passe réinitialisé']);
    }

    public function assignRole(Request $request, $id)
    {
        $utilisateur = Utilisateur::findOrFail($id);
        $request->validate(['role_id' => 'required|exists:roles,id']);
        $role = Role::findOrFail($request->role_id);

        if (!auth()->user()->hasPermission('manage-user-roles')
            || !$this->peutGerer($utilisateur)
            || !$this->peutAttribuer($role)) {
            return $this->refus('Non autorisé à attribuer ce rôle');
        }

        DB::transaction(function () use ($request, $utilisateur) {
            $this->handleRoleChange($utilisateur, $request);
            $utilisateur->role_id = $request->role_id;
            $utilisateur->save();
        });

        return response()->json([
            'success' => true,
            'message' => 'Rôle assigné',
            'data'    => $utilisateur->fresh(['role' => fn($q) => $q->select('id', 'code', 'nom_role')]),
        ]);
    }

    public function removeRole($id)
    {
        $utilisateur = Utilisateur::findOrFail($id);

        if (!auth()->user()->hasPermission('manage-user-roles') || !$this->peutGerer($utilisateur)) {
            return $this->refus('Non autorisé à gérer ce rôle');
        }

        if ($utilisateur->est_systeme ?? false) {
            return response()->json(['error' => 'Impossible de modifier le rôle d\'un utilisateur système'], 400);
        }

        if (!$utilisateur->role_id) {
            return response()->json(['error' => 'Cet utilisateur n\'a pas de rôle à retirer'], 400);
        }

        $ancienRole = $utilisateur->role?->nom_role ?? 'Inconnu';

        if ($utilisateur->role?->code === 'CHEF_AGENCE') {
            Succursale::where('responsable_id', $utilisateur->id)->update(['responsable_id' => null]);
        }

        $utilisateur->role_id = null;
        $utilisateur->save();
        $utilisateur->revokeAllTokens();

        Log::info('Rôle retiré', [
            'user_id'     => $utilisateur->id,
            'ancien_role' => $ancienRole,
            'par'         => auth()->id(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Rôle retiré avec succès',
            'data'    => $utilisateur->fresh(),
        ]);
    }

    // ============================================================
    // AUDIT / STATISTIQUES
    // ============================================================

    public function audit($id, Request $request)
    {
        $utilisateur = Utilisateur::findOrFail($id);

        if (!$this->canViewUser(auth()->user(), $utilisateur)) {
            return $this->refus();
        }

        $audits = $utilisateur->audits()
            ->select(['id', 'id_utilisateur', 'type_action', 'table_type', 'table_id', 'old_values', 'new_values', 'created_at'])
            ->orderBy('created_at', 'desc')
            ->paginate($this->parPage($request))
            ->through(function ($audit) {
                $ligne = $audit->toArray();
                foreach (['old_values', 'new_values'] as $champ) {
                    $valeurs = $ligne[$champ] ?? null;
                    $estTexte = is_string($valeurs);
                    $valeurs = $estTexte ? json_decode($valeurs, true) : $valeurs;
                    if (is_array($valeurs)) {
                        $valeurs = array_diff_key($valeurs, array_flip(self::CHAMPS_SENSIBLES));
                        $ligne[$champ] = $estTexte ? json_encode($valeurs) : $valeurs;
                    }
                }
                return $ligne;
            });

        return response()->json(['success' => true, 'data' => $audits]);
    }

    public function statistiques(Request $request)
    {
        $user = auth()->user();
        $query = Utilisateur::query();
        $this->applyUserRestrictions($query, $user);

        if ($request->filled('succursale_id')) {
            $query->where('succursale_id', $request->succursale_id);
        }

        $stats = [
            'total' => (clone $query)->count(),
            'par_role' => (clone $query)->select('role_id', DB::raw('count(*) as total'))
                ->with('role:id,nom_role,code')
                ->groupBy('role_id')
                ->get()
                ->map(fn($item) => [
                    'role'  => $item->role?->nom_role,
                    'code'  => $item->role?->code,
                    'total' => $item->total,
                ]),
            'par_succursale' => (clone $query)->select('succursale_id', DB::raw('count(*) as total'))
                ->with('succursale:id,nom,code')
                ->groupBy('succursale_id')
                ->get()
                ->map(fn($item) => [
                    'succursale' => $item->succursale?->nom,
                    'total'      => $item->total,
                ]),
            'evolution' => (clone $query)->select(
                DB::raw('DATE(created_at) as date'),
                DB::raw('count(*) as total')
            )
                ->where('created_at', '>=', now()->subDays(30))
                ->groupBy('date')
                ->orderBy('date')
                ->get(),
        ];

        return response()->json(['success' => true, 'data' => $stats]);
    }

    // ============================================================
    // EXPORT
    // ============================================================

    public function export(Request $request)
    {
        $user = auth()->user();

        if (!$user->isSuperAdmin() && !$user->hasPermission('export-users')) {
            return $this->refus('Non autorisé à exporter');
        }

        $query = Utilisateur::with(['role:id,nom_role,code', 'succursale:id,nom,code']);
        $this->applyUserRestrictions($query, $user);
        $this->appliquerFiltres($query, $request);

        $csv = $this->genererCSV($query->get());

        Log::info('Export utilisateurs', ['par' => $user->id]);

        return response($csv)
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="utilisateurs_' . now()->format('Y-m-d_His') . '.csv"');
    }

    // ============================================================
    // 2FA
    // ============================================================

    public function enableEmail2fa(Request $request, $userId)
    {
        if (!auth()->user()?->hasRole('SUPER_ADMIN')) {
            return $this->refus('Accès refusé');
        }

        $user = Utilisateur::findOrFail($userId);

        if ($user->two_factor_email_enabled) {
            return response()->json(['success' => false, 'error' => '2FA déjà activé'], 400);
        }

        $user->activer2FAEmail();

        return response()->json(['success' => true, 'message' => '2FA activé avec succès pour l’utilisateur']);
    }

    public function disableEmail2fa(Request $request, $userId)
    {
        if (!auth()->user()?->hasRole('SUPER_ADMIN')) {
            return $this->refus('Accès refusé');
        }

        Utilisateur::findOrFail($userId)->desactiver2FAEmail();

        return response()->json(['success' => true, 'message' => '2FA désactivé avec succès pour l’utilisateur']);
    }

    // ============================================================
    // AGENTS DSA — table agents_dsa
    // ============================================================

    public function agents(Request $request)
    {
        $user = $request->user();

        if (!$user->isSuperAdmin() && !$user->hasPermission('view-users')) {
            return $this->refus();
        }

        $query = AgentDsa::query()
            ->select([
                'id', 'code', 'utilisateur_id', 'succursale_id', 'zone_id',
                'superviseur_id', 'telephone', 'adresse', 'date_embauche', 'statut',
            ])
            ->with([
                'utilisateur:id,nom_complet,email,telephone,photo_profil',
                'succursale:id,nom,code',
                'zone:id,nom,code',
                'superviseur:id,nom_complet,nom_utilisateur,email,telephone',
            ]);

        if (!$user->isSuperAdmin() && !$user->hasPermission('view-all-users')) {
            $query->where('succursale_id', $user->succursale_id ?? 0);
        }

        if ($request->boolean('actifs_only', true)) {
            $query->where('statut', 'ACTIF');
        } elseif ($request->filled('statut')) {
            $query->where('statut', $request->statut);
        }

        foreach (['zone_id', 'superviseur_id', 'succursale_id'] as $filtre) {
            if ($request->filled($filtre)) {
                $query->where($filtre, $request->input($filtre));
            }
        }

        if ($request->filled('recherche')) {
            $search = (string) $request->recherche;
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                  ->orWhere('telephone', 'like', "%{$search}%")
                  ->orWhereHas('utilisateur', function ($qu) use ($search) {
                      $qu->where('nom_complet', 'like', "%{$search}%")
                         ->orWhere('email', 'like', "%{$search}%");
                  });
            });
        }

        $data = $query->orderBy('code')->get()->map(fn($a) => [
            'id'             => $a->id,
            'id_agent'       => $a->id,
            'code'           => $a->code,
            'utilisateur_id' => $a->utilisateur_id,
            'nom_complet'    => $a->utilisateur?->nom_complet,
            'email'          => $a->utilisateur?->email,
            'telephone'      => $a->telephone ?? $a->utilisateur?->telephone,
            'photo_profil'   => $a->utilisateur?->photo_profil,
            'succursale_id'  => $a->succursale_id,
            'succursale'     => $a->succursale?->only(['id', 'nom', 'code']),
            'zone_id'        => $a->zone_id,
            'id_zone'        => $a->zone_id,
            'zone'           => $a->zone?->only(['id', 'nom', 'code']),
            'superviseur_id' => $a->superviseur_id,
            'superviseur'    => $a->superviseur ? [
                'id'              => $a->superviseur->id,
                'nom_complet'     => $a->superviseur->nom_complet,
                'nom_utilisateur' => $a->superviseur->nom_utilisateur,
                'telephone'       => $a->superviseur->telephone,
            ] : null,
            'adresse'        => $a->adresse,
            'date_embauche'  => $a->date_embauche?->format('Y-m-d'),
            'statut'         => $a->statut,
        ]);

        return response()->json(['success' => true, 'data' => $data]);
    }

    // ============================================================
    // CONTRÔLES D'ACCÈS
    // ============================================================

    private function dansPerimetre(Utilisateur $acteur, $succursaleId): bool
    {
        return $acteur->isSuperAdmin()
            || $acteur->hasPermission('manage-all-users')
            || $acteur->canAccessSuccursale($succursaleId);
    }

    // Jamais soi-même, jamais un niveau égal ou supérieur (sauf SUPER_ADMIN).
    private function peutGerer(Utilisateur $cible): bool
    {
        $acteur = auth()->user();

        if ($acteur->id === $cible->id) {
            return false;
        }

        if ($acteur->isSuperAdmin()) {
            return true;
        }

        return $cible->role_level < $acteur->role_level
            && $this->dansPerimetre($acteur, $cible->succursale_id);
    }

    private function peutAttribuer(Role $role): bool
    {
        $acteur = auth()->user();

        return $acteur->isSuperAdmin()
            || ($role->code !== 'SUPER_ADMIN' && ($role->niveau_acces ?? 0) < $acteur->role_level);
    }

    private function raisonNonSupprimable(Utilisateur $cible): ?string
    {
        if ($cible->est_systeme ?? false) {
            return 'Impossible de supprimer un utilisateur système';
        }

        if (!$this->peutGerer($cible)) {
            return 'Non autorisé à supprimer cet utilisateur';
        }

        if ($cible->caisses()->where('statut', 'OUVERTE')->exists()) {
            return 'Cet utilisateur a des caisses ouvertes. Fermez-les d\'abord.';
        }

        return null;
    }

    private function refus(string $message = 'Non autorisé')
    {
        return response()->json(['success' => false, 'error' => $message], 403);
    }

    // ============================================================
    // MÉTHODES PRIVÉES
    // ============================================================

    private function applyUserRestrictions($query, Utilisateur $user): void
    {
        if ($user->isSuperAdmin()) {
            return;
        }

        if (!empty($user->succursale_id)
            && ($user->isChefAgence() || $user->hasPermission('view-users'))) {
            $query->where('succursale_id', $user->succursale_id);
            return;
        }

        $query->where('id', $user->id);
    }

    private function appliquerFiltres($query, Request $request): void
    {
        foreach (['statut', 'role_id', 'succursale_id'] as $filtre) {
            if ($request->filled($filtre)) {
                $query->where($filtre, $request->input($filtre));
            }
        }

        if ($request->filled('recherche')) {
            $search = (string) $request->recherche;
            $query->where(function ($q) use ($search) {
                foreach (['nom_complet', 'nom_utilisateur', 'email', 'telephone', 'matricule'] as $champ) {
                    $q->orWhere($champ, 'like', "%{$search}%");
                }
            });
        }
    }

    private function parPage(Request $request): int
    {
        return max(1, min((int) $request->input('per_page', 15), 100));
    }

    private function canViewUser($user, $target): bool
    {
        if (in_array($user->role?->code, self::ROLES_FULL_ACCESS)
            || $user->hasPermission('manage-all-users')
            || $user->hasPermission('view-all-users')
            || $user->id === $target->id) {
            return true;
        }

        return $user->hasPermission('view-users')
            && $user->succursale_id !== null
            && $target->succursale_id == $user->succursale_id;
    }

    private function getFilteredStats($user, Request $request): array
    {
        $query = Utilisateur::query();
        $this->applyUserRestrictions($query, $user);
        $this->appliquerFiltres($query, $request);

        $stats = (clone $query)->selectRaw("
            COUNT(*) as total,
            SUM(CASE WHEN statut = 'ACTIF' THEN 1 ELSE 0 END) as actifs,
            SUM(CASE WHEN statut = 'INACTIF' THEN 1 ELSE 0 END) as inactifs,
            SUM(CASE WHEN compte_verrouille = 1 THEN 1 ELSE 0 END) as verrouilles
        ")->first();

        // La clé inclut l'utilisateur pour ne pas partager les chiffres.
        $enLigne = Cache::remember(
            'users_online_count_' . $user->id . '_' . md5(json_encode($request->all())),
            60,
            fn() => (clone $query)->pluck('id')
                ->filter(fn($id) => Cache::has('user-is-online-' . $id))
                ->count()
        );

        return [
            'total'       => (int) $stats->total,
            'actifs'      => (int) $stats->actifs,
            'inactifs'    => (int) $stats->inactifs,
            'verrouilles' => (int) $stats->verrouilles,
            'en_ligne'    => $enLigne,
        ];
    }

    private function regleMotDePasse(): Password
    {
        return Password::min(12)->mixedCase()->numbers()->symbols();
    }

    private function validateStore($request)
    {
        $validator = validator($request->all(), [
            'nom_complet'         => 'required|string|max:100',
            'email'               => 'required|email|unique:utilisateurs,email',
            'telephone'           => 'required|string|max:20',
            'succursale_id'       => 'required|exists:succursales,id',
            'nom_utilisateur'     => 'required|string|max:100|unique:utilisateurs,nom_utilisateur',
            'mot_de_passe'        => ['required', 'confirmed', $this->regleMotDePasse()],
            'photo_profil'        => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'date_expiration_mdp' => 'nullable|date|after:today',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        return true;
    }

    private function validateUpdate($request, $utilisateur)
    {
        $validator = validator($request->all(), [
            'nom_complet'   => 'sometimes|string|max:100',
            'email'         => ['sometimes', 'email', Rule::unique('utilisateurs')->ignore($utilisateur->id)],
            'telephone'     => 'sometimes|string|max:20',
            'role_id'       => 'sometimes|exists:roles,id',
            'succursale_id' => 'sometimes|exists:succursales,id',
            'photo_profil'  => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'preferences'   => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        return true;
    }

    private function checkRoleRestrictions($user, $role, $request)
    {
        if (!$this->peutAttribuer($role)) {
            return $this->refus('Vous ne pouvez pas créer un compte de ce niveau');
        }

        if ($user->role?->code === 'CHEF_AGENCE') {
            $rolesAutorises = [
                'UTILISATEUR', 'MAGASINIER', 'CAISSIER',
                'LIVREUR', 'GESTIONNAIRE_DEPOT', 'GESTIONNAIRE_STOCK',
            ];

            if (!in_array($role->code, $rolesAutorises)) {
                return $this->refus('En tant que CHEF_AGENCE, vous ne pouvez créer que : ' . implode(', ', $rolesAutorises));
            }

            if ($request->succursale_id != $user->succursale_id) {
                return $this->refus('Vous ne pouvez créer que dans votre succursale');
            }
        }

        return true;
    }

    private function createUser($request, $role, $user)
    {
        $utilisateur = new Utilisateur();
        $utilisateur->nom_complet     = $request->nom_complet;
        $utilisateur->email           = $request->email;
        $utilisateur->telephone       = $request->telephone;
        $utilisateur->role_id         = $role->id;
        $utilisateur->succursale_id   = $request->succursale_id;
        $utilisateur->nom_utilisateur = $request->nom_utilisateur;
        $utilisateur->setMotDePasse($request->mot_de_passe);

        if ($request->filled('date_expiration_mdp')) {
            $utilisateur->date_expiration_mdp = $request->date_expiration_mdp;
        }

        if ($request->hasFile('photo_profil')) {
            $utilisateur->photo_profil = $request->file('photo_profil')->store('photos_profil', 'public');
        }

        $utilisateur->save();

        if ($role->code === 'CHEF_AGENCE') {
            $succursale = Succursale::find($request->succursale_id);
            if ($succursale) {
                $succursale->responsable_id = $utilisateur->id;
                $succursale->save();

                Log::info('Chef agence assigné', [
                    'user_id'       => $utilisateur->id,
                    'succursale_id' => $succursale->id,
                    'par'           => $user->id,
                ]);
            }
        }

        return $utilisateur;
    }

    private function handleRoleChange($utilisateur, $request)
    {
        $nouveauRole = Role::find($request->role_id);
        $ancienRole  = Role::find($utilisateur->role_id);

        if ($nouveauRole?->code === 'CHEF_AGENCE') {
            $succursale = Succursale::find($request->succursale_id ?? $utilisateur->succursale_id);

            if ($succursale && $succursale->responsable_id && $succursale->responsable_id != $utilisateur->id) {
                throw ValidationException::withMessages([
                    'role_id' => 'Cette succursale a déjà un chef d\'agence.',
                ]);
            }
        }

        if ($ancienRole?->code === 'CHEF_AGENCE' && $nouveauRole && $nouveauRole->code !== 'CHEF_AGENCE') {
            Succursale::where('responsable_id', $utilisateur->id)->update(['responsable_id' => null]);

            Log::info('Chef d\'agence retiré automatiquement', [
                'utilisateur_id' => $utilisateur->id,
                'par'            => auth()->id(),
            ]);
        }
    }

    private function handlePhotoUpload($utilisateur, $request): void
    {
        if ($utilisateur->photo_profil) {
            Storage::disk('public')->delete($utilisateur->photo_profil);
        }

        $utilisateur->photo_profil = $request->file('photo_profil')->store('photos_profil', 'public');
    }

    private function handleSuccursaleChange($utilisateur, $request): void
    {
        if (Role::find($utilisateur->role_id)?->code !== 'CHEF_AGENCE') {
            return;
        }

        Succursale::where('responsable_id', $utilisateur->id)->update(['responsable_id' => null]);

        $nouvelle = Succursale::find($request->succursale_id);
        if ($nouvelle && !$nouvelle->responsable_id) {
            $nouvelle->responsable_id = $utilisateur->id;
            $nouvelle->save();

            Log::info('Chef d\'agence réassigné', [
                'utilisateur_id'      => $utilisateur->id,
                'nouvelle_succursale' => $request->succursale_id,
                'par'                 => auth()->id(),
            ]);
        }
    }

    private function reponseVide()
    {
        return response()->json([
            'success' => true,
            'data'    => ['data' => [], 'total' => 0],
            'stats'   => ['total' => 0, 'actifs' => 0, 'inactifs' => 0, 'verrouilles' => 0, 'en_ligne' => 0],
        ]);
    }

    private function genererCSV($utilisateurs)
    {
        $output = fopen('php://temp', 'r+');

        fputcsv($output, [
            'Matricule', 'Nom complet', 'Email', 'Téléphone',
            'Rôle', 'Succursale', 'Statut', 'Date création',
        ]);

        // Neutralise les formules exécutées par Excel.
        $sur = fn($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : $v;

        foreach ($utilisateurs as $user) {
            fputcsv($output, array_map($sur, [
                $user->matricule,
                $user->nom_complet,
                $user->email,
                $user->telephone,
                $user->role?->nom_role,
                $user->succursale?->nom,
                $user->statut,
                $user->created_at?->format('d/m/Y H:i'),
            ]));
        }

        rewind($output);
        $csv = stream_get_contents($output);
        fclose($output);

        return $csv;
    }
}