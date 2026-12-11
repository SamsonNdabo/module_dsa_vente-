<?php

namespace App\Http\Controllers\CommissionDsa;

use App\Models\CommissionDsa\{
    CommissionPartenaire, CommissionStarehe
};
use App\Models\AgentDsa\RemunerationDsa;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CommissionConsolideeController extends Controller
{
    // ============================================================
    // LISTE CONSOLIDÉE
    // ============================================================

    public function index(Request $r)
    {
        $r->validate(['periode' => 'required|string|size:7']);

        // ----- Commissions partenaires -----
        $partenaires = CommissionPartenaire::where('periode', $r->periode)
            ->with(['partenaire:id,code,nom', 'produit:id,code,nom', 'devise:id,code,symbole'])
            ->get()
            ->map(fn($cp) => [
                'type'              => 'PARTENAIRE',
                'id'                => $cp->id,
                'partenaire'        => $cp->partenaire?->nom,
                'produit'           => $cp->produit?->nom,
                'type_operation'    => $cp->type_operation,
                'devise'            => $cp->devise?->code,
                'symbole'           => $cp->devise?->symbole,
                'montant_theorique' => (float) $cp->montant_theorique,
                'montant_recu'      => (float) $cp->montant_recu,
                'ecart'             => (float) $cp->ecart,
                'statut'            => $cp->statut,
                'periode'           => $cp->periode,
            ]);

        // ----- Commissions STAREHE -----
        $starehe = CommissionStarehe::where('periode', $r->periode)
            ->with(['produit:id,code,nom', 'devise:id,code,symbole'])
            ->get()
            ->map(fn($cs) => [
                'type'              => 'STAREHE',
                'id'                => $cs->id,
                'partenaire'        => null,
                'produit'           => $cs->produit?->nom,
                'type_operation'    => $cs->type_operation,
                'devise'            => $cs->devise?->code,
                'symbole'           => $cs->devise?->symbole,
                'montant_theorique' => (float) $cs->montant_theorique,
                'montant_recu'      => (float) $cs->montant_recu,
                'ecart'             => (float) $cs->ecart,
                'statut'            => $cs->statut,
                'periode'           => $cs->periode,
            ]);

        // ----- Rémunérations agents -----
        $remunerations = RemunerationDsa::where('periode', $r->periode)
            ->with(['agentDsa.utilisateur:id,nom_complet', 'devise:id,code,symbole'])
            ->get()
            ->map(fn($rd) => [
                'type'              => 'AGENT_DSA',
                'id'                => $rd->id,
                'agent'             => $rd->agentDsa?->utilisateur?->nom_complet,
                'type_operation'    => $rd->type_operation,
                'devise'            => $rd->devise?->code,
                'symbole'           => $rd->devise?->symbole,
                'montant_du'        => (float) $rd->montant_du,
                'montant_paye'      => (float) $rd->montant_paye,
                'provisoire'        => $rd->provisoire,
                'statut'            => $rd->statut,
                'periode'           => $rd->periode,
            ]);

        // ----- Totaux par devise -----
        $totauxParDevise = fn($collection, array $champs) =>
            $collection->groupBy('devise')->map(function ($groupe, $devise) use ($champs) {
                $row = [
                    'devise'  => $devise,
                    'symbole' => $groupe->first()['symbole'],
                    'nb'      => $groupe->count(),
                ];
                foreach ($champs as $champ) {
                    $row[$champ] = round((float) $groupe->sum($champ), 2);
                }
                return $row;
            })->values();

        $totaux = [
            'commissions_partenaires' => [
                'par_devise' => $totauxParDevise(
                    $partenaires,
                    ['montant_theorique', 'montant_recu', 'ecart']
                ),
            ],
            'commissions_starehe' => [
                'par_devise' => $totauxParDevise(
                    $starehe,
                    ['montant_theorique', 'montant_recu']
                ),
            ],
            'remunerations_agents' => [
                'par_devise' => $totauxParDevise(
                    $remunerations,
                    ['montant_du', 'montant_paye']
                ),
            ],
        ];

        // ----- Bilan par devise -----
        $bilanParDevise = collect()
            ->merge($partenaires->pluck('devise'))
            ->merge($starehe->pluck('devise'))
            ->merge($remunerations->pluck('devise'))
            ->filter()
            ->unique()
            ->values()
            ->map(function ($devise) use ($partenaires, $starehe, $remunerations) {
                $cpRecu = (float) $partenaires
                    ->where('devise', $devise)
                    ->sum('montant_recu');
                $csRecu = (float) $starehe
                    ->where('devise', $devise)
                    ->sum('montant_recu');
                $paye   = (float) $remunerations
                    ->where('devise', $devise)
                    ->sum('montant_paye');

                $recu = $cpRecu + $csRecu;

                return [
                    'devise'      => $devise,
                    'symbole'     => optional(
                        $partenaires->firstWhere('devise', $devise)
                        ?? $starehe->firstWhere('devise', $devise)
                        ?? $remunerations->firstWhere('devise', $devise)
                    )['symbole'],
                    'recu_total'  => round($recu, 2),
                    'paye_total'  => round($paye, 2),
                    'net_starehe' => round($recu - $paye, 2),
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'data'    => [
                'periode' => $r->periode,
                'totaux'  => $totaux,
                'bilan'   => [
                    'par_devise' => $bilanParDevise,
                ],
                'details' => [
                    'partenaires'   => $partenaires,
                    'starehe'       => $starehe,
                    'remunerations' => $remunerations,
                ],
            ],
        ]);
    }

    // ============================================================
    // BILAN SIMPLIFIÉ (dashboard)
    // ============================================================

    public function bilan(Request $r)
    {
        $r->validate(['periode' => 'required|string|size:7']);

        // Commissions partenaires par devise
        $cpParDevise = CommissionPartenaire::where('periode', $r->periode)
            ->join('devise', 'devise.id', '=', 'commissions_partenaires.devise_id')
            ->select('devise.code', 'devise.symbole', DB::raw('SUM(montant_recu) AS recu'))
            ->groupBy('devise.id', 'devise.code', 'devise.symbole')
            ->get()
            ->keyBy('code');

        // Commissions STAREHE par devise
        $csParDevise = CommissionStarehe::where('periode', $r->periode)
            ->join('devise', 'devise.id', '=', 'commissions_starehe.devise_id')
            ->select('devise.code', 'devise.symbole', DB::raw('SUM(montant_recu) AS recu'))
            ->groupBy('devise.id', 'devise.code', 'devise.symbole')
            ->get()
            ->keyBy('code');

        // Rémunérations payées par devise
        $remuParDevise = RemunerationDsa::where('periode', $r->periode)
            ->join('devise', 'devise.id', '=', 'remunerations_dsa.devise_id')
            ->select('devise.code', 'devise.symbole', DB::raw('SUM(montant_paye) AS paye'))
            ->groupBy('devise.id', 'devise.code', 'devise.symbole')
            ->get()
            ->keyBy('code');

        // Union des devises présentes
        $devises = collect()
            ->merge($cpParDevise->keys())
            ->merge($csParDevise->keys())
            ->merge($remuParDevise->keys())
            ->unique()
            ->values();

        $parDevise = $devises->map(function ($code) use ($cpParDevise, $csParDevise, $remuParDevise) {
            $cpRecu   = (float) ($cpParDevise[$code]->recu ?? 0);
            $csRecu   = (float) ($csParDevise[$code]->recu ?? 0);
            $paye     = (float) ($remuParDevise[$code]->paye ?? 0);
            $symbole  = $cpParDevise[$code]->symbole
                     ?? $csParDevise[$code]->symbole
                     ?? $remuParDevise[$code]->symbole
                     ?? null;
            $recu = $cpRecu + $csRecu;

            return [
                'devise'      => $code,
                'symbole'     => $symbole,
                'recu_total'  => round($recu, 2),
                'paye_total'  => round($paye, 2),
                'net_starehe' => round($recu - $paye, 2),
                'detail_recu' => [
                    'partenaires' => round($cpRecu, 2),
                    'starehe'     => round($csRecu, 2),
                ],
                'detail_paye' => [
                    'remunerations' => round($paye, 2),
                ],
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data'    => [
                'periode'    => $r->periode,
                'par_devise' => $parDevise,
            ],
        ]);
    }
}