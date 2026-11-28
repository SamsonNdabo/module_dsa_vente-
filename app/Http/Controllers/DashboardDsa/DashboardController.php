<?php

namespace App\Http\Controllers\DashboardDsa;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(protected DashboardService $service) {}

    /** GET /api/dashboard/dsa/{agentDsaId} */
    public function dsa(Request $r, int $agentDsaId)
    {
        $data = $r->validate([
            'date_debut' => 'required|date',
            'date_fin'   => 'required|date|after_or_equal:date_debut',
        ]);

        return response()->json([
            'success' => true,
            'data'    => $this->service->dashboardDsa(
                $agentDsaId,
                $data['date_debut'],
                $data['date_fin']
            ),
        ]);
    }

    /** GET /api/dashboard/superviseur/{superviseurId} */
    public function superviseur(Request $r, int $superviseurId)
    {
        $data = $r->validate([
            'date_debut' => 'required|date',
            'date_fin'   => 'required|date|after_or_equal:date_debut',
        ]);

        return response()->json([
            'success' => true,
            'data'    => $this->service->dashboardSuperviseur(
                $superviseurId,
                $data['date_debut'],
                $data['date_fin']
            ),
        ]);
    }

    /** GET /api/dashboard/paie?periode=2026-10 */
    public function paie(Request $r)
    {
        $data = $r->validate([
            'periode' => 'required|string|size:7',   // format YYYY-MM
        ]);

        return response()->json([
            'success' => true,
            'data'    => $this->service->dashboardPaie($data['periode']),
        ]);
    }
}