<?php

namespace App\Http\Controllers\Tournee;

use App\Http\Controllers\Controller;
use App\Models\Tournee;
use App\Services\TourneeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TourneeController extends Controller
{
    public function __construct(protected TourneeService $service) {}

    public function index(Request $r)
    {
        return Tournee::with(['agent.utilisateur:id,nom_complet', 'zone:id,nom'])
            ->when($r->agent_dsa_id, fn($q) => $q->where('agent_dsa_id', $r->agent_dsa_id))
            ->when($r->zone_id,      fn($q) => $q->where('zone_id', $r->zone_id))
            ->when($r->statut,       fn($q) => $q->where('statut', $r->statut))
            ->when($r->date_debut,   fn($q) => $q->whereDate('date_tournee', '>=', $r->date_debut))
            ->when($r->date_fin,     fn($q) => $q->whereDate('date_tournee', '<=', $r->date_fin))
            ->latest('date_tournee')
            ->paginate($r->per_page ?? 30);
    }

    public function show(Tournee $tournee)
    {
        return $tournee->load(['agent.utilisateur', 'zone', 'visites']);
    }

    public function demarrer(Request $r)
    {
        $data = $r->validate([
            'agent_dsa_id'      => 'required|exists:agents_dsa,id',
            'zone_id'           => 'nullable|exists:zones,id',
            'date_tournee'      => 'nullable|date',
            'heure_debut'       => 'nullable|date_format:H:i:s',
            'latitude_debut'    => 'nullable|numeric|between:-90,90',
            'longitude_debut'   => 'nullable|numeric|between:-180,180',
            'objectif_visites'  => 'nullable|integer|min:0',
            'commentaire'       => 'nullable|string|max:1000',
            'id_local_mobile'   => 'nullable|string|max:100',
        ]);

        $tournee = $this->service->demarrer($data, auth()->id());

        return response()->json($tournee, 201);
    }

    /**
     * Clôture — la distance et les coordonnées finales sont fournies par le front.
     * B2 : distance_parcourue_km est OBLIGATOIRE.
     */
    public function cloturer(Request $r, Tournee $tournee)
    {
        $data = $r->validate([
            'heure_fin'              => 'nullable|date_format:H:i:s',
            'latitude_fin'           => 'nullable|numeric|between:-90,90',
            'longitude_fin'          => 'nullable|numeric|between:-180,180',
            'distance_parcourue_km'  => 'required|numeric|min:0',
            'commentaire'            => 'nullable|string|max:1000',
        ]);

        $tournee = $this->service->cloturer($tournee, $data, auth()->id());

        return response()->json($tournee);
    }

    public function annuler(Request $r, Tournee $tournee)
    {
        $data = $r->validate(['motif' => 'nullable|string|max:1000']);

        $tournee = $this->service->annuler($tournee, auth()->id(), $data['motif'] ?? null);

        return response()->json([
            'success' => true,
            'data'    => $tournee,
        ]);
    }

    public function stats(Request $r)
    {
        $data = $r->validate([
            'date_debut'    => 'required|date',
            'date_fin'      => 'required|date|after_or_equal:date_debut',
            'agent_dsa_id'  => 'nullable|exists:agents_dsa,id',
            'zone_id'       => 'nullable|exists:zones,id',
        ]);

        $base = Tournee::query()
            ->whereBetween('date_tournee', [$data['date_debut'], $data['date_fin']])
            ->when($data['agent_dsa_id'] ?? null, fn($q, $v) => $q->where('agent_dsa_id', $v))
            ->when($data['zone_id']      ?? null, fn($q, $v) => $q->where('zone_id', $v));

        $totaux = (clone $base)
            ->selectRaw("
                COUNT(*)                                                          AS nb_total,
                COALESCE(SUM(CASE WHEN statut = 'CLOTUREE' THEN 1 ELSE 0 END), 0) AS nb_cloturees,
                COALESCE(SUM(CASE WHEN statut = 'EN_COURS' THEN 1 ELSE 0 END), 0) AS nb_en_cours,
                COALESCE(SUM(CASE WHEN statut = 'ANNULEE'  THEN 1 ELSE 0 END), 0) AS nb_annulees,
                COALESCE(SUM(distance_parcourue_km), 0)                           AS distance_totale,
                COALESCE(SUM(nb_visites_realisees), 0)                            AS visites_total
            ")
            ->first();

        return response()->json([
            'success' => true,
            'data'    => [
                'periode' => [
                    'date_debut' => $data['date_debut'],
                    'date_fin'   => $data['date_fin'],
                ],
                'totaux' => [
                    'nb_total'         => (int) $totaux->nb_total,
                    'nb_cloturees'     => (int) $totaux->nb_cloturees,
                    'nb_en_cours'      => (int) $totaux->nb_en_cours,
                    'nb_annulees'      => (int) $totaux->nb_annulees,
                    'distance_totale'  => round((float) $totaux->distance_totale, 2),
                    'visites_total'    => (int) $totaux->visites_total,
                ],
            ],
        ]);
    }
}