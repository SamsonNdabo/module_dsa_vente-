<?php

namespace App\Http\Controllers\Epargne;

use App\Http\Controllers\Controller;
use App\Models\Epargne\CompteEpargne;
use App\Services\Epargne\EpargneService;
use Illuminate\Http\Request;

class CompteEpargneController extends Controller
{
    public function __construct(protected EpargneService $service) {}

    public function index(Request $r)
    {
        return CompteEpargne::with(['client', 'produit', 'agentDsa.utilisateur', 'devise', 'partenaire'])
            ->when($r->client_id,     fn($q) => $q->where('client_id', $r->client_id))
            ->when($r->agent_dsa_id,  fn($q) => $q->where('agent_dsa_id', $r->agent_dsa_id))
            ->when($r->succursale_id, fn($q) => $q->where('succursale_id', $r->succursale_id))
            ->when($r->statut,        fn($q) => $q->where('statut', $r->statut))
            ->when($r->produit_epargne_id, fn($q) => $q->where('produit_epargne_id', $r->produit_epargne_id))
            ->latest()
            ->paginate($r->per_page ?? 20);
    }

    public function store(Request $r)
    {
        $data = $r->validate([
            'client_id'          => 'required|exists:clients,id',
            'produit_epargne_id' => 'required|exists:produits_epargne,id',
            'agent_dsa_id'       => 'required|exists:agents_dsa,id',
            'succursale_id'      => 'required|exists:succursales,id',
        ]);

        $compte = $this->service->ouvrirCompte($data, auth()->id());
        return response()->json($compte->load(['client','produit','devise','agentDsa', 'succursale']), 201);
    }

    public function show(CompteEpargne $compte)
    {
        return $compte->load(['client','produit','agentDsa.utilisateur','devise','succursale']);
    }

    public function transactions(CompteEpargne $compte)
    {
        return $compte->transactions()
            ->with(['agentDsa.utilisateur','confirmePar'])
            ->latest('date_operation')
            ->paginate(20);
    }

    public function cloturer(Request $r, CompteEpargne $compte)
    {
        $data = $r->validate([
            'motif' => 'nullable|string|max:500',
        ]);

        $resultat = $this->service->cloturer($compte, auth()->id(), $data['motif'] ?? null);
        return response()->json($resultat);
    }

    /**
     * Consultation légère du solde (pour mobile).
     * Ne renvoie que l'essentiel, pas toutes les relations.
     */
    public function solde(CompteEpargne $compte)
    {
        return response()->json([
            'success' => true,
            'data'    => [
                'numero_compte'        => $compte->numero_compte,
                'solde'                => (float) $compte->solde,
                'solde_bloque'         => (float) $compte->solde_bloque,
                'solde_disponible'     => (float) $compte->solde - (float) $compte->solde_bloque,
                'statut'               => $compte->statut,
                'devise'               => $compte->devise?->code,
                'date_derniere_operation' => $compte->date_derniere_operation,
            ],
        ]);
    }
}