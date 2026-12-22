<?php

namespace App\Services;

use App\Models\AgentDsa;
use App\Models\Client;
use App\Models\CommandeClient;
use App\Models\CommandeOccurrence;
use App\Models\CommissionDsa\CommissionStarehe;
use App\Models\Campagne\CampagneOperation;
use App\Models\Transaction\TransactionEpargne;
use App\Models\Livraison;
use App\Models\PlainteSuggestion;
use App\Models\Produit;
use App\Models\Utilisateur;
use App\Models\Visite;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardDsaService
{
    /* ═══════════════════════════════════════════════════════════
       KPI AGENT
       ═══════════════════════════════════════════════════════════ */

    public function kpisAgent(int $agentDsaId, Carbon $debut, Carbon $fin): array
    {
        return [
            'clients'      => $this->blocClientsKyc($agentDsaId, $debut, $fin),
            'ventes'       => $this->blocVentes($agentDsaId, $debut, $fin),
            'commandes'    => $this->blocCommandes($agentDsaId, $debut, $fin),
            'livraisons'   => $this->blocLivraisons($agentDsaId, $debut, $fin),
            'epargne'      => $this->blocEpargne($agentDsaId, $debut, $fin),
            'visites'      => $this->blocVisites($agentDsaId, $debut, $fin),
            'plaintes'     => $this->blocPlaintes($agentDsaId, $debut, $fin),
            'commissions'  => $this->blocCommissions($agentDsaId, $debut, $fin),
            'performance'  => $this->blocPerformance($agentDsaId, $debut, $fin),
            'evolution'    => $this->blocEvolution($agentDsaId, $debut, $fin),
            'top_produits' => $this->blocTopProduits($agentDsaId, $debut, $fin),
        ];
    }

    /* ═══════════════════════════════════════════════════════════
       1. CLIENTS / KYC
       ═══════════════════════════════════════════════════════════ */

    public function blocClientsKyc(int $agentId, Carbon $debut, Carbon $fin): array
    {
        $q = Client::where('agent_dsa_id', $agentId)
            ->whereBetween('created_at', [$debut, $fin]);

        $total      = (clone $q)->count();
        $parKyc     = (clone $q)->select('kyc_statut', DB::raw('count(*) as total'))
                                  ->groupBy('kyc_statut')->pluck('total', 'kyc_statut')->toArray();
        $parType    = (clone $q)->select('type_client', DB::raw('count(*) as total'))
                                  ->groupBy('type_client')->pluck('total', 'type_client')->toArray();

        $valides    = (int) ($parKyc['VALIDE'] ?? 0);
        $rejetes    = (int) ($parKyc['REJETE'] ?? 0);
        $soumis     = (int) ($parKyc['SOUMIS'] ?? 0);
        $corriger   = (int) ($parKyc['A_CORRIGER'] ?? 0);

        // Taux de validation KYC
        $tauxValidation = $total > 0 ? round(($valides / $total) * 100, 2) : 0.0;

        return [
            'total_crees'              => $total,
            'par_kyc_statut'           => $parKyc,
            'par_type_client'          => $parType,
            'kyc_valides'              => $valides,
            'kyc_rejetes'              => $rejetes,
            'kyc_en_attente'           => $soumis + $corriger,
            'taux_validation_kyc_pct'  => $tauxValidation,
        ];
    }

    /* ═══════════════════════════════════════════════════════════
       2. VENTES
       ═══════════════════════════════════════════════════════════ */

    public function blocVentes(int $agentId, Carbon $debut, Carbon $fin): array
    {
        $commandeTable = (new CommandeClient)->getTable();
        $produitTable  = (new Produit)->getTable();

        $base = CommandeClient::where('agent_dsa_id', $agentId)
            ->whereBetween('created_at', [$debut, $fin]);

        $ventesConfirmees = (clone $base)
            ->whereIn('statut', ['LIVREE'])
            ->count();

        $brouillons = (clone $base)
            ->where('statut', 'BROUILLON')
            ->count();

        $montantTotal = (float) (clone $base)
            ->where('statut', 'LIVREE')
            ->sum('total');

        $parProduit = DB::table('lignes_commande')
            ->join($commandeTable, 'lignes_commande.commande_id', '=', "{$commandeTable}.id")
            ->join($produitTable, 'lignes_commande.produit_id', '=', "{$produitTable}.id")
            ->where("{$commandeTable}.agent_dsa_id", $agentId)
            ->where("{$commandeTable}.statut", 'LIVREE')
            ->whereBetween("{$commandeTable}.created_at", [$debut, $fin])
            ->select(
                "{$produitTable}.id",
                "{$produitTable}.nom",
                DB::raw('SUM(lignes_commande.quantite) as quantite'),
                DB::raw('SUM(lignes_commande.total) as montant')
            )
            ->groupBy("{$produitTable}.id", "{$produitTable}.nom")
            ->orderByDesc('quantite')
            ->get()
            ->toArray();

        $kpiProduits = $this->kpiProduitsSpecifiques($agentId, $debut, $fin);

        return [
            'ventes_confirmees' => $ventesConfirmees,
            'ventes_brouillon'  => $brouillons,
            'montant_total'     => round($montantTotal, 2),
            'panier_moyen'      => $ventesConfirmees > 0 ? round($montantTotal / $ventesConfirmees, 2) : 0,
            'par_produit'       => $parProduit,
            'kpi_produits'      => $kpiProduits,
        ];
    }

    /**
     * KPI produits demandés dans le cahier des charges :
     * - Kits Orange Energy vendus
     * - SIM activées
     * - Modems vendus
     * - Téléphones vendus
     */
    private function kpiProduitsSpecifiques(int $agentId, Carbon $debut, Carbon $fin): array
    {
        $commandeTable = (new CommandeClient)->getTable();
        $produits = Produit::all(['id', 'nom']);

        $matchKpi = function (string $needle) use ($produits): array {
            return $produits
                ->filter(fn($p) => stripos($p->nom, $needle) !== false
                    || stripos((string) $p->categorie, $needle) !== false)
                ->pluck('id')->all();
        };

        $produitsIds = [
            'kits_orange_energy' => $matchKpi('orange energy'),
            'sim'                => $matchKpi('sim'),
            'modems'             => $matchKpi('modem'),
            'telephones'         => $matchKpi('telephone'),
        ];

        $result = [];
        foreach ($produitsIds as $key => $ids) {
            if (empty($ids)) {
                $result[$key] = ['quantite' => 0, 'montant' => 0.0];
                continue;
            }

            $row = DB::table('lignes_commande')
                ->join($commandeTable, 'lignes_commande.commande_id', '=', "{$commandeTable}.id")
                ->whereIn('lignes_commande.produit_id', $ids)
                ->where("{$commandeTable}.agent_dsa_id", $agentId)
                ->where("{$commandeTable}.statut", 'LIVREE')
                ->whereBetween("{$commandeTable}.created_at", [$debut, $fin])
                ->selectRaw('COALESCE(SUM(lignes_commande.quantite),0) as q, COALESCE(SUM(lignes_commande.total),0) as m')
                ->first();

            $result[$key] = ['quantite' => (int) ($row->q ?? 0), 'montant' => round((float) ($row->m ?? 0), 2)];
        }

        $result['sim_activees'] = $this->simActivees($agentId, $debut, $fin);

        return $result;
    }

    private function simActivees(int $agentId, Carbon $debut, Carbon $fin): array
    {
        // Adapter si vous avez une table dédiée. Exemple générique :
        // on compte les lignes de commandes dont le produit est une SIM et statut LIVREE
        try {
            $row = DB::table('sim_activations')
                ->where('agent_dsa_id', $agentId)
                ->whereBetween('created_at', [$debut, $fin])
                ->where('statut', 'ACTIVEE')
                ->selectRaw('COUNT(*) as q')
                ->first();

            return ['quantite' => (int) ($row->q ?? 0)];
        } catch (\Throwable) {
            return ['quantite' => 0];
        }
    }

    /* ═══════════════════════════════════════════════════════════
       3. COMMANDES
       ═══════════════════════════════════════════════════════════ */

    public function blocCommandes(int $agentId, Carbon $debut, Carbon $fin): array
    {
        $base = CommandeClient::where('agent_dsa_id', $agentId)
            ->whereBetween('created_at', [$debut, $fin]);

        $parStatut = (clone $base)
            ->select('statut', DB::raw('count(*) as total'))
            ->groupBy('statut')
            ->pluck('total', 'statut')
            ->toArray();

        return [
            'total_chaines_commandes' => (clone $base)->count(),
            'par_statut'              => $parStatut,
            'nouvelles'               => (int) ($parStatut['EN_ATTENTE_PAIEMENT'] ?? 0),
            'confirmees'              => (int) ($parStatut['ASSIGNEE'] ?? 0),
            'en_preparation'          => (int) ($parStatut['EN_PREPARATION'] ?? 0),
            'livrees'                 => (int) ($parStatut['LIVREE'] ?? 0),
            'annulees'                => (int) ($parStatut['ANNULEE'] ?? 0),
            'montant_total_commandes' => round((float) (clone $base)->sum('total'), 2),
            'occurrences_dues'        => $this->occurrencesDues($agentId, $debut, $fin),
        ];
    }

    private function occurrencesDues(int $agentId, Carbon $debut, Carbon $fin): int
    {
        return CommandeOccurrence::whereHas('commande', fn($q) => $q->where('agent_dsa_id', $agentId))
            ->whereIn('statut', ['EN_ATTENTE_PAIEMENT', 'ASSIGNEE', 'EN_PREPARATION', 'PRETE'])
            ->whereBetween('date_prevue', [$debut->toDateString(), $fin->toDateString()])
            ->count();
    }

    /* ═══════════════════════════════════════════════════════════
       4. LIVRAISONS
       ═══════════════════════════════════════════════════════════ */

    public function blocLivraisons(int $agentId, Carbon $debut, Carbon $fin): array
    {
        $base = Livraison::whereHas('commande', fn($q) => $q->where('agent_dsa_id', $agentId))
            ->whereBetween('created_at', [$debut, $fin]);

        $parStatut = (clone $base)
            ->select('statut', DB::raw('count(*) as total'))
            ->groupBy('statut')
            ->pluck('total', 'statut')
            ->toArray();

        $livrees = (int) ($parStatut['LIVREE'] ?? 0);
        $enCours = (int) ($parStatut['EN_COURS'] ?? 0);

        // Délai moyen de livraison (date réelle - date estimée)
        $delaiMoyen = (clone $base)
            ->where('statut', 'LIVREE')
            ->whereNotNull('date_livraison_reelle')
            ->whereNotNull('date_livraison_estimee')
            ->selectRaw('AVG(DATEDIFF(date_livraison_reelle, date_livraison_estimee)) as d')
            ->value('d');

        return [
            'total'         => (clone $base)->count(),
            'par_statut'    => $parStatut,
            'livrees'       => $livrees,
            'en_cours'      => $enCours,
            'en_attente'    => (int) ($parStatut['EN_ATTENTE'] ?? 0),
            'delai_moyen_jours' => round((float) ($delaiMoyen ?? 0), 2),
        ];
    }

    /* ═══════════════════════════════════════════════════════════
       5. ÉPARGNE
       ═══════════════════════════════════════════════════════════ */

    public function blocEpargne(int $agentId, Carbon $debut, Carbon $fin): array
    {
        try {
            $base = TransactionEpargne::where('agent_dsa_id', $agentId)
                ->whereBetween('date_operation', [$debut, $fin]);
    
            $depots   = (float) (clone $base)->where('type_operation', 'DEPOT')->where('statut', 'CONFIRMEE')->sum('montant');
            $retraits = (float) (clone $base)->where('type_operation', 'RETRAIT')->where('statut', 'CONFIRMEE')->sum('montant');
    
            return [
                'total_depots'      => round($depots, 2),
                'total_retraits'    => round($retraits, 2),
                'solde_net'         => round($depots - $retraits, 2),
                'nb_depots'         => (clone $base)->where('type_operation', 'DEPOT')->count(),
                'nb_retraits'       => (clone $base)->where('type_operation', 'RETRAIT')->count(),
                'par_mode_paiement' => (clone $base)
                    ->select('mode_paiement', DB::raw('SUM(montant) as m'))
                    ->where('statut', 'CONFIRMEE')
                    ->groupBy('mode_paiement')
                    ->pluck('m', 'mode_paiement')
                    ->toArray(),
            ];
        } catch (\Throwable $e) {
            report($e);
    
            return [
                'total_depots'      => 0,
                'total_retraits'    => 0,
                'solde_net'         => 0,
                'nb_depots'         => 0,
                'nb_retraits'       => 0,
                'par_mode_paiement' => [],
            ];
        }
    }

    /* ═══════════════════════════════════════════════════════════
       6. VISITES
       ═══════════════════════════════════════════════════════════ */

    public function blocVisites(int $agentId, Carbon $debut, Carbon $fin): array
    {
        try {
            $base = Visite::where('agent_dsa_id', $agentId)
                ->whereBetween('date_visite', [$debut, $fin]);

            $total = (clone $base)->count();

            // Taux de conversion visites → commandes
            $visitesClients = (clone $base)->whereNotNull('client_id')->distinct('client_id')->count('client_id');
            $clientsAvecCommande = CommandeClient::where('agent_dsa_id', $agentId)
                ->whereBetween('created_at', [$debut, $fin])
                ->whereIn('statut', ['LIVREE', 'EN_ATTENTE_PAIEMENT', 'ASSIGNEE'])
                ->distinct('client_id')
                ->count('client_id');

            $tauxConversion = $visitesClients > 0
                ? round(min(100, ($clientsAvecCommande / $visitesClients) * 100), 2)
                : 0;

            return [
                'total'             => $total,
                'clients_visites'   => $visitesClients,
                'taux_conversion_pct' => $tauxConversion,
                'par_jour'          => (clone $base)
                    ->selectRaw('DATE(date_visite) as jour, COUNT(*) as total')
                    ->groupBy('jour')->orderBy('jour')
                    ->pluck('total', 'jour')->toArray(),
            ];
        } catch (\Throwable) {
            return ['total' => 0, 'clients_visites' => 0, 'taux_conversion_pct' => 0, 'par_jour' => []];
        }
    }

    /* ═══════════════════════════════════════════════════════════
       7. PLAINTES
       ═══════════════════════════════════════════════════════════ */

    public function blocPlaintes(int $agentId, Carbon $debut, Carbon $fin): array
    {
        try {
            $base = PlainteSuggestion::where('agent_dsa_id', $agentId)
                ->whereBetween('created_at', [$debut, $fin]);

            $total = (clone $base)->count();
            $resolues = (clone $base)->where('statut', 'RESOLUE')->count();

            $delaiMoyen = (clone $base)
                ->where('statut', 'RESOLUE')
                ->whereNotNull('date_resolution')
                ->selectRaw('AVG(DATEDIFF(date_resolution, created_at)) as d')
                ->value('d');

            return [
                'total'             => $total,
                'ouvertes'          => (clone $base)->whereIn('statut', ['NOUVELLE', 'EN_COURS'])->count(),
                'resolues'          => $resolues,
                'rejetees'          => (clone $base)->where('statut', 'REJETEE')->count(),
                'delai_moyen_jours' => round((float) ($delaiMoyen ?? 0), 2),
            ];
        } catch (\Throwable) {
            return ['total' => 0, 'ouvertes' => 0, 'resolues' => 0, 'rejetees' => 0, 'delai_moyen_jours' => 0];
        }
    }

    /* ═══════════════════════════════════════════════════════════
       8. COMMISSIONS
       ═══════════════════════════════════════════════════════════ */

    public function blocCommissions(int $agentId, Carbon $debut, Carbon $fin): array
    {
        $agent = AgentDsa::find($agentId);
        if (!$agent) return [];

        $base = CommissionStarehe::where('agent_dsa_id', $agentId)
            ->whereBetween('created_at', [$debut, $fin]);

        return [
            'total_commission'   => round((float) (clone $base)->sum('montant_theorique'), 2),
            'commission_payee'   => round((float) (clone $base)->where('statut', 'RECUE')->sum('montant_recu'), 2),
            'commission_attente' => round((float) (clone $base)->where('statut', 'CALCULEE')->sum('montant_theorique'), 2),
            'nombre_commissions' => (clone $base)->count(),
            'par_module'         => (clone $base)
                ->select('type_operation', DB::raw('SUM(montant_theorique) as total'))
                ->groupBy('type_operation')
                ->pluck('total', 'type_operation')
                ->toArray(),
        ];
    }
    /* ═══════════════════════════════════════════════════════════
       9. PERFORMANCE / OBJECTIFS
       ═══════════════════════════════════════════════════════════ */

    public function blocPerformance(int $agentId, Carbon $debut, Carbon $fin): array
    {
        $agent = AgentDsa::find($agentId);
        if (!$agent) {
            return [];
        }

        // Opérations comptabilisées dans l'objectif sur la période
        $opsObjectif = CampagneOperation::pourAgent($agentId)
            ->dansObjectif()
            ->sansBonus()
            ->entreDates($debut, $fin);

        $ventesRealisees = (float) (clone $opsObjectif)
            ->duType('VENTE')
            ->sum('montant_operation');

        $clientsRealises = (int) (clone $opsObjectif)
            ->duType('CREATION_CLIENT')
            ->sum('quantite_operation');

        // Fallback sur les tables principales si aucune opération campagne n'est enregistrée
        if ($ventesRealisees <= 0) {
            $ventesRealisees = (float) CommandeClient::where('agent_dsa_id', $agentId)
                ->whereBetween('created_at', [$debut, $fin])
                ->where('statut', 'LIVREE')
                ->sum('total');
        }

        if ($clientsRealises <= 0) {
            $clientsRealises = Client::where('agent_dsa_id', $agentId)
                ->whereBetween('created_at', [$debut, $fin])
                ->count();
        }

        // Cibles : à remplacer par les colonnes exactes de Campagne ou d'un modèle Objectif si existant
        $objectifVentes  = 0.0;
        $objectifClients = 0;

        return [
            'objectif_ventes'           => $objectifVentes,
            'ventes_realisees'          => round($ventesRealisees, 2),
            'taux_atteinte_ventes_pct'  => $objectifVentes > 0
                ? round(min(100, ($ventesRealisees / $objectifVentes) * 100), 2)
                : 0,
            'objectif_clients'          => $objectifClients,
            'clients_realises'          => $clientsRealises,
            'taux_atteinte_clients_pct' => $objectifClients > 0
                ? round(min(100, ($clientsRealises / $objectifClients) * 100), 2)
                : 0,
        ];
    }

    /* ═══════════════════════════════════════════════════════════
       10. ÉVOLUTION (série journalière pour graphiques)
       ═══════════════════════════════════════════════════════════ */

    public function blocEvolution(int $agentId, Carbon $debut, Carbon $fin): array
    {
        // Série journalière : clients, ventes, commandes
        $clients = Client::where('agent_dsa_id', $agentId)
            ->whereBetween('created_at', [$debut, $fin])
            ->selectRaw('DATE(created_at) as jour, COUNT(*) as total')
            ->groupBy('jour')->pluck('total', 'jour')->toArray();

        $ventes = CommandeClient::where('agent_dsa_id', $agentId)
            ->where('statut', 'LIVREE')
            ->whereBetween('created_at', [$debut, $fin])
            ->selectRaw('DATE(created_at) as jour, SUM(total) as montant, COUNT(*) as nb')
            ->groupBy('jour')->get()->keyBy('jour');

        $commandes = CommandeClient::where('agent_dsa_id', $agentId)
            ->whereBetween('created_at', [$debut, $fin])
            ->selectRaw('DATE(created_at) as jour, COUNT(*) as total')
            ->groupBy('jour')->pluck('total', 'jour')->toArray();

        $jours = [];
        $cursor = $debut->copy()->startOfDay();
        $end = $fin->copy()->endOfDay();

        while ($cursor->lte($end)) {
            $d = $cursor->toDateString();
            $jours[] = [
                'date'             => $d,
                'clients_crees'    => (int) ($clients[$d] ?? 0),
                'ventes_montant'   => round((float) ($ventes[$d]->montant ?? 0), 2),
                'ventes_nombre'    => (int) ($ventes[$d]->nb ?? 0),
                'commandes'        => (int) ($commandes[$d] ?? 0),
            ];
            $cursor->addDay();
        }

        return $jours;
    }

    /* ═══════════════════════════════════════════════════════════
       11. TOP PRODUITS
       ═══════════════════════════════════════════════════════════ */

    public function blocTopProduits(int $agentId, Carbon $debut, Carbon $fin): array
    {
        $commandeTable = (new CommandeClient)->getTable();
        $produitTable  = (new Produit)->getTable();

        return DB::table('lignes_commande')
            ->join($commandeTable, 'lignes_commande.commande_id', '=', "{$commandeTable}.id")
            ->join($produitTable, 'lignes_commande.produit_id', '=', "{$produitTable}.id")
            ->where("{$commandeTable}.agent_dsa_id", $agentId)
            ->where("{$commandeTable}.statut", 'LIVREE')
            ->whereBetween("{$commandeTable}.created_at", [$debut, $fin])
            ->select(
                "{$produitTable}.id",
                "{$produitTable}.nom",
                DB::raw('SUM(lignes_commande.quantite) as quantite'),
                DB::raw('SUM(lignes_commande.total) as montant')
            )
            ->groupBy("{$produitTable}.id", "{$produitTable}.nom")
            ->orderByDesc('quantite')
            ->limit(10)
            ->get()
            ->toArray();
    }

    /* ═══════════════════════════════════════════════════════════
       SUPERVISEUR / AGENT RÉSUMÉ
       ═══════════════════════════════════════════════════════════ */

    public function kpisSuperviseur(Utilisateur $superviseur, Carbon $debut, Carbon $fin): array
    {
        $agentsIds = AgentDsa::where('superviseur_id', $superviseur->id)
            ->where('statut', 'ACTIF')
            ->pluck('id')
            ->all();

        if (empty($agentsIds)) {
            return [
                'agents_actifs'    => 0,
                'classement'       => [],
                'totaux_equipe'    => $this->totauxGlobaux([], $debut, $fin),
            ];
        }

        $classement = [];
        foreach ($agentsIds as $agentId) {
            $classement[] = [
                'agent_id'   => $agentId,
                'agent'      => $this->resumeAgent(AgentDsa::find($agentId)),
                'ventes'     => $this->blocVentes($agentId, $debut, $fin),
                'clients'    => $this->blocClientsKyc($agentId, $debut, $fin),
                'commandes'  => $this->blocCommandes($agentId, $debut, $fin),
                'visites'    => $this->blocVisites($agentId, $debut, $fin),
                'commissions'=> $this->blocCommissions($agentId, $debut, $fin),
            ];
        }

        // Tri par montant de ventes décroissant
        usort($classement, fn($a, $b) => $b['ventes']['montant_total'] <=> $a['ventes']['montant_total']);

        return [
            'agents_actifs' => count($agentsIds),
            'totaux_equipe' => $this->totauxGlobaux($agentsIds, $debut, $fin),
            'classement'    => $classement,
        ];
    }

    private function totauxGlobaux(array $agentsIds, Carbon $debut, Carbon $fin): array
    {
        if (empty($agentsIds)) {
            return ['clients' => 0, 'ventes_montant' => 0, 'ventes_nb' => 0,
                    'commandes' => 0, 'commission' => 0];
        }

        return [
            'clients'        => Client::whereIn('agent_dsa_id', $agentsIds)
                                    ->whereBetween('created_at', [$debut, $fin])->count(),
            'ventes_montant' => round((float) CommandeClient::whereIn('agent_dsa_id', $agentsIds)
                                    ->where('statut', 'LIVREE')
                                    ->whereBetween('created_at', [$debut, $fin])->sum('total'), 2),
            'ventes_nb'      => CommandeClient::whereIn('agent_dsa_id', $agentsIds)
                                    ->where('statut', 'LIVREE')
                                    ->whereBetween('created_at', [$debut, $fin])->count(),
            'commandes'      => CommandeClient::whereIn('agent_dsa_id', $agentsIds)
                                    ->whereBetween('created_at', [$debut, $fin])->count(),
            'commission'     => round((float) CommissionStarehe::whereIn('agent_dsa_id', $agentsIds)
                                    ->whereBetween('created_at', [$debut, $fin])->sum('montant_theorique'), 2),
        ];
    }
    public function resumeAgent(?AgentDsa $agent): array
    {
        if (!$agent) return [];
        $agent->loadMissing(['zone', 'superviseur']);

        return [
            'id'          => $agent->id,
            'code'        => $agent->code,
            'nom_complet' => $agent->nomComplet(),
            'telephone'   => $agent->telephone,
            'zone'        => $agent->zone?->nom,
            'superviseur' => $agent->superviseur?->nom_complet,
            'statut'      => $agent->statut?->value ?? $agent->statut,
        ];
    }
}