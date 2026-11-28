<?php

namespace App\Http\Controllers\AgentDsa;

use App\Http\Controllers\Controller;
use App\Models\AgentDsa;
use App\Services\Numero\NumeroService;
use Illuminate\Http\Request;

class AgentDsaController extends Controller
{
    public function __construct(protected NumeroService $numeroService) {}

    public function index(Request $r)
    {
        return AgentDsa::with(['utilisateur:id,nom_complet,email,role_id','zone','succursale'])
            ->when($r->zone_id, fn($q) => $q->where('zone_id', $r->zone_id))
            ->when($r->statut,  fn($q) => $q->where('statut', $r->statut))
            ->paginate($r->per_page ?? 20);
    }

    public function store(Request $r)
    {
        $data = $r->validate([
            'utilisateur_id'  => 'required|exists:utilisateurs,id|unique:agents_dsa,utilisateur_id',
            'zone_id'         => 'nullable|exists:zones,id',
            'superviseur_id'  => 'nullable|exists:utilisateurs,id',
            'telephone'       => 'nullable|string|max:30',
            'adresse'         => 'nullable|string|max:255',
            'date_embauche'   => 'nullable|date',
            'objectifs'       => 'nullable|array',
        ]);

        $data['code']   = $this->numeroService->generer('AGENT_DSA', 'Y');
        $data['statut'] = 'ACTIF';

        // 👉 L'Observer AgentDsaObserver va automatiquement attribuer le rôle AGENT_DSA
        $agent = AgentDsa::create($data);

        return response()->json($agent->load('utilisateur','zone'), 201);
    }

    public function show(AgentDsa $agent)
    {
        return $agent->load([
            'utilisateur','zone','succursale','superviseur',
            'comptesEpargne.client','tournees','visites',
        ]);
    }

    public function update(Request $r, AgentDsa $agent)
    {
        $data = $r->validate([
            'zone_id'        => 'nullable|exists:zones,id',
            'superviseur_id' => 'nullable|exists:utilisateurs,id',
            'telephone'      => 'nullable|string|max:30',
            'adresse'        => 'nullable|string|max:255',
            'date_embauche'  => 'nullable|date',
            'statut'         => 'sometimes|in:ACTIF,SUSPENDU,INACTIF',
            'objectifs'      => 'nullable|array',
        ]);

        $agent->update($data);
        return response()->json($agent->fresh(['utilisateur','zone']));
    }

    public function destroy(AgentDsa $agent)
    {
        $agent->update(['statut' => 'INACTIF']);
        return response()->json(['message' => 'Agent DSA désactivé']);
    }
}