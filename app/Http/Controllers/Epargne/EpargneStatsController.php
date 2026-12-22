<?php

namespace App\Http\Controllers\Epargne;

use App\Http\Controllers\Controller;
use App\Models\{Epargne\CompteEpargne, Transaction\TransactionEpargne, Epargne\ProduitEpargne};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EpargneStatsController extends Controller
{
    // ============================================================
    // STATS GLOBALES (dashboard superviseur/admin)
    // ============================================================

    public function stats(Request $r)
    {
        $r->validate([
            'date_debut'         => 'required|date',
            'date_fin'           => 'required|date|after_or_equal:date_debut',
            'produit_epargne_id' => 'nullable|exists:produits_epargne,id',
            'agent_dsa_id'       => 'nullable|exists:agents_dsa,id',
            'succursale_id'      => 'nullable|exists:succursales,id',
            'devise_id'          => 'nullable|exists:devise,id',
        ]);

        // ============================================================
        // Base requête — TOUTES les colonnes préfixées
        // ============================================================
        $txBase = TransactionEpargne::query()
            ->whereBetween('transaction_epargne.date_operation', [
                $r->date_debut . ' 00:00:00',
                $r->date_fin   . ' 23:59:59',
            ])
            ->where('transaction_epargne.statut', 'CONFIRMEE')
            ->when($r->agent_dsa_id, fn($q) => $q->where('transaction_epargne.agent_dsa_id', $r->agent_dsa_id))
            ->when($r->devise_id,    fn($q) => $q->where('transaction_epargne.devise_id', $r->devise_id))
            ->when($r->produit_epargne_id, function ($q) use ($r) {
                $q->whereHas('compte', fn($q2) => $q2->where('comptes_epargne.produit_epargne_id', $r->produit_epargne_id));
            })
            ->when($r->succursale_id, function ($q) use ($r) {
                $q->whereHas('compte', fn($q2) => $q2->where('comptes_epargne.succursale_id', $r->succursale_id));
            });

        // ============================================================
        // Totaux globaux
        // ============================================================
        $totalDepots   = (clone $txBase)->where('transaction_epargne.type_operation', 'DEPOT')->sum('transaction_epargne.montant');
        $totalRetraits = (clone $txBase)->where('transaction_epargne.type_operation', 'RETRAIT')->sum('transaction_epargne.montant');
        $nbDepots      = (clone $txBase)->where('transaction_epargne.type_operation', 'DEPOT')->count();
        $nbRetraits    = (clone $txBase)->where('transaction_epargne.type_operation', 'RETRAIT')->count();
        $totalFrais    = (clone $txBase)->sum('transaction_epargne.frais');
        $totalCommissions = (clone $txBase)->sum('transaction_epargne.commission_dsa');

        $totaux = [
            'total_collecte'      => round((float) $totalDepots, 4),
            'total_retraits'      => round((float) $totalRetraits, 4),
            'collecte_nette'      => round((float) $totalDepots - (float) $totalRetraits, 4),
            'nb_depots'           => $nbDepots,
            'nb_retraits'         => $nbRetraits,
            'nb_transactions'     => $nbDepots + $nbRetraits,
            'total_frais'         => round((float) $totalFrais, 4),
            'total_commissions'   => round((float) $totalCommissions, 4),
            'montant_moyen_depot' => $nbDepots > 0   ? round((float) $totalDepots / $nbDepots, 4) : 0,
            'montant_moyen_retrait' => $nbRetraits > 0 ? round((float) $totalRetraits / $nbRetraits, 4) : 0,
        ];

        // ============================================================
        // Répartition par produit (JOIN → tout préfixer)
        // ============================================================
        $parProduit = (clone $txBase)
            ->join('comptes_epargne', 'comptes_epargne.id', '=', 'transaction_epargne.compte_epargne_id')
            ->select(
                'comptes_epargne.produit_epargne_id',
                DB::raw("SUM(CASE WHEN transaction_epargne.type_operation = 'DEPOT'   THEN transaction_epargne.montant ELSE 0 END) as total_depots"),
                DB::raw("SUM(CASE WHEN transaction_epargne.type_operation = 'RETRAIT' THEN transaction_epargne.montant ELSE 0 END) as total_retraits"),
                DB::raw('COUNT(transaction_epargne.id) as nb_operations')
            )
            ->groupBy('comptes_epargne.produit_epargne_id')
            ->get()
            ->map(function ($row) {
                $produit = ProduitEpargne::find($row->produit_epargne_id);
                return [
                    'produit_epargne_id' => $row->produit_epargne_id,
                    'code'               => $produit?->code,
                    'nom'                => $produit?->nom,
                    'type'               => $produit?->type,
                    'total_depots'       => round((float) $row->total_depots, 4),
                    'total_retraits'     => round((float) $row->total_retraits, 4),
                    'nb_operations'      => (int) $row->nb_operations,
                ];
            });

        // ============================================================
        // Par devise
        // ============================================================
        $parDevise = (clone $txBase)
            ->select(
                'transaction_epargne.devise_id',
                DB::raw("SUM(CASE WHEN transaction_epargne.type_operation = 'DEPOT'   THEN transaction_epargne.montant ELSE 0 END) as total_depots"),
                DB::raw("SUM(CASE WHEN transaction_epargne.type_operation = 'RETRAIT' THEN transaction_epargne.montant ELSE 0 END) as total_retraits"),
                DB::raw('COUNT(transaction_epargne.id) as nb_operations')
            )
            ->groupBy('transaction_epargne.devise_id')
            ->with('devise:id,code,nom')
            ->get();

        // ============================================================
        // Top agents DSA
        // ============================================================
        $topAgents = (clone $txBase)
            ->whereNotNull('transaction_epargne.agent_dsa_id')
            ->select(
                'transaction_epargne.agent_dsa_id',
                DB::raw("SUM(CASE WHEN transaction_epargne.type_operation = 'DEPOT' THEN transaction_epargne.montant ELSE 0 END) as total_depots"),
                DB::raw('COUNT(transaction_epargne.id) as nb_operations'),
                DB::raw('SUM(transaction_epargne.commission_dsa) as total_commissions')
            )
            ->groupBy('transaction_epargne.agent_dsa_id')
            ->with('agentDsa.utilisateur:id,nom_complet')
            ->orderByDesc('total_depots')
            ->limit(10)
            ->get();

        // ============================================================
        // Évolution journalière
        // ============================================================
        $evolution = (clone $txBase)
            ->select(
                DB::raw('DATE(transaction_epargne.date_operation) as jour'),
                DB::raw("SUM(CASE WHEN transaction_epargne.type_operation = 'DEPOT'   THEN transaction_epargne.montant ELSE 0 END) as total_depots"),
                DB::raw("SUM(CASE WHEN transaction_epargne.type_operation = 'RETRAIT' THEN transaction_epargne.montant ELSE 0 END) as total_retraits"),
                DB::raw('COUNT(transaction_epargne.id) as nb_operations')
            )
            ->groupBy(DB::raw('DATE(transaction_epargne.date_operation)'))
            ->orderBy('jour')
            ->get();

        // ============================================================
        // Comptes (hors transactions)
        // ============================================================
        $comptesOuverts = CompteEpargne::query()
            ->whereBetween('date_ouverture', [$r->date_debut, $r->date_fin])
            ->when($r->agent_dsa_id,       fn($q) => $q->where('agent_dsa_id', $r->agent_dsa_id))
            ->when($r->succursale_id,      fn($q) => $q->where('succursale_id', $r->succursale_id))
            ->when($r->produit_epargne_id, fn($q) => $q->where('produit_epargne_id', $r->produit_epargne_id))
            ->count();

        $comptesActifs = CompteEpargne::query()
            ->where('statut', 'OUVERT')
            ->when($r->agent_dsa_id,       fn($q) => $q->where('agent_dsa_id', $r->agent_dsa_id))
            ->when($r->succursale_id,      fn($q) => $q->where('succursale_id', $r->succursale_id))
            ->when($r->produit_epargne_id, fn($q) => $q->where('produit_epargne_id', $r->produit_epargne_id))
            ->count();

        $soldeTotal = CompteEpargne::query()
            ->where('statut', 'OUVERT')
            ->when($r->succursale_id,      fn($q) => $q->where('succursale_id', $r->succursale_id))
            ->when($r->produit_epargne_id, fn($q) => $q->where('produit_epargne_id', $r->produit_epargne_id))
            ->sum('solde');

        return response()->json([
            'success' => true,
            'data'    => [
                'periode' => [
                    'date_debut' => $r->date_debut,
                    'date_fin'   => $r->date_fin,
                ],
                'totaux'      => $totaux,
                'comptes'     => [
                    'ouverts_periode'    => $comptesOuverts,
                    'actifs_total'       => $comptesActifs,
                    'solde_portefeuille' => round((float) $soldeTotal, 4),
                ],
                'par_produit' => $parProduit,
                'par_devise'  => $parDevise,
                'top_agents'  => $topAgents,
                'evolution'   => $evolution,
            ],
        ]);
    }

    // ============================================================
    // STATS D'UN AGENT DSA SPÉCIFIQUE (dashboard DSA)
    // ============================================================

    public function statsAgent(Request $r, int $agentDsaId)
    {
        $r->validate([
            'date_debut' => 'required|date',
            'date_fin'   => 'required|date|after_or_equal:date_debut',
        ]);

        $txBase = TransactionEpargne::query()
            ->where('transaction_epargne.agent_dsa_id', $agentDsaId)
            ->whereBetween('transaction_epargne.date_operation', [
                $r->date_debut . ' 00:00:00',
                $r->date_fin   . ' 23:59:59',
            ])
            ->where('transaction_epargne.statut', 'CONFIRMEE');

        $totalDepots   = (clone $txBase)->where('transaction_epargne.type_operation', 'DEPOT')->sum('transaction_epargne.montant');
        $totalRetraits = (clone $txBase)->where('transaction_epargne.type_operation', 'RETRAIT')->sum('transaction_epargne.montant');
        $nbOperations  = (clone $txBase)->count();

        $comptesOuverts = CompteEpargne::where('agent_dsa_id', $agentDsaId)
            ->whereBetween('date_ouverture', [$r->date_debut, $r->date_fin])
            ->count();

        $comptesActifs = CompteEpargne::where('agent_dsa_id', $agentDsaId)
            ->where('statut', 'OUVERT')
            ->count();

        $soldePortefeuille = CompteEpargne::where('agent_dsa_id', $agentDsaId)
            ->where('statut', 'OUVERT')
            ->sum('solde');

        $commissions = (clone $txBase)->sum('transaction_epargne.commission_dsa');

        $evolution = (clone $txBase)
            ->select(
                DB::raw('DATE(transaction_epargne.date_operation) as jour'),
                DB::raw("SUM(CASE WHEN transaction_epargne.type_operation = 'DEPOT'   THEN transaction_epargne.montant ELSE 0 END) as total_depots"),
                DB::raw("SUM(CASE WHEN transaction_epargne.type_operation = 'RETRAIT' THEN transaction_epargne.montant ELSE 0 END) as total_retraits"),
                DB::raw('COUNT(transaction_epargne.id) as nb_operations')
            )
            ->groupBy(DB::raw('DATE(transaction_epargne.date_operation)'))
            ->orderBy('jour')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'agent_dsa_id' => $agentDsaId,
                'periode' => [
                    'date_debut' => $r->date_debut,
                    'date_fin'   => $r->date_fin,
                ],
                'totaux' => [
                    'total_collecte' => round((float) $totalDepots, 4),
                    'total_retraits' => round((float) $totalRetraits, 4),
                    'nb_operations'  => $nbOperations,
                    'commissions'    => round((float) $commissions, 4),
                ],
                'comptes' => [
                    'ouverts_periode'    => $comptesOuverts,
                    'actifs_total'       => $comptesActifs,
                    'solde_portefeuille' => round((float) $soldePortefeuille, 4),
                ],
                'evolution' => $evolution,
            ],
        ]);
    }
}