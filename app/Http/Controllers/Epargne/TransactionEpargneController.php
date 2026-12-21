<?php

namespace App\Http\Controllers\Epargne;

use App\Http\Controllers\Controller;
use App\Models\{Epargne\CompteEpargne, Transaction\TransactionEpargne};
use App\Services\Epargne\EpargneService;
use Illuminate\Http\Request;

class TransactionEpargneController extends Controller
{
    public function __construct(protected EpargneService $service) {}

    public function index(Request $r)
    {
        return TransactionEpargne::with(['compte.client','agentDsa.utilisateur','devise','confirmePar'])
            ->when($r->compte_epargne_id, fn($q) => $q->where('compte_epargne_id', $r->compte_epargne_id))
            ->when($r->agent_dsa_id,      fn($q) => $q->where('agent_dsa_id', $r->agent_dsa_id))
            ->when($r->type_operation,    fn($q) => $q->where('type_operation', $r->type_operation))
            ->when($r->statut,            fn($q) => $q->where('statut', $r->statut))
            ->when($r->date_debut,        fn($q) => $q->whereDate('date_operation', '>=', $r->date_debut))
            ->when($r->date_fin,          fn($q) => $q->whereDate('date_operation', '<=', $r->date_fin))
            ->latest('date_operation')
            ->paginate($r->per_page ?? 20);
    }

    public function depot(Request $r, CompteEpargne $compte)
    {
        $data = $r->validate([
            'montant'            => 'required|numeric|min:0.01',
            'mode_paiement'      => 'required|in:CASH,ORANGE_MONEY,AIRTEL_MONEY,M_PESA,BANQUE,AUTRE',
            'reference_paiement' => 'nullable|string|max:100',
            'agent_dsa_id'       => 'nullable|exists:agents_dsa,id',
            'latitude'           => 'required|numeric|between:-90,90',
            'longitude'          => 'required|numeric|between:-180,180',
            'id_local_mobile'    => 'nullable|string|max:100',
        ]);

        $tx = $this->service->deposer($compte, $data, auth()->id());
        return response()->json($tx, 201);
    }

    public function retrait(Request $r, CompteEpargne $compte)
    {
        $data = $r->validate([
            'montant'            => 'required|numeric|min:0.01',
            'mode_paiement'      => 'required|in:CASH,ORANGE_MONEY,AIRTEL_MONEY,M_PESA,BANQUE,AUTRE',
            'reference_paiement' => 'nullable|string|max:100',
            'agent_dsa_id'       => 'nullable|exists:agents_dsa,id',
            'latitude'           => 'required|numeric|between:-90,90',
            'longitude'          => 'required|numeric|between:-180,180',
            'id_local_mobile'    => 'nullable|string|max:100',
        ]);

        $tx = $this->service->retirer($compte, $data, auth()->id());
        return response()->json($tx, 201);
    }

    public function confirmer(TransactionEpargne $transaction)
    {
        $tx = $this->service->confirmer($transaction, auth()->id());
        return response()->json($tx);
    }

    public function rejeter(Request $r, TransactionEpargne $transaction)
    {
        $data = $r->validate(['motif' => 'required|string|max:500']);
        $tx = $this->service->rejeter($transaction, auth()->id(), $data['motif']);
        return response()->json($tx);
    }

    public function show(TransactionEpargne $transaction)
    {
        return $transaction->load(['compte.client','agentDsa.utilisateur','devise','confirmePar']);
    }

    /**
     * Annule une transaction épargne.
     *
     * - INITIEE  → annulable par le créateur OU un superviseur (pas de mouvement de solde).
     * - CONFIRMEE → annulable UNIQUEMENT par un superviseur, dans les 24h, avec contre-passation.
     */
    public function annuler(Request $r, TransactionEpargne $transaction)
    {
        $data = $r->validate([
            'motif' => 'required|string|max:500',
        ]);

        $user = auth()->user();

        // Détection superviseur
        $estSuperviseur = $user->hasAnyRole([
            'SUPERVISEUR',
            'SUPER_ADMIN',
            'ADMIN_SYSTEME',
            'CHEF_AGENCE',
        ]);

        // Le créateur (ou superviseur) peut annuler une INITIEE
        if ($transaction->statut === 'INITIEE'
            && !$estSuperviseur
            && $transaction->confirme_par !== null  // si déjà confirmée par qqn, non
            && !$this->estCreateur($transaction, $user)) {
            return response()->json([
                'success' => false,
                'error'   => 'Vous n\'êtes pas autorisé à annuler cette transaction.',
            ], 403);
        }

        $tx = $this->service->annuler(
            $transaction,
            auth()->id(),
            $data['motif'],
            $estSuperviseur
        );

        return response()->json([
            'success' => true,
            'message' => 'Transaction annulée avec succès.',
            'data'    => $tx,
        ]);
    }

    /**
     * Vérifie si l'utilisateur connecté est l'auteur de la transaction.
     * On considère que le créateur = agent_dsa_id dont l'utilisateur_id = user->id
     */
    protected function estCreateur(TransactionEpargne $tx, $user): bool
    {
        if (!$tx->agent_dsa_id) {
            return false;
        }

        return \App\Models\AgentDsa::where('id', $tx->agent_dsa_id)
            ->where('utilisateur_id', $user->id)
            ->exists();
    }
}