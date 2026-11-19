<?php

namespace App\Http\Controllers\Dsa;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\Utilisateur;
use App\Models\Zone;
use App\Services\ZoneService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ZoneController extends Controller
{
    public function __construct(private ZoneService $service) {}

    public function index(Request $request)
    {
        $this->exiger($request, 'dsa.zones.view');

        $query = Zone::with(['superviseur:id,nom_complet,email', 'succursale:id,nom'])
            ->withCount('agentsDsa')
            ->when($request->filled('q'), function ($q) use ($request) {
                $t = '%'.$request->string('q').'%';

                $q->where(fn ($w) => $w->where('code', 'like', $t)
                    ->orWhere('nom', 'like', $t)
                    ->orWhere('ville', 'like', $t)
                    ->orWhere('region', 'like', $t));
            })
            ->when($request->filled('actif'), fn ($q) => $q->where('actif', $request->boolean('actif')))
            ->orderBy('nom');

        return response()->json([
            'success' => true,
            'data' => $query->paginate(min($request->integer('per_page', 15), 100)),
        ]);
    }

    /**
     * Étape 1 : le superviseur est choisi dans le formulaire ; la succursale de la zone est reprise
     * automatiquement de ce superviseur (un succursale_id envoyé par le client est ignoré).
     */
    public function store(Request $request)
    {
        $this->exiger($request, 'dsa.zones.manage');

        $zone = $this->service->creer($this->validateZone($request), $request->user());

        return response()->json(['success' => true, 'message' => 'Zone créée', 'data' => $zone], 201);
    }

    public function show(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.zones.view');

        $zone = Zone::with([
            'superviseur:id,nom_complet,email',
            'succursale:id,nom',
            'agentsDsa:id,code,utilisateur_id,zone_id,statut',
            'agentsDsa.utilisateur:id,nom_complet,email,telephone',
        ])
            ->withCount('agentsDsa')
            ->findOrFail($id);

        return response()->json(['success' => true, 'data' => $zone]);
    }

    public function update(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.zones.manage');

        $zone = Zone::findOrFail($id);

        return response()->json([
            'success' => true,
            'message' => 'Zone mise à jour',
            'data' => $this->service->modifier($zone, $this->validateZone($request, $zone->id), $request->user()),
        ]);
    }

    public function destroy(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.zones.manage');

        $this->service->supprimer(Zone::findOrFail($id), $request->user());

        return response()->json(['success' => true, 'message' => 'Zone supprimée']);
    }

    /**
     * Liste pour le formulaire d'AGENT : chaque zone avec sa succursale
     * (« Zone : Centre-ville — Succursale : Goma » : c'est la succursale que recevra le compte POS de l'agent).
     */
    public function options(Request $request)
    {
        $this->exiger($request, 'dsa.zones.view');

        return response()->json([
            'success' => true,
            'data' => Zone::where('actif', true)
                ->with('succursale:id,nom')
                ->orderBy('nom')
                ->get(['id', 'code', 'nom', 'region', 'ville', 'succursale_id']),
        ]);
    }

    /**
     * Liste pour le formulaire de ZONE : chaque superviseur avec sa succursale
     * (« Superviseur : Jean — Succursale : Goma » : c'est la succursale que recevra la zone).
     * ?tous=1 : tous les utilisateurs actifs, pas seulement le rôle SUPERVISEUR_DSA.
     */
    public function superviseurs(Request $request)
    {
        $this->exiger($request, 'dsa.zones.view');

        $roleIds = Role::where('code', 'CHEF_AGENCE')->pluck('id');

        $superviseurs = Utilisateur::query()
            ->where('statut', 'ACTIF')
            ->when(! $request->boolean('tous'), fn ($q) => $q->whereIn('role_id', $roleIds))
            ->with('succursale:id,nom')
            ->orderBy('nom_complet')
            ->get(['id', 'nom_complet', 'email', 'succursale_id']);

        return response()->json([
            'success' => true,
            'data' => $superviseurs->map(fn ($u) => [
                'id' => $u->id,
                'nom_complet' => $u->nom_complet,
                'email' => $u->email,
                'succursale_id' => $u->succursale_id,
                'succursale_nom' => $u->succursale?->nom,
                'assignable' => $u->succursale_id !== null, // sans succursale, la zone ne peut pas être créée
            ])->values(),
        ]);
    }

    /** Pas de succursale_id ici : elle vient toujours du superviseur. */
    private function validateZone(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('zones', 'code')->ignore($ignoreId)],
            'nom' => 'required|string|max:150',
            'region' => 'nullable|string|max:100',
            'ville' => 'nullable|string|max:100',
            'superviseur_id' => 'required|integer|exists:utilisateurs,id',
            'coordonnees_centre' => 'nullable|array',
            'rayon_km' => 'nullable|numeric|min:0',
            'actif' => 'sometimes|boolean',
        ]);
    }

    private function exiger(Request $request, string $permission): void
    {
        abort_unless($request->user()?->hasPermission($permission), 403, 'Action non autorisée');
    }
}