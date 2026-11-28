<?php

namespace App\Services\DashboardDsa;

use App\Models\{
    AgentDsa, CompteEpargne, TransactionEpargne, Visite,
    Tournee, RemunerationDsa, ObjectifAgent, CommissionPartenaire,
};
use Illuminate\Support\Facades\DB;

class DashboardService
{
    // ============================================================
    // DASHBOARD DSA (agent terrain)
    // ============================================================

    public function dashboardDsa(int $agentDsaId, string $dateDebut, string $dateFin): array
    {
        $agent = AgentDsa::with('utilisateur:id,nom_complet', 'zone:id,nom', 'succursale:id,nom')
            ->findOrFail($agentDsaId);

        $debut = $dateDebut . ' 00:00:00';
        $fin   = $dateFin   . ' 23:59:59';

        // ----- Épargne par devise -----
        $txBase = TransactionEpargne::query()
            ->where('transaction_epargne.agent_dsa_id', $agentDsaId)
            ->whereBetween('transaction_epargne.date_operation', [$debut, $fin])
            ->where('transaction_epargne.statut', 'CONFIRMEE');

        $epargneParDevise = (clone $txBase)
            ->join('devise', 'devise.id', '=', 'transaction_epargne.devise_id')
            ->select(
                'devise.code',
                'devise.symbole',
                DB::raw("COALESCE(SUM(CASE WHEN type_operation = 'DEPOT'   THEN montant ELSE 0 END), 0) AS total_depots"),
                DB::raw("COALESCE(SUM(CASE WHEN type_operation = 'RETRAIT' THEN montant ELSE 0 END), 0) AS total_retraits"),
                DB::raw('COALESCE(SUM(commission_dsa), 0) AS commissions'),
                DB::raw('COUNT(*) AS nb_operations')
            )
            ->groupBy('devise.id', 'devise.code', 'devise.symbole')
            ->get()
            ->map(fn($row) => [
                'devise'          => $row->code,
                'symbole'         => $row->symbole,
                'total_collecte'  => round((float) $row->total_depots, 2),
                'total_retraits'  => round((float) $row->total_retraits, 2),
                'collecte_nette'  => round((float) $row->total_depots - (float) $row->total_retraits, 2),
                'commissions'     => round((float) $row->commissions, 2),
                'nb_operations'   => (int) $row->nb_operations,
            ]);

        // ----- Solde portefeuille par devise -----
        $soldeParDevise = CompteEpargne::where('comptes_epargne.agent_dsa_id', $agentDsaId)
            ->where('comptes_epargne.statut', 'OUVERT')
            ->join('devise', 'devise.id', '=', 'comptes_epargne.devise_id')
            ->select('devise.code', 'devise.symbole', DB::raw('SUM(comptes_epargne.solde) AS solde'))
            ->groupBy('devise.id', 'devise.code', 'devise.symbole')
            ->get()
            ->map(fn($row) => [
                'devise'  => $row->code,
                'symbole' => $row->symbole,
                'solde'   => round((float) $row->solde, 2),
            ]);

        // ----- Visites -----
        $visitesQuery = Visite::where('agent_dsa_id', $agentDsaId)
            ->whereBetween('date_visite', [$dateDebut, $dateFin]);

        $nbVisites       = (clone $visitesQuery)->count();
        $visitesReussies = (clone $visitesQuery)
            ->whereIn('resultat', ['INTERESSE', 'CONTRAT_SIGNE', 'COMMANDE_PASSEE'])
            ->count();
        $tauxConversion  = $nbVisites > 0 ? round(($visitesReussies / $nbVisites) * 100, 2) : 0;

        // ----- Tournées -----
        $tourneesQuery = Tournee::where('agent_dsa_id', $agentDsaId)
            ->whereBetween('date_tournee', [$dateDebut, $dateFin]);

        $nbTournees        = (clone $tourneesQuery)->count();
        $tourneesCloturees = (clone $tourneesQuery)->where('statut', 'CLOTUREE')->count();
        $distanceTotale    = round((float) (clone $tourneesQuery)->sum('distance_parcourue_km'), 2);

        // ----- Comptes -----
        $comptesOuverts = CompteEpargne::where('agent_dsa_id', $agentDsaId)
            ->whereBetween('date_ouverture', [$dateDebut, $dateFin])
            ->count();

        $comptesActifs = CompteEpargne::where('agent_dsa_id', $agentDsaId)
            ->where('statut', 'OUVERT')
            ->count();

        // ----- Rémunérations par devise -----
        $remuQuery = RemunerationDsa::where('remunerations_dsa.agent_dsa_id', $agentDsaId)
            ->whereBetween(DB::raw('DATE(remunerations_dsa.created_at)'), [$dateDebut, $dateFin]);

        $remuParDevise = (clone $remuQuery)
            ->join('devise', 'devise.id', '=', 'remunerations_dsa.devise_id')
            ->select(
                'devise.code',
                'devise.symbole',
                DB::raw('COALESCE(SUM(remunerations_dsa.montant_du), 0) AS total_dues'),
                DB::raw("COALESCE(SUM(CASE WHEN remunerations_dsa.statut = 'PAYEE' THEN remunerations_dsa.montant_paye END), 0) AS total_payees"),
                DB::raw("COALESCE(SUM(CASE WHEN remunerations_dsa.statut IN ('CALCULEE','VALIDEE') THEN remunerations_dsa.montant_du END), 0) AS en_attente")
            )
            ->groupBy('devise.id', 'devise.code', 'devise.symbole')
            ->get()
            ->map(fn($row) => [
                'devise'       => $row->code,
                'symbole'      => $row->symbole,
                'total_dues'   => round((float) $row->total_dues, 2),
                'total_payees' => round((float) $row->total_payees, 2),
                'en_attente'   => round((float) $row->en_attente, 2),
            ]);

        // ----- Objectifs -----
        $objectifs = ObjectifAgent::where('agent_dsa_id', $agentDsaId)
            ->whereIn('statut', ['ACTIF', 'ATTEINT', 'NON_ATTEINT'])
            ->whereDate('date_fin', '>=', now()->toDateString())
            ->get()
            ->map(fn($o) => [
                'id'            => $o->id,
                'type'          => $o->type_indicateur,
                'periode'       => $o->periode_valeur,
                'cible'         => (float) $o->valeur_cible,
                'realise'       => (float) $o->valeur_realisee,
                'taux_atteinte' => (float) $o->valeur_cible > 0
                    ? round(((float) $o->valeur_realisee / (float) $o->valeur_cible) * 100, 2)
                    : 0,
                'unite'         => $o->unite,
                'statut'        => $o->statut,
                'date_fin'      => $o->date_fin?->toDateString(),
            ]);

        // ----- Évolution journalière (par devise) -----
        $evolution = [];
        $cursor    = \Carbon\Carbon::parse($dateDebut);
        $end       = \Carbon\Carbon::parse($dateFin);

        while ($cursor->lessThanOrEqualTo($end)) {
            $jour = $cursor->toDateString();

        $depotsParDevise = TransactionEpargne::query()
            ->where('transaction_epargne.agent_dsa_id', $agentDsaId)
            ->where('transaction_epargne.type_operation', 'DEPOT')
            ->where('transaction_epargne.statut', 'CONFIRMEE')
            ->join('devise', 'devise.id', '=', 'transaction_epargne.devise_id')
            ->select('devise.code', 'devise.symbole', DB::raw('SUM(transaction_epargne.montant) AS total'))
            ->groupBy('devise.id', 'devise.code', 'devise.symbole')
            ->get()
            ->map(fn($r) => [
                'devise'       => $r->code,
                'symbole'      => $r->symbole,
                'total_depots' => round((float) $r->total, 2),
            ]);

            $evolution[] = [
                'jour'         => $jour,
                'par_devise'   => $depotsParDevise,
                'total_visites'=> Visite::where('agent_dsa_id', $agentDsaId)
                                    ->whereDate('date_visite', $jour)
                                    ->count(),
            ];

            $cursor->addDay();
        }

        return [
            'agent' => [
                'id'          => $agent->id,
                'code'        => $agent->code,
                'nom_complet' => $agent->utilisateur?->nom_complet,
                'zone'        => $agent->zone?->nom,
                'succursale'  => $agent->succursale?->nom,
                'statut'      => $agent->statut,
            ],
            'periode' => [
                'date_debut' => $dateDebut,
                'date_fin'   => $dateFin,
            ],
            'epargne' => [
                'par_devise'      => $epargneParDevise,
                'solde_par_devise'=> $soldeParDevise,
                'comptes_ouverts' => $comptesOuverts,
                'comptes_actifs'  => $comptesActifs,
            ],
            'visites' => [
                'nb_visites'      => $nbVisites,
                'nb_reussies'     => $visitesReussies,
                'taux_conversion' => $tauxConversion,
                'details'         => $this->detailVisitesDsa($agentDsaId, $dateDebut, $dateFin),
            ],
            'tournees' => [
                'nb_tournees'     => $nbTournees,
                'nb_cloturees'    => $tourneesCloturees,
                'distance_totale' => $distanceTotale,
            ],
            'remunerations' => [
                'par_devise' => $remuParDevise,
            ],
            'objectifs'   => $objectifs,
            'top_clients' => $this->topClientsDsa($agentDsaId, $debut, $fin),
            'evolution'   => $evolution,
        ];
    }

    // ============================================================
    // DASHBOARD SUPERVISEUR (zone)
    // ============================================================

    public function dashboardSuperviseur(int $superviseurId, string $dateDebut, string $dateFin): array
    {
        $agentsIds = AgentDsa::where('superviseur_id', $superviseurId)->pluck('id');

        if ($agentsIds->isEmpty()) {
            return [
                'superviseur_id' => $superviseurId,
                'nb_agents'      => 0,
                'message'        => 'Aucun agent supervisé.',
            ];
        }

        $debut = $dateDebut . ' 00:00:00';
        $fin   = $dateFin   . ' 23:59:59';

        // ----- Zone par devise -----
        $zoneParDevise = TransactionEpargne::whereIn('transaction_epargne.agent_dsa_id', $agentsIds)
            ->whereBetween('transaction_epargne.date_operation', [$debut, $fin])
            ->where('transaction_epargne.statut', 'CONFIRMEE')
            ->join('devise', 'devise.id', '=', 'transaction_epargne.devise_id')
            ->select(
                'devise.code',
                'devise.symbole',
                DB::raw("COALESCE(SUM(CASE WHEN type_operation = 'DEPOT'   THEN montant ELSE 0 END), 0) AS total_depots"),
                DB::raw("COALESCE(SUM(CASE WHEN type_operation = 'RETRAIT' THEN montant ELSE 0 END), 0) AS total_retraits")
            )
            ->groupBy('devise.id', 'devise.code', 'devise.symbole')
            ->get()
            ->map(fn($row) => [
                'devise'          => $row->code,
                'symbole'         => $row->symbole,
                'total_collecte'  => round((float) $row->total_depots, 2),
                'total_retraits'  => round((float) $row->total_retraits, 2),
                'collecte_nette'  => round((float) $row->total_depots - (float) $row->total_retraits, 2),
            ]);

        // ----- Top agents -----
        $topAgents = TransactionEpargne::whereIn('transaction_epargne.agent_dsa_id', $agentsIds)
            ->whereBetween('transaction_epargne.date_operation', [$debut, $fin])
            ->where('transaction_epargne.statut', 'CONFIRMEE')
            ->where('transaction_epargne.type_operation', 'DEPOT')
            ->join('devise', 'devise.id', '=', 'transaction_epargne.devise_id')
            ->select(
                'transaction_epargne.agent_dsa_id',
                'devise.code',
                'devise.symbole',
                DB::raw('SUM(transaction_epargne.montant) AS total')
            )
            ->groupBy('transaction_epargne.agent_dsa_id', 'devise.id', 'devise.code', 'devise.symbole')
            ->orderByDesc('total')
            ->limit(5)
            ->with('agentDsa.utilisateur:id,nom_complet')
            ->get()
            ->map(fn($row) => [
                'agent_dsa_id' => $row->agent_dsa_id,
                'nom_complet'  => $row->agentDsa?->utilisateur?->nom_complet,
                'devise'       => $row->code,
                'symbole'      => $row->symbole,
                'total'        => round((float) $row->total, 2),
            ]);

        // ----- Agents en tournée (temps réel) -----
        $agentsEnTournee = Tournee::whereIn('agent_dsa_id', $agentsIds)
            ->where('statut', 'EN_COURS')
            ->with('agent.utilisateur:id,nom_complet')
            ->get()
            ->map(fn($t) => [
                'tournee_id'  => $t->id,
                'agent'       => $t->agent?->utilisateur?->nom_complet,
                'date'        => $t->date_tournee?->toDateString(),
                'heure_debut' => $t->heure_debut?->format('H:i'),
                'objectif'    => $t->objectif_visites,
            ]);

        // ----- Alertes -----
        $remuAValider = RemunerationDsa::whereIn('agent_dsa_id', $agentsIds)
            ->where('statut', 'CALCULEE')
            ->count();

        $objectifsNonAtteints = ObjectifAgent::whereIn('agent_dsa_id', $agentsIds)
            ->where('statut', 'NON_ATTEINT')
            ->whereDate('date_fin', '>=', now()->subDays(30)->toDateString())
            ->count();

        return [
            'superviseur_id'     => $superviseurId,
            'nb_agents'          => $agentsIds->count(),
            'periode'            => ['date_debut' => $dateDebut, 'date_fin' => $dateFin],
            'zone'               => ['par_devise' => $zoneParDevise],
            'top_agents'         => $topAgents,
            'agents_en_tournee'  => $agentsEnTournee,
            'agents_performance' => $this->agentsPerformance($agentsIds, $debut, $fin),
            'agents_inactifs'    => $this->agentsInactifs($agentsIds, $dateDebut, $dateFin),
            'alertes' => [
                'remunerations_a_valider' => $remuAValider,
                'objectifs_non_atteints'  => $objectifsNonAtteints,
            ],
        ];
    }

    // ============================================================
    // DASHBOARD PAIE (admin/RH) — 100% par devise
    // ============================================================

    public function dashboardPaie(string $periode): array
    {
        // ============================================================
        // COMPAT mono-devise — requêtes SANS JOIN devise
        // (fonctionnent même si devise_id = NULL)
        // ============================================================

        $parStatutCompat = RemunerationDsa::where('periode', $periode)
            ->select(
                'statut',
                DB::raw('COUNT(*) AS nb'),
                DB::raw('COALESCE(SUM(montant_du), 0) AS montant'),
                DB::raw('SUM(CASE WHEN provisoire = 1 THEN 1 ELSE 0 END) AS dont_provisoires'),
                DB::raw('COALESCE(SUM(CASE WHEN provisoire = 1 THEN montant_du END), 0) AS montant_provisoire'),
                DB::raw('SUM(CASE WHEN provisoire = 0 THEN 1 ELSE 0 END) AS dont_definitives'),
                DB::raw('COALESCE(SUM(CASE WHEN provisoire = 0 THEN montant_du END), 0) AS montant_definitif')
            )
            ->groupBy('statut')
            ->get()
            ->mapWithKeys(fn($row) => [
                $row->statut => [
                    'nb'                 => (int) $row->nb,
                    'montant'            => round((float) $row->montant, 2),
                    'dont_provisoires'   => (int) $row->dont_provisoires,
                    'montant_provisoire' => round((float) $row->montant_provisoire, 2),
                    'dont_definitives'   => (int) $row->dont_definitives,
                    'montant_definitif'  => round((float) $row->montant_definitif, 2),
                ],
            ])
            ->toArray();

        $parAgentCompat = RemunerationDsa::where('periode', $periode)
            ->select(
                'agent_dsa_id',
                DB::raw('COUNT(*) AS nb_remunerations'),
                DB::raw('COALESCE(SUM(montant_du), 0) AS total_du'),
                DB::raw('COALESCE(SUM(montant_paye), 0) AS total_paye')
            )
            ->groupBy('agent_dsa_id')
            ->with('agentDsa.utilisateur:id,nom_complet')
            ->get()
            ->map(fn($row) => [
                'agent_dsa_id'     => $row->agent_dsa_id,
                'nom_complet'      => $row->agentDsa?->utilisateur?->nom_complet,
                'nb_remunerations' => (int) $row->nb_remunerations,
                'total_du'         => round((float) $row->total_du, 2),
                'total_paye'       => round((float) $row->total_paye, 2),
                'reste'            => round((float) $row->total_du - (float) $row->total_paye, 2),
            ])
            ->toArray();

        $compatTotaux = RemunerationDsa::where('periode', $periode)
            ->select(
                DB::raw('COALESCE(SUM(montant_du), 0)   AS montant_du'),
                DB::raw('COALESCE(SUM(montant_paye), 0) AS montant_paye')
            )
            ->first();

        $nbTotal = RemunerationDsa::where('periode', $periode)->count();

        // ============================================================
        // MULTI-DEVISES — LEFT JOIN pour tolérer devise_id NULL
        // ============================================================

        $totauxParDevise = RemunerationDsa::where('periode', $periode)
            ->leftJoin('devise', 'devise.id', '=', 'remunerations_dsa.devise_id')
            ->select(
                'devise.code AS devise_code',
                'devise.symbole AS devise_symbole',
                DB::raw('COUNT(*) AS nb_remunerations'),
                DB::raw('COALESCE(SUM(montant_du), 0)   AS montant_du'),
                DB::raw('COALESCE(SUM(montant_paye), 0) AS montant_paye')
            )
            ->groupBy('devise.id', 'devise.code', 'devise.symbole')
            ->get()
            ->map(fn($row) => [
                'devise'           => $row->devise_code ?? 'INCONNUE',
                'symbole'          => $row->devise_symbole ?? '',
                'nb_remunerations' => (int) $row->nb_remunerations,
                'montant_du'       => round((float) $row->montant_du, 2),
                'montant_paye'     => round((float) $row->montant_paye, 2),
                'reste_a_payer'    => round((float) $row->montant_du - (float) $row->montant_paye, 2),
            ]);

        $parStatutDevise = RemunerationDsa::where('periode', $periode)
            ->leftJoin('devise', 'devise.id', '=', 'remunerations_dsa.devise_id')
            ->select(
                'remunerations_dsa.statut',
                'devise.code AS devise_code',
                'devise.symbole AS devise_symbole',
                DB::raw('COUNT(*) AS nb'),
                DB::raw('COALESCE(SUM(montant_du), 0) AS montant'),
                DB::raw('SUM(CASE WHEN provisoire = 1 THEN 1 ELSE 0 END) AS nb_provisoires'),
                DB::raw('COALESCE(SUM(CASE WHEN provisoire = 1 THEN montant_du END), 0) AS montant_provisoire'),
                DB::raw('SUM(CASE WHEN provisoire = 0 THEN 1 ELSE 0 END) AS nb_definitives'),
                DB::raw('COALESCE(SUM(CASE WHEN provisoire = 0 THEN montant_du END), 0) AS montant_definitif')
            )
            ->groupBy('remunerations_dsa.statut', 'devise.id', 'devise.code', 'devise.symbole')
            ->get()
            ->map(fn($row) => [
                'statut'             => $row->statut,
                'devise'             => $row->devise_code ?? 'INCONNUE',
                'symbole'            => $row->devise_symbole ?? '',
                'nb'                 => (int) $row->nb,
                'montant'            => round((float) $row->montant, 2),
                'dont_provisoires'   => (int) $row->nb_provisoires,
                'montant_provisoire' => round((float) $row->montant_provisoire, 2),
                'dont_definitives'   => (int) $row->nb_definitives,
                'montant_definitif'  => round((float) $row->montant_definitif, 2),
            ]);

        $parAgentDevise = RemunerationDsa::where('periode', $periode)
            ->leftJoin('devise', 'devise.id', '=', 'remunerations_dsa.devise_id')
            ->select(
                'remunerations_dsa.agent_dsa_id',
                'devise.code AS devise_code',
                'devise.symbole AS devise_symbole',
                DB::raw('COUNT(*) AS nb_remunerations'),
                DB::raw('COALESCE(SUM(montant_du), 0)   AS total_du'),
                DB::raw('COALESCE(SUM(montant_paye), 0) AS total_paye')
            )
            ->groupBy('remunerations_dsa.agent_dsa_id', 'devise.id', 'devise.code', 'devise.symbole')
            ->with('agentDsa.utilisateur:id,nom_complet')
            ->get()
            ->map(fn($row) => [
                'agent_dsa_id'     => $row->agent_dsa_id,
                'nom_complet'      => $row->agentDsa?->utilisateur?->nom_complet,
                'devise'           => $row->devise_code ?? 'INCONNUE',
                'symbole'          => $row->devise_symbole ?? '',
                'nb_remunerations' => (int) $row->nb_remunerations,
                'total_du'         => round((float) $row->total_du, 2),
                'total_paye'       => round((float) $row->total_paye, 2),
                'reste'            => round((float) $row->total_du - (float) $row->total_paye, 2),
            ]);

        return [
            'periode' => $periode,
            'totaux'  => [
                'nb_remunerations' => $nbTotal,
                'par_devise'       => $totauxParDevise->toArray(),

                // Compat mono-devise
                'montant_du'    => round((float) $compatTotaux->montant_du, 2),
                'montant_paye'  => round((float) $compatTotaux->montant_paye, 2),
                'reste_a_payer' => round((float) $compatTotaux->montant_du - (float) $compatTotaux->montant_paye, 2),
            ],

            // Legacy (compat)
            'par_statut' => $parStatutCompat,
            'par_agent'  => $parAgentCompat,

            // Nouvelle structure multi-devises
            'par_statut_devise' => $parStatutDevise->toArray(),
            'par_agent_devise'  => $parAgentDevise->toArray(),

            'commissions_en_attente' => $this->commissionsEnAttente($periode),
        ];
    }

    // ============================================================
    // Helpers
    // ============================================================

    protected function topClientsDsa(int $agentDsaId, string $debut, string $fin): array
    {
        return TransactionEpargne::query()
            ->where('transaction_epargne.agent_dsa_id', $agentDsaId)
            ->where('transaction_epargne.type_operation', 'DEPOT')
            ->where('transaction_epargne.statut', 'CONFIRMEE')
            ->whereBetween('transaction_epargne.date_operation', [$debut, $fin])
            ->join('comptes_epargne', 'comptes_epargne.id', '=', 'transaction_epargne.compte_epargne_id')
            ->join('clients', 'clients.id', '=', 'comptes_epargne.client_id')
            ->join('devise', 'devise.id', '=', 'transaction_epargne.devise_id')
            ->select(
                'clients.id',
                'clients.code_client',
                'clients.nom_complet',
                'devise.code',
                'devise.symbole',
                DB::raw('SUM(transaction_epargne.montant) AS total_depots'),
                DB::raw('COUNT(transaction_epargne.id) AS nb_operations')
            )
            ->groupBy('clients.id', 'clients.code_client', 'clients.nom_complet', 'devise.id', 'devise.code', 'devise.symbole')
            ->orderByDesc('total_depots')
            ->limit(10)
            ->get()
            ->map(fn($c) => [
                'client_id'     => $c->id,
                'code_client'   => $c->code_client,
                'nom_complet'   => $c->nom_complet,
                'devise'        => $c->code,
                'symbole'       => $c->symbole,
                'total_depots'  => round((float) $c->total_depots, 2),
                'nb_operations' => (int) $c->nb_operations,
            ])
            ->toArray();
    }

    protected function detailVisitesDsa(int $agentDsaId, string $dateDebut, string $dateFin): array
    {
        $base = Visite::where('agent_dsa_id', $agentDsaId)
            ->whereBetween('date_visite', [$dateDebut, $dateFin]);

        $parObjet = (clone $base)
            ->select('objet', DB::raw('COUNT(*) AS total'))
            ->groupBy('objet')
            ->pluck('total', 'objet')
            ->toArray();

        $parResultat = (clone $base)
            ->select('resultat', DB::raw('COUNT(*) AS total'))
            ->groupBy('resultat')
            ->pluck('total', 'resultat')
            ->toArray();

        return [
            'par_objet'    => $parObjet,
            'par_resultat' => $parResultat,
        ];
    }

    protected function agentsPerformance($agentsIds, string $debut, string $fin): array
    {
        return TransactionEpargne::query()
            ->whereIn('transaction_epargne.agent_dsa_id', $agentsIds)
            ->where('transaction_epargne.type_operation', 'DEPOT')
            ->where('transaction_epargne.statut', 'CONFIRMEE')
            ->whereBetween('transaction_epargne.date_operation', [$debut, $fin])
            ->join('devise', 'devise.id', '=', 'transaction_epargne.devise_id')
            ->select(
                'transaction_epargne.agent_dsa_id',
                'devise.code',
                'devise.symbole',
                DB::raw('SUM(transaction_epargne.montant) AS total_depots'),
                DB::raw('COUNT(transaction_epargne.id) AS nb_operations'),
                DB::raw('COALESCE(SUM(transaction_epargne.commission_dsa), 0) AS total_commissions')
            )
            ->groupBy('transaction_epargne.agent_dsa_id', 'devise.id', 'devise.code', 'devise.symbole')
            ->with('agentDsa.utilisateur:id,nom_complet')
            ->get()
            ->map(fn($row) => [
                'agent_dsa_id'      => $row->agent_dsa_id,
                'nom_complet'       => $row->agentDsa?->utilisateur?->nom_complet,
                'devise'            => $row->code,
                'symbole'           => $row->symbole,
                'total_depots'      => round((float) $row->total_depots, 2),
                'nb_operations'     => (int) $row->nb_operations,
                'total_commissions' => round((float) $row->total_commissions, 2),
            ])
            ->toArray();
    }

    protected function agentsInactifs($agentsIds, string $debut, string $fin): array
    {
        $agentsAvecActivite = TransactionEpargne::whereIn('agent_dsa_id', $agentsIds)
            ->where('statut', 'CONFIRMEE')
            ->whereBetween('date_operation', [$debut, $fin])
            ->distinct()
            ->pluck('agent_dsa_id')
            ->toArray();

        return AgentDsa::whereIn('id', $agentsIds)
            ->whereNotIn('id', $agentsAvecActivite)
            ->with('utilisateur:id,nom_complet')
            ->get()
            ->map(fn($a) => [
                'agent_dsa_id' => $a->id,
                'nom_complet'  => $a->utilisateur?->nom_complet,
                'code'         => $a->code,
                'statut'       => $a->statut,
            ])
            ->toArray();
    }

    protected function commissionsEnAttente(string $periode): array
    {
        // Agrégats par (partenaire, devise)
        $parCouple = CommissionPartenaire::query()
            ->where('commissions_partenaires.periode', $periode)
            ->whereIn('commissions_partenaires.statut', ['CALCULEE', 'CONFIRMEE'])
            ->join('devise', 'devise.id', '=', 'commissions_partenaires.devise_id')
            ->select(
                'commissions_partenaires.partenaire_id',
                'devise.code AS devise_code',
                'devise.symbole AS devise_symbole',
                DB::raw('COUNT(*) AS nb_commissions'),
                DB::raw('COALESCE(SUM(commissions_partenaires.montant_theorique), 0) AS montant_theorique'),
                DB::raw('MIN(commissions_partenaires.created_at) AS plus_ancienne')
            )
            ->groupBy(
                'commissions_partenaires.partenaire_id',
                'devise.id',
                'devise.code',
                'devise.symbole'
            )
            ->get();

        $partenaires = \App\Models\Partenaire::whereIn(
                'id',
                $parCouple->pluck('partenaire_id')->unique()
            )
            ->select('id', 'code', 'nom')
            ->get()
            ->keyBy('id');

        // Regrouper par partenaire (compat ancienne structure) + détail devises
        return $parCouple
            ->groupBy('partenaire_id')
            ->map(function ($rows, $partenaireId) use ($partenaires) {
                $plusAncienne = $rows->min('plus_ancienne');

                return [
                    'partenaire_id'     => $partenaireId,
                    'partenaire'        => $partenaires[$partenaireId]->nom ?? null,

                    // ⚠️ Champs compat mono-devise (somme sur devises)
                    //    Corrects uniquement si toutes les commissions du
                    //    partenaire sont dans la même devise.
                    //    Pour un rapport exact, utiliser `devises`.
                    'nb_commissions'    => $rows->sum('nb_commissions'),
                    'montant_theorique' => round($rows->sum('montant_theorique'), 2),
                    'plus_ancienne'     => $plusAncienne,
                    'jours_attente'     => $plusAncienne
                        ? now()->diffInDays(\Carbon\Carbon::parse($plusAncienne))
                        : 0,

                    //  Détail exact par devise
                    'devises' => $rows->map(fn($r) => [
                        'devise'            => $r->devise_code,
                        'symbole'           => $r->devise_symbole,
                        'nb_commissions'    => (int) $r->nb_commissions,
                        'montant_theorique' => round((float) $r->montant_theorique, 2),
                        'plus_ancienne'     => $r->plus_ancienne,
                    ])->values()->all(),
                ];
            })
            ->values()
            ->toArray();
    }
}