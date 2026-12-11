<?php

namespace App\Http\Controllers\CommissionDsa;

use App\Http\Controllers\Controller;
use App\Models\CommissionDsa\CommissionStarehe;
use App\Services\CommissionDsa\CommissionStareheService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CommissionStareheController extends Controller
{
    public function __construct(protected CommissionStareheService $service) {}

    // ============================================================
    // 1. LISTE PAGINÉE + FILTRES
    // ============================================================

    public function index(Request $r)
    {
        return CommissionStarehe::with([
                'transactionEpargne:id,reference,type_operation,montant,mode_paiement,date_operation',
                'produit:id,code,nom',
                'devise:id,code,symbole',
                'agentDsa.utilisateur:id,nom_complet',
                'validePar:id,nom_complet',
            ])
            ->when($r->transaction_epargne_id, fn($q) => $q->where('transaction_epargne_id', $r->transaction_epargne_id))
            ->when($r->produit_epargne_id,     fn($q) => $q->where('produit_epargne_id', $r->produit_epargne_id))
            ->when($r->agent_dsa_id,           fn($q) => $q->where('agent_dsa_id', $r->agent_dsa_id))
            ->when($r->type_operation,         fn($q) => $q->where('type_operation', $r->type_operation))
            ->when($r->statut,                 fn($q) => $q->where('statut', $r->statut))
            ->when($r->periode,                fn($q) => $q->where('periode', $r->periode))
            ->when($r->date_debut,             fn($q) => $q->whereDate('created_at', '>=', $r->date_debut))
            ->when($r->date_fin,               fn($q) => $q->whereDate('created_at', '<=', $r->date_fin))
            ->orderByDesc('created_at')
            ->paginate($r->per_page ?? 30);
    }

    // ============================================================
    // 2. DÉTAIL
    // ============================================================

    public function show(CommissionStarehe $commissionStarehe)
    {
        return $commissionStarehe->load([
            'transactionEpargne.compte.client',
            'produit',
            'devise',
            'agentDsa.utilisateur',
            'validePar',
            'remunerations',
        ]);
    }

    // ============================================================
    // 3. FILE D'ATTENTE (à recevoir)
    // ============================================================

    public function enAttente(Request $r)
    {
        return CommissionStarehe::with(['produit', 'transactionEpargne', 'agentDsa.utilisateur'])
            ->where('statut', 'CALCULEE')
            ->when($r->periode,            fn($q) => $q->where('periode', $r->periode))
            ->when($r->produit_epargne_id, fn($q) => $q->where('produit_epargne_id', $r->produit_epargne_id))
            ->orderBy('created_at', 'asc')       // plus anciennes d'abord
            ->paginate($r->per_page ?? 50);
    }

    // ============================================================
    // 4. ENREGISTRER LA RÉCEPTION (CALCULEE → RECUE)
    // ============================================================

    public function reception(Request $r, CommissionStarehe $commissionStarehe)
    {
        $data = $r->validate([
            'montant_recu' => 'nullable|numeric|min:0',
            'commentaire'  => 'nullable|string|max:500',
        ]);

        // Si non fourni, on suppose une réception intégrale (sans écart)
        $montantRecu = $data['montant_recu']
            ?? (float) $commissionStarehe->montant_theorique;

        $cs = $this->service->enregistrerReception(
            $commissionStarehe,
            $montantRecu,
            auth()->id(),
            $data['commentaire'] ?? null
        );

        return response()->json($cs);
    }

    // ============================================================
    // 5. ANNULATION (CALCULEE → ANNULEE, pas de mouvement de solde)
    // ============================================================

    public function annuler(Request $r, CommissionStarehe $commissionStarehe)
    {
        $data = $r->validate([
            'commentaire' => 'required|string|max:500',
        ]);

        if ($commissionStarehe->statut !== 'CALCULEE') {
            return response()->json([
                'success' => false,
                'error'   => "Seule une commission CALCULEE peut être annulée (statut actuel : {$commissionStarehe->statut}).",
            ], 422);
        }

        $commissionStarehe->update([
            'statut'      => 'ANNULEE',
            'commentaire' => $data['commentaire'],
        ]);

        // Annuler les rémunérations liées non payées
        \App\Models\RemunerationDsa::where('commission_starehe_id', $commissionStarehe->id)
            ->whereIn('statut', ['CALCULEE', 'VALIDEE'])
            ->update([
                'statut'           => 'ANNULEE',
                'motif_annulation' => 'Commission STAREHE annulée : ' . $data['commentaire'],
            ]);

        return response()->json([
            'success' => true,
            'data'    => $commissionStarehe->fresh(),
        ]);
    }

    // ============================================================
    // 6. STATISTIQUES
    // ============================================================
    
    public function stats(Request $r)
    {
        $base = CommissionStarehe::query()
            ->when($r->periode,            fn($q) => $q->where('periode', $r->periode))
            ->when($r->produit_epargne_id, fn($q) => $q->where('produit_epargne_id', $r->produit_epargne_id))
            ->when($r->date_debut,         fn($q) => $q->whereDate('created_at', '>=', $r->date_debut))
            ->when($r->date_fin,           fn($q) => $q->whereDate('created_at', '<=', $r->date_fin));

        $totaux = (clone $base)
            ->selectRaw("
                COUNT(*)                                                                AS nb_total,
                COALESCE(SUM(montant_theorique), 0)                                     AS montant_theorique_total,
                COALESCE(SUM(CASE WHEN statut = 'RECUE' THEN montant_recu END), 0)      AS montant_recu_total,
                COALESCE(SUM(CASE WHEN statut = 'RECUE' THEN ecart END), 0)             AS ecart_total,
                COALESCE(SUM(CASE WHEN statut = 'CALCULEE' THEN 1 ELSE 0 END), 0)       AS nb_calculee,
                COALESCE(SUM(CASE WHEN statut = 'RECUE'    THEN 1 ELSE 0 END), 0)       AS nb_recue,
                COALESCE(SUM(CASE WHEN statut = 'ANNULEE'  THEN 1 ELSE 0 END), 0)       AS nb_annulee,
                COALESCE(SUM(CASE WHEN statut = 'CALCULEE' THEN montant_theorique END), 0) AS montant_attente
            ")
            ->first();

        $parStatut = (clone $base)
            ->select('statut', DB::raw('COUNT(*) AS nb'), DB::raw('COALESCE(SUM(montant_theorique), 0) AS montant'))
            ->groupBy('statut')
            ->get();

        $parOperation = (clone $base)
            ->select('type_operation', DB::raw('COUNT(*) AS nb'), DB::raw('COALESCE(SUM(montant_theorique), 0) AS montant'))
            ->groupBy('type_operation')
            ->get();

        $parProduit = (clone $base)
            ->join('produits_epargne', 'produits_epargne.id', '=', 'commissions_starehe.produit_epargne_id')
            ->select(
                'produits_epargne.id',
                'produits_epargne.code',
                'produits_epargne.nom',
                DB::raw('COUNT(*) AS nb'),
                DB::raw('COALESCE(SUM(commissions_starehe.montant_theorique), 0) AS montant')
            )
            ->groupBy('produits_epargne.id', 'produits_epargne.code', 'produits_epargne.nom')
            ->orderByDesc('montant')
            ->limit(10)
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'totaux' => [
                    'nb_total'                => (int)   $totaux->nb_total,
                    'montant_theorique_total' => round((float) $totaux->montant_theorique_total, 4),
                    'montant_recu_total'      => round((float) $totaux->montant_recu_total, 4),
                    'ecart_total'             => round((float) $totaux->ecart_total, 4),
                    'montant_en_attente'      => round((float) $totaux->montant_attente, 4),
                    'nb_calculee'             => (int)   $totaux->nb_calculee,
                    'nb_recue'                => (int)   $totaux->nb_recue,
                    'nb_annulee'              => (int)   $totaux->nb_annulee,
                ],
                'par_statut'    => $parStatut,
                'par_operation' => $parOperation,
                'top_produits'  => $parProduit,
            ],
        ]);
    }
}