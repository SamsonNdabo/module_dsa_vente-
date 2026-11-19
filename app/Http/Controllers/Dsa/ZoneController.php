<?php

namespace App\Http\Controllers\dsa;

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
        $query = Zone::visiblePour($request->user())
            ->with(['superviseur:id,nom_complet,email', 'succursale:id,nom'])
            ->withCount('agentsDsa')
            ->when($request->filled('q'), fn ($q) => $q->recherche($request->string('q')))
            ->when($request->filled('actif'), fn ($q) => $q->where('actif', $request->boolean('actif')))
            ->orderBy('nom');

        return response()->json([
            'success' => true,
            'data' => $query->paginate(min($request->integer('per_page', 15), 100)),
        ]);
    }

    public function store(Request $request)
    {
        $zone = $this->service->creer($this->validateZone($request), $request->user());

        return response()->json(['success' => true, 'message' => 'Zone créée', 'data' => $zone], 201);
    }

    public function show(Request $request, int $id)
    {
        $zone = Zone::visiblePour($request->user())
            ->with([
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
        $zone = Zone::visiblePour($request->user())->findOrFail($id);

        return response()->json([
            'success' => true,
            'message' => 'Zone mise à jour',
            'data' => $this->service->modifier($zone, $this->validateZone($request, $zone->id), $request->user()),
        ]);
    }

    public function destroy(Request $request, int $id)
    {
        $zone = Zone::visiblePour($request->user())->findOrFail($id);
        $this->service->supprimer($zone, $request->user());

        return response()->json(['success' => true, 'message' => 'Zone supprimée']);
    }

    public function options(Request $request)
    {
        return response()->json([
            'success' => true,
            'data' => Zone::visiblePour($request->user())
                ->actives()
                ->with('succursale:id,nom')
                ->orderBy('nom')
                ->get(['id', 'code', 'nom', 'region', 'ville', 'succursale_id']),
        ]);
    }

    public function superviseurs(Request $request)
    {
        $user = $request->user();
        $roleIds = Role::whereIn('code', ['CHEF_AGENCE', 'SUPERVISEUR', 'SUPERVISEUR_DSA'])->pluck('id');

        $superviseurs = Utilisateur::query()
            ->where('statut', 'ACTIF')
            ->when(! $request->boolean('tous'), fn ($q) => $q->whereIn('role_id', $roleIds))
            ->when(
                $user->role?->code !== 'SUPER_ADMIN' && $user->succursale_id,
                fn ($q) => $q->where('succursale_id', $user->succursale_id)
            )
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
                'assignable' => $u->succursale_id !== null,
            ])->values(),
        ]);
    }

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
}