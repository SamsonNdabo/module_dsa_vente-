<?php

namespace App\Http\Controllers\AgentDsa;

use App\Http\Controllers\Controller;
use App\Models\AgentDsa\{AffectationAgent, AgentDsa};
use Illuminate\Http\Request;

class AffectationAgentController extends Controller
{
    public function index(Request $r, AgentDsa $agent)
    {
        return AffectationAgent::with(['zone','succursale','superviseur:id,nom_complet','partenaire:id,code,nom'])
            ->where('agent_dsa_id', $agent->id)
            ->orderByDesc('date_debut')
            ->paginate($r->per_page ?? 30);
    }

    public function enCours(AgentDsa $agent)
    {
        return AffectationAgent::with(['zone','succursale','superviseur:id,nom_complet','partenaire:id,code,nom'])
            ->where('agent_dsa_id', $agent->id)
            ->whereNull('date_fin')
            ->first();
    }

    /**
     * Affectation manuelle avec date passée (backfill historique).
     */
    public function store(Request $r, AgentDsa $agent)
    {
        $data = $r->validate([
            'zone_id'          => 'nullable|exists:zones,id',
            'succursale_id'    => 'nullable|exists:succursales,id',
            'superviseur_id'   => 'nullable|exists:utilisateurs,id',
            'partenaire_id'    => 'nullable|exists:partenaires,id',
            'campagne'         => 'nullable|string|max:100',
            'type_affectation' => 'required|in:ZONE,SUPERVISEUR,CAMPAGNE,PARTENAIRE',
            'date_debut'       => 'required|date',
            'date_fin'         => 'nullable|date|after_or_equal:date_debut',
            'motif_changement' => 'nullable|string',
        ]);

        $data['agent_dsa_id'] = $agent->id;
        $data['cree_par']     = auth()->id();

        return response()->json(AffectationAgent::create($data)->load(['zone','succursale','superviseur']), 201);
    }
}