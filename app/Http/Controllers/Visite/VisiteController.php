<?php

namespace App\Http\Controllers\Visite;

use App\Http\Controllers\Controller;
use App\Models\Visite\Visite;
use App\Services\VisiteService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VisiteController extends Controller
{
    public function __construct(protected VisiteService $service) {}

    // ============================================================
    // LISTE
    // ============================================================
    public function index(Request $r)
    {
        return Visite::with(['agent.utilisateur','client','entreprise','tournee'])
            ->when($r->agent_dsa_id, fn($q) => $q->where('agent_dsa_id', $r->agent_dsa_id))
            ->when($r->date,         fn($q) => $q->whereDate('date_visite', $r->date))
            ->when($r->objet,        fn($q) => $q->where('objet', $r->objet))
            ->when($r->resultat,     fn($q) => $q->where('resultat', $r->resultat))
            ->latest('date_visite')
            ->paginate($r->per_page ?? 20);
    }

    // ============================================================
    // CRÉATION D'UNE VISITE
    // ============================================================
    public function store(Request $r)
    {
        $data = $r->validate([
            // --- Acteurs ---
            'agent_dsa_id'              => 'required|exists:agents_dsa,id',
            'tournee_id'                => 'nullable|exists:tournees,id',

            // --- Cible (tout optionnel) ---
            'client_id'                 => 'nullable|exists:clients,id',
            'entreprise_nom_legal'      => 'nullable|string|max:200',
            'entreprise_nom_commercial' => 'nullable|string|max:200',
            'entreprise_secteur'        => 'nullable|string|max:100',
            'contact_nom'               => 'nullable|string|max:150',
            'contact_telephone'         => 'nullable|string|max:30',
            'ville'                     => 'nullable|string|max:100',
            'zone_id'                   => 'nullable|exists:zones,id',

            // --- Localisation (obligatoire) ---
            'latitude'                  => 'required|numeric|between:-90,90',
            'longitude'                 => 'required|numeric|between:-180,180',
            'adresse'                   => 'nullable|string|max:255',

            // --- Contexte métier (obligatoire) ---
            'objet'                     => 'required|in:PROSPECTION,RELANCE,RECLAMATION,LIVRAISON,COLLECTE,AUTRE',
            'resultat'                  => 'required|in:INTERESSE,PAS_INTERESSE,ABSENT,CONTRAT_SIGNE,COMMANDE_PASSEE,A_RELANCER,AUTRE',

            // --- Détails ---
            'heure_debut'               => 'nullable|date',
            'commentaire'               => 'nullable|string',
            'prochaine_action'          => 'nullable|string|max:255',
            'date_prochaine_action'     => 'nullable|date',
            'photo_visite'              => 'nullable|string|max:255',
            'signature_client'          => 'nullable|string|max:255',

            // --- Sync mobile ---
            'id_local_mobile'           => 'nullable|string|max:100',
        ]);

        $visite = $this->service->enregistrer($data, auth()->id());

        return response()->json([
            'success' => true,
            'message' => 'Visite enregistrée avec succès.',
            'data'    => $visite->load(['client','entreprise','agent.utilisateur','tournee']),
        ], 201);
    }

    // ============================================================
    // AFFICHER
    // ============================================================
    public function show(Visite $visite)
    {
        return $visite->load([
            'agent.utilisateur','client','entreprise','tournee','actions.utilisateur',
        ]);
    }

    // ============================================================
    // STATISTIQUES
    // ============================================================
    public function stats(Request $r)
    {
        $r->validate([
            'date_debut'   => 'required|date',
            'date_fin'     => 'required|date|after_or_equal:date_debut',
            'agent_dsa_id' => 'nullable|exists:agents_dsa,id',
            'zone_id'      => 'nullable|exists:zones,id',
        ]);

        $base = Visite::query()
            ->when($r->agent_dsa_id, fn($q) => $q->where('agent_dsa_id', $r->agent_dsa_id))
            ->when($r->zone_id, function ($q) use ($r) {
                $q->whereHas('agent', fn($q2) => $q2->where('zone_id', $r->zone_id));
            })
            ->whereBetween('date_visite', [$r->date_debut, $r->date_fin]);

        $totaux = [
            'total_visites'     => (clone $base)->count(),
            'total_clients'     => (clone $base)->whereNotNull('client_id')->distinct()->count('client_id'),
            'total_entreprises' => (clone $base)->whereNotNull('entreprise_id')->distinct()->count('entreprise_id'),
            'visites_interessees' => (clone $base)
                ->whereIn('resultat', ['INTERESSE','CONTRAT_SIGNE','COMMANDE_PASSEE'])
                ->count(),
            'visites_par_resultat' => (clone $base)
                ->select('resultat', DB::raw('COUNT(*) as total'))
                ->groupBy('resultat')
                ->pluck('total', 'resultat'),
            'visites_par_objet' => (clone $base)
                ->select('objet', DB::raw('COUNT(*) as total'))
                ->groupBy('objet')
                ->pluck('total', 'objet'),
        ];

        $parAgentJour = (clone $base)
            ->select(
                'agent_dsa_id',
                DB::raw('DATE(date_visite) as jour'),
                DB::raw('COUNT(*) as nb_visites'),
                DB::raw('COUNT(DISTINCT client_id) as nb_clients_uniques'),
                DB::raw('COUNT(DISTINCT entreprise_id) as nb_entreprises_uniques'),
                DB::raw("COUNT(DISTINCT CONCAT('C', COALESCE(client_id, '0'), '-E', COALESCE(entreprise_id, '0'))) as nb_entites_uniques")
            )
            ->groupBy('agent_dsa_id', DB::raw('DATE(date_visite)'))
            ->with('agent.utilisateur:id,nom_complet')
            ->orderBy('jour', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'totaux'         => $totaux,
                'par_agent_jour' => $parAgentJour,
            ],
        ]);
    }
}