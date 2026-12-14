<?php

namespace App\Http\Controllers\CommissionDsa;

use App\Http\Controllers\Controller;
use App\Models\CommissionDsa\CommissionPartenaire;
use App\Models\AgentDsa\AgentDsa;
use App\Services\CommissionDsa\CommissionPartenaireService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CommissionPartenaireController extends Controller
{
    public function __construct(protected CommissionPartenaireService $service) {}

    public function index(Request $r)
    {
        return CommissionPartenaire::with(['partenaire:id,code,nom', 'produit:id,code,nom', 'transactionEpargne:id,reference'])
            ->when($r->partenaire_id, fn($q) => $q->where('partenaire_id', $r->partenaire_id))
            ->when($r->periode,       fn($q) => $q->where('periode', $r->periode))
            ->when($r->statut,        fn($q) => $q->where('statut', $r->statut))
            ->orderByDesc('created_at')
            ->paginate($r->per_page ?? 30);
    }

    public function show(CommissionPartenaire $commissionPartenaire)
    {
        return $commissionPartenaire->load([
            'produit',
            'devise',
            'partenaire',
            'transactionEpargne',
            'validePar',
            'remunerations',
        ]);
    }

    
    public function reception(Request $r, CommissionPartenaire $commissionPartenaire)
    {
        $data = $r->validate([
            'montant_recu' => 'required|numeric|min:0',
            'commentaire'  => 'nullable|string|max:500',
        ]);

        $cp = $this->service->enregistrerReception(
            $commissionPartenaire,
            (float) $data['montant_recu'],
            auth()->id(),
            $data['commentaire'] ?? null
        );

        return response()->json($cp);
    }

    /*public function valider(CommissionPartenaire $commissionPartenaire)
    {
        return response()->json($this->service->valider($commissionPartenaire, auth()->id()));
    }*/

    public function stats(Request $r)
    {
        $r->validate(['periode' => 'required|string|size:7']);

        $base = CommissionPartenaire::where('periode', $r->periode);

        return response()->json([
            'success' => true,
            'data'    => [
                'periode'          => $r->periode,
                'nb_commissions'   => (clone $base)->count(),
                'total_theorique'  => round((float) (clone $base)->sum('montant_theorique'), 2),
                'total_recu'       => round((float) (clone $base)->sum('montant_recu'), 2),
                'total_ecart'      => round((float) (clone $base)->sum('ecart'), 2),
                'par_statut'       => (clone $base)->select('statut', \DB::raw('COUNT(*) as total'))->groupBy('statut')->pluck('total', 'statut'),
            ],
        ]);
    }
    public function enAttente(Request $r)
    {
        $r->validate([
            'jours_min' => 'nullable|integer|min:0',
        ]);

        $joursMin = $r->jours_min ?? 0;

        $resultats = CommissionPartenaire::query()
            ->whereIn('statut', ['CALCULEE', 'CONFIRMEE'])
            ->where('created_at', '<=', now()->subDays($joursMin))
            ->select(
                'partenaire_id',
                DB::raw('COUNT(*) as nb_commissions'),
                DB::raw('SUM(montant_theorique) as montant_theorique_total'),
                DB::raw('MIN(created_at) as plus_ancienne'),
                DB::raw('MAX(created_at) as plus_recente')
            )
            ->groupBy('partenaire_id')
            ->with('partenaire:id,code,nom,type')
            ->get()
            ->map(fn($row) => [
                'partenaire_id'         => $row->partenaire_id,
                'partenaire'            => [
                    'code' => $row->partenaire?->code,
                    'nom'  => $row->partenaire?->nom,
                    'type' => $row->partenaire?->type,
                ],
                'nb_commissions'        => (int) $row->nb_commissions,
                'montant_theorique_total' => round((float) $row->montant_theorique_total, 2),
                'plus_ancienne'         => $row->plus_ancienne,
                'plus_recente'          => $row->plus_recente,
                'jours_attente_max'     => now()->diffInDays(\Carbon\Carbon::parse($row->plus_ancienne)),
            ])
            ->sortByDesc('jours_attente_max')
            ->values();

        return response()->json([
            'success' => true,
            'data'    => [
                'filtre_jours_min'    => $joursMin,
                'total_partenaires'   => $resultats->count(),
                'total_commissions'   => $resultats->sum('nb_commissions'),
                'total_montant'       => round($resultats->sum('montant_theorique_total'), 2),
                'partenaires'         => $resultats,
            ],
        ]);
    }
}