<?php

namespace App\Http\Controllers\AgentDsa;

use App\Http\Controllers\Controller;
use App\Models\AgentDsa\RemunerationDsa;
use App\Services\Agent\RemunerationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RemunerationDsaController extends Controller
{
    public function __construct(protected RemunerationService $service) {}

    public function index(Request $r)
    {
        $remuneration = RemunerationDsa::with(['agentDsa.utilisateur:id,nom_complet','partenaire:id,code,nom','produit:id,code,nom'])
            ->when($r->agent_dsa_id,            fn($q) => $q->where('agent_dsa_id', $r->agent_dsa_id))
            ->when($r->periode,                 fn($q) => $q->where('periode', $r->periode))
            ->when($r->statut,                  fn($q) => $q->where('statut', $r->statut))
            ->when($r->partenaire_id,           fn($q) => $q->where('partenaire_id', $r->partenaire_id))
            ->when($r->type_operation,          fn($q) => $q->where('type_operation', $r->type_operation))
            ->when($r->transaction_epargne_id,  fn($q) => $q->where('transaction_epargne_id', $r->transaction_epargne_id))
            ->when($r->commission_id,           fn($q) => $q->where('commission_id', $r->commission_id))
            ->orderByDesc('created_at')
            ->paginate($r->per_page ?? 30);
        
        return $remuneration;
    }

    public function show(RemunerationDsa $remuneration)
    {
        return $remuneration->load([
            'agentDsa.utilisateur',
            'commissionStarehe',
            'commissionPartenaire',
            'transactionEpargne',
            'partenaire',
            'produit',
            'validePar',
            'payePar',
        ]);
    }

    public function valider(RemunerationDsa $remuneration)
    {
        return response()->json($this->service->valider($remuneration, auth()->id()));
    }

    public function payer(Request $r, RemunerationDsa $remuneration)
    {
        $data = $r->validate(['montant_paye' => 'nullable|numeric|min:0']);
        return response()->json($this->service->payer($remuneration, auth()->id(), $data['montant_paye'] ?? null));
    }

    public function annuler(Request $r, RemunerationDsa $remuneration)
    {
        $data = $r->validate(['motif' => 'required|string|max:500']);
        return response()->json($this->service->annuler($remuneration, auth()->id(), $data['motif']));
    }

    public function payerMasse(Request $r)
    {
        $data = $r->validate([
            'agent_dsa_id' => 'required|exists:agents_dsa,id',
            'periode'      => 'required|string|size:7',
            'devise_id'     => 'required|exists:devise,id',
        ]);
        return response()->json($this->service->payerMasse((int) $data['agent_dsa_id'], $data['periode'], (int) $data['devise_id'], auth()->id()));
    }


    /** Résumé d'un agent sur une période (dashboard) */
    public function resume(Request $r)
    {
        $data = $r->validate([
            'agent_dsa_id' => ['required', 'integer', 'exists:agents_dsa,id'],
            'periode'      => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]);

        $parDevise = RemunerationDsa::query()
            ->where('remunerations_dsa.agent_dsa_id', $data['agent_dsa_id'])
            ->where('remunerations_dsa.periode', $data['periode'])
            ->join('devise', 'devise.id', '=', 'remunerations_dsa.devise_id')
            ->select([
                'devise.id AS devise_id',
                'devise.code',
                'devise.symbole',
                DB::raw('COUNT(*) AS nb_remunerations'),
                DB::raw('SUM(remunerations_dsa.montant_du)   AS montant_du'),
                DB::raw('SUM(remunerations_dsa.montant_paye) AS montant_paye'),
                DB::raw("SUM(CASE
                            WHEN remunerations_dsa.provisoire = 1
                            AND remunerations_dsa.statut IN ('CALCULEE','VALIDEE')
                            THEN 1 ELSE 0 END) AS nb_provisoires"),
            ])
            ->groupBy('devise.id', 'devise.code', 'devise.symbole')
            ->orderBy('devise.code')
            ->get()
            ->map(fn ($row) => [
                'devise_id'        => (int) $row->devise_id,
                'devise'           => $row->code,
                'symbole'          => $row->symbole,
                'nb_remunerations' => (int) $row->nb_remunerations,
                'nb_provisoires'   => (int) $row->nb_provisoires,
                'montant_du'       => round((float) $row->montant_du, 2),
                'montant_paye'     => round((float) $row->montant_paye, 2),
                'reste_a_payer'    => round((float) $row->montant_du - (float) $row->montant_paye, 2),
            ]);

        return response()->json([
            'success' => true,
            'data'    => [
                'agent_dsa_id' => (int) $data['agent_dsa_id'],
                'periode'      => $data['periode'],
                'par_devise'   => $parDevise,
            ],
        ]);
    }
}