<?php

namespace App\Observers;

use App\Models\AgentDsa;
use App\Models\AffectationAgent;
use App\Models\Role;
use Illuminate\Support\Facades\DB;

class AgentDsaObserver
{
    /**
     * Attribue automatiquement le rôle AGENT_DSA à la création.
     */
    public function created(AgentDsa $agent): void
    {
        // 1. Assigner rôle
        $role = Role::where('code', 'AGENT_DSA')->first();
        if ($role && $agent->utilisateur && $agent->utilisateur->role_id !== $role->id) {
            $agent->utilisateur->update(['role_id' => $role->id]);
        }

        // 2. Historiser l'affectation initiale
        $this->creerAffectation($agent, 'initial');
    }

    /**
     * Historise les changements de zone / succursale / superviseur.
     */
    public function updated(AgentDsa $agent): void
    {
        $champsSurveilles = ['zone_id', 'succursale_id', 'superviseur_id'];
        $dirty = array_intersect(array_keys($agent->getDirty()), $champsSurveilles);
        if (empty($dirty)) return;

        $this->creerAffectation($agent, 'changement');
    }

    protected function creerAffectation(AgentDsa $agent, string $motif): void
    {
        DB::transaction(function () use ($agent, $motif) {
            // Clôturer l'affectation en cours
            AffectationAgent::where('agent_dsa_id', $agent->id)
                ->whereNull('date_fin')
                ->update([
                    'date_fin'         => now()->subDay()->toDateString(),
                    'motif_changement' => $motif,
                ]);

            // Créer la nouvelle
            AffectationAgent::create([
                'agent_dsa_id'     => $agent->id,
                'zone_id'          => $agent->zone_id,
                'succursale_id'    => $agent->succursale_id,
                'superviseur_id'   => $agent->superviseur_id,
                'partenaire_id'    => null,   // rempli si applicable
                'type_affectation' => 'ZONE',
                'date_debut'       => now()->toDateString(),
                'cree_par'         => auth()->id(),
            ]);
        });
    }
}