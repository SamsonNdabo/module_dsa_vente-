<?php

namespace App\Http\Controllers\AgentDsa;

use App\Http\Controllers\Controller;
use App\Models\AgentDsa\{ObjectifAgent, AgentDsa};
use App\Services\Agent\ObjectifService;
use Illuminate\Http\Request;

class ObjectifAgentController extends Controller
{
    public function __construct(protected ObjectifService $service) {}

    public function index(Request $r, AgentDsa $agent)
    {
        return ObjectifAgent::with(['partenaire:id,code,nom','produit:id,code,nom'])
            ->where('agent_dsa_id', $agent->id)
            ->when($r->periode_valeur, fn($q) => $q->where('periode_valeur', $r->periode_valeur))
            ->when($r->statut,         fn($q) => $q->where('statut', $r->statut))
            ->when($r->type_indicateur,fn($q) => $q->where('type_indicateur', $r->type_indicateur))
            ->orderByDesc('date_debut')
            ->get();
    }

    public function store(Request $r, AgentDsa $agent)
    {
        $data = $r->validate([
            'partenaire_id'      => 'nullable|exists:partenaires,id',
            'produit_epargne_id' => 'nullable|exists:produits_epargne,id',
            'type_indicateur'    => 'required|in:NB_VISITES,NB_COMPTES_OUVERTS,VOLUME_DEPOT,VOLUME_RETRAIT,COMMISSIONS,NB_NOUVEAUX_CLIENTS',
            'periode_type'       => 'required|in:JOUR,SEMAINE,MOIS,TRIMESTRE,ANNEE',
            'periode_valeur'     => 'required|string|max:20',
            'valeur_cible'       => 'required|numeric|min:0',
            'unite'              => 'nullable|string|max:20',
            'date_debut'         => 'required|date',
            'date_fin'           => 'required|date|after_or_equal:date_debut',
        ]);

        $data['agent_dsa_id'] = $agent->id;
        $objectif = ObjectifAgent::create($data);

        // Recalculer immédiatement une première fois
        $this->service->recalculer($objectif);

        return response()->json($objectif->fresh(), 201);
    }

    public function update(Request $r, ObjectifAgent $objectif)
    {
        $data = $r->validate([
            'valeur_cible' => 'sometimes|numeric|min:0',
            'unite'        => 'nullable|string|max:20',
            'date_debut'   => 'sometimes|date',
            'date_fin'     => 'sometimes|date|after_or_equal:date_debut',
            'statut'       => 'sometimes|in:ACTIF,ATTEINT,DEPASSE,NON_ATTEINT,ANNULE',
        ]);
        $objectif->update($data);
        $this->service->recalculer($objectif);
        return response()->json($objectif->fresh());
    }

    public function destroy(ObjectifAgent $objectif)
    {
        $objectif->update(['statut' => 'ANNULE']);
        return response()->json(['message' => 'Objectif annulé.']);
    }

    /** Force le recalcul d'un objectif (admin). */
    public function recalculer(ObjectifAgent $objectif)
    {
        $valeur = $this->service->recalculer($objectif);
        return response()->json([
            'success'         => true,
            'valeur_realisee' => $valeur,
            'objectif'        => $objectif->fresh(),
        ]);
    }
}