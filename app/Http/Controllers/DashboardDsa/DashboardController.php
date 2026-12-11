<?php

namespace App\Http\Controllers\DashboardDsa;

use App\Http\Controllers\Controller;
use App\Models\AgentDsa;
use App\Models\Utilisateur;
use App\Services\DashboardDsaService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class DashboardController extends Controller
{
    public function __construct(protected DashboardDsaService $service) {}

    /**
     * GET /api/dsa/dashboard
     * Dashboard de l'AGENT CONNECTÉ (aucun id à fournir).
     * Le périmètre est déduit de auth()->user().
     */
    public function monDashboard(Request $request)
    {
        [$debut, $fin] = $this->periode($request);

        $ctx = $this->contexteAgentConnecte();

        return response()->json([
            'success' => true,
            'data' => [
                'periode' => ['date_debut' => $debut->toDateString(), 'date_fin' => $fin->toDateString()],
                'agent'   => $ctx['agent_resume'],
                'kpis'    => $this->service->kpisAgent($ctx['agent_id'], $debut, $fin),
            ],
        ]);
    }

    /**
     * GET /api/dsa/dashboard/superviseur
     * Dashboard du SUPERVISEUR CONNECTÉ (ses agents uniquement).
     */
    public function monSuperviseur(Request $request)
    {
        [$debut, $fin] = $this->periode($request);

        $user = auth()->user();
        if (!$user) abort(401, 'Non authentifié.');

        if (!$user->hasPermission('dsa.superviser') && !$user->isAdmin()) {
            abort(403, "Accès réservé aux superviseurs.");
        }

        return response()->json([
            'success' => true,
            'data'    => $this->service->kpisSuperviseur($user, $debut, $fin),
        ]);
    }

    /**
     * GET /api/dsa/dashboard/agent/{agentDsaId}
     * Consultation d'un agent précis (superviseur/superadmin uniquement).
     */
    public function agent(Request $request, int $agentDsaId)
    {
        [$debut, $fin] = $this->periode($request);
        $user = auth()->user();
        if (!$user) abort(401, 'Non authentifié.');

        $agent = AgentDsa::findOrFail($agentDsaId);

        // Un agent ne peut consulter QUE son propre dashboard via /monDashboard.
        // Ici on exige superviseur du même périmètre ou admin.
        if (!$this->peutVoirAgent($user, $agent)) {
            abort(403, "Cet agent est hors de votre périmètre.");
        }

        return response()->json([
            'success' => true,
            'data' => [
                'periode' => ['date_debut' => $debut->toDateString(), 'date_fin' => $fin->toDateString()],
                'agent'   => $this->service->resumeAgent($agent),
                'kpis'    => $this->service->kpisAgent($agent->id, $debut, $fin),
            ],
        ]);
    }

    // ─────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────

    private function periode(Request $r): array
    {
        $data = $r->validate([
            'date_debut' => 'nullable|date',
            'date_fin'   => 'nullable|date|after_or_equal:date_debut',
        ]);

        $debut = !empty($data['date_debut'])
            ? Carbon::parse($data['date_debut'])->startOfDay()
            : Carbon::now()->startOfMonth();

        $fin = !empty($data['date_fin'])
            ? Carbon::parse($data['date_fin'])->endOfDay()
            : Carbon::now()->endOfDay();

        return [$debut, $fin];
    }

    private function contexteAgentConnecte(): array
    {
        $user = auth()->user();
        if (!$user) abort(401, 'Non authentifié.');

        $agent = $user->agentDsa;
        if (!$agent) {
            abort(403, "Votre compte n'est pas associé à un profil agent DSA.");
        }
        if (!$agent->estActif()) {
            abort(403, "Votre profil agent n'est pas actif.");
        }

        return [
            'agent_id'     => (int) $agent->id,
            'agent_resume' => [
                'id'           => $agent->id,
                'code'         => $agent->code,
                'nom_complet'  => $agent->nomComplet(),
                'zone'         => $agent->zone?->nom,
                'succursale_id'=> $agent->succursale_id,
                'superviseur'  => $agent->superviseur?->nom_complet,
            ],
        ];
    }

    private function peutVoirAgent(Utilisateur $user, AgentDsa $agent): bool
    {
        if ($user->isAdmin()) return true;

        if ($user->hasPermission('dsa.superviser')) {
            // Le superviseur ne voit que les agents de sa zone / ses affectations
            return (int) $agent->superviseur_id === (int) $user->id
                || $agent->affectations()
                    ->where('superviseur_id', $user->id)
                    ->whereNull('date_fin')
                    ->exists();
        }

        // Un agent ne peut consulter que lui-même
        return (int) ($user->agentDsa?->id) === (int) $agent->id;
    }
}