<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\PlainteSuggestion\PlainteController;
use App\Http\Controllers\PlainteSuggestion\PlainteHistoriqueController;
use App\Http\Controllers\PlainteSuggestion\PlaintePieceJointeController;
use App\Http\Controllers\PlainteSuggestion\SuggestionController;
use App\Http\Controllers\PlainteSuggestion\SuggestionHistoriqueController;
use App\Http\Controllers\PlainteSuggestion\SuggestionPieceJointeController;
use App\Http\Controllers\Utilisateur\UtilisateurController;

use App\Http\Controllers\Partenaire\PartenaireController;
use App\Http\Controllers\Campagne\CampagneController;
use App\Http\Controllers\Zone\ZoneController;
use App\Http\Controllers\Produit\ProduitController;
use App\Http\Controllers\Epargne\ProduitEpargneController;

use App\Http\Controllers\Devise\DeviseController;
use App\Http\Controllers\Dsa\RegleKycPartenaireController;
use App\Http\Controllers\Dsa\ClientDsaController;
use App\Http\Controllers\Dsa\AgentAffectationController;
use App\Http\Controllers\Dsa\ConsentementController;
use App\Http\Controllers\Dsa\KycController;
use App\Http\Controllers\Dsa\DemandeController;
use App\Http\Controllers\Dsa\SouscriptionController;
use App\Http\Controllers\Dsa\ActivationSimController;
use App\Http\Controllers\Succursale\SuccursaleController;
use App\Http\Controllers\Dsa\AgentDsaController;

use App\Http\Controllers\AgentDsa\{AffectationAgentController, ObjectifAgentController, RemunerationDsaController};
use App\Http\Controllers\CommissionDsa\{CommissionPartenaireController, CommissionStareheController, CommissionConsolideeController, RegleCommissionController};
use App\Http\Controllers\DashboardDsa\DashboardController;
use App\Http\Controllers\Epargne\{CompteEpargneController, TransactionEpargneController, EpargneStatsController, ParametreEpargneController};
use App\Http\Controllers\Tournee\TourneeController;
use App\Http\Controllers\Visite\VisiteController;
use App\Http\Controllers\Dsa\CommandeDsaController;
use App\Http\Controllers\Dsa\LivraisonDsaController;
use App\Http\Controllers\SeuilTransactionnelController;
use App\Http\Controllers\Dsa\ImportClientDsaController;

// ============================================================
// ROUTE DE TEST
// ============================================================
Route::get('/', function () {
    return response()->json(['message' => 'API is working!']);
});

// ============================================================
// ROUTES PUBLIQUES - AUTH
// ============================================================
Route::prefix('auth')->group(function () {
    Route::post('login',              [AuthController::class, 'login'])->name('login');
    Route::post('login/mobile', [AuthController::class, 'loginMobile']);
    Route::post('forgot-password',    [AuthController::class, 'forgotPassword']);
    Route::post('reset-password',     [AuthController::class, 'resetPassword']);
    Route::post('verify-reset-token', [AuthController::class, 'verifyResetToken']);
    Route::post('request-email-code', [AuthController::class, 'requestEmail2faCode']);
    Route::post('verify-email-code',  [AuthController::class, 'verifyEmail2faCode']);
});

// ============================================================
// ROUTES PROTEGEES - AUTH UNIQUEMENT
// ============================================================
Route::prefix('auth')->group(function () {
    Route::middleware('throttle:login')->group(function () {
        Route::post('login', [AuthController::class, 'login'])->name('login');
        Route::post('login/mobile', [AuthController::class, 'loginMobile']);
    });
    Route::middleware('throttle:2fa')->group(function () {
        Route::post('request-email-code', [AuthController::class, 'requestEmail2faCode']);
        Route::post('verify-email-code', [AuthController::class, 'verifyEmail2faCode']);
        Route::post('verify-email-code/mobile', [AuthController::class, 'verifyMobileEmail2faCode']);
    });
    Route::middleware('throttle:password')->group(function () {
        Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
        Route::post('reset-password', [AuthController::class, 'resetPassword']);
        Route::post('verify-reset-token', [AuthController::class, 'verifyResetToken']);
    });
    Route::post('refresh', [AuthController::class, 'refreshToken'])->middleware('throttle:refresh');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('logout-all', [AuthController::class, 'logoutAll']);
        Route::get('me', [AuthController::class, 'me']);
        Route::get('2fa-email-status', [AuthController::class, 'getEmail2faStatus']);
        Route::middleware('throttle:sensitive')->group(function () {
            Route::post('change-password', [AuthController::class, 'changePassword']);
            Route::post('enable-email-2fa', [AuthController::class, 'enableEmail2fa']);
            Route::post('disable-email-2fa', [AuthController::class, 'disableEmail2fa']);
        });
    });
});
// // routes/api.php
// Route::middleware(['auth:sanctum'])->prefix('dsa/dashboard')->group(function () {
//     // Agent connecté : ses propres données
//     Route::get('/', [DashboardController::class, 'monDashboard']);

//     // Superviseur connecté : son équipe
//     Route::get('/superviseur', [DashboardController::class, 'monSuperviseur']);

//     // Consultation ciblée d'un agent (superviseur/admin)
//     Route::get('/agent/{agentDsaId}', [DashboardController::class, 'agent'])
//         ->whereNumber('agentDsaId');
// });

// ============================================================
// TOUTES LES AUTRES ROUTES PROTÉGÉES
// ============================================================
Route::middleware('auth:sanctum')->group(function () {

    // ---------- DASHBOARD ----------
    Route::prefix('dashboard')->group(function () {
        // Agent connecté : ses propres données
    Route::get('/', [DashboardController::class, 'monDashboard']);
    // Superviseur connecté : son équipe
    Route::get('/superviseur', [DashboardController::class, 'monSuperviseur']);
    // Consultation ciblée d'un agent (superviseur/admin)
    Route::get('/agent/{agentDsaId}', [DashboardController::class, 'agent'])
        ->whereNumber('agentDsaId');
        Route::get('/dsa/{agentDsaId}',            [DashboardController::class, 'dsa']);
        Route::get('/superviseur/{superviseurId}', [DashboardController::class, 'superviseur']);
        Route::get('/paie',                        [DashboardController::class, 'paie'])
            ->middleware('role:SUPER_ADMIN,ADMIN_SYSTEME,CHEF_AGENCE');
    });

    Route::get('/dashboard/superviseurs', function () {
        $codesSuperviseurs = ['SUPER_ADMIN', 'ADMIN_SYSTEME', 'SUPERVISEUR', 'CHEF_AGENCE'];

        $utilisateurs = \App\Models\Utilisateur::query()
            ->whereHas('role', fn($q) => $q->whereIn('code', $codesSuperviseurs))
            ->where('statut', 'ACTIF')
            ->get(['id', 'nom_complet', 'email']);

        $data = $utilisateurs->map(function ($u) {
            $nbAgents = \App\Models\AgentDsa::where('superviseur_id', $u->id)->count();
            return [
                'id'          => $u->id,
                'nom_complet' => $u->nom_complet ?? $u->email ?? "Utilisateur #{$u->id}",
                'nb_agents'   => $nbAgents,
            ];
        })->values();

        return response()->json(['success' => true, 'data' => $data]);
    });

    // ---------- DEVISES ----------
    Route::get('/devise', [DeviseController::class, 'index']);

    // ---------- ZONES (lecture seule) ----------
    Route::get('zones/actives', fn() => \App\Models\Zone::where('actif', true)->get());

    // ---------- ÉPARGNE : PRODUITS ----------
    Route::prefix('epargne/produits')->group(function () {
        Route::get('/',                    [ProduitEpargneController::class, 'index']);
        Route::get('/{produit}',           [ProduitEpargneController::class, 'show']);

        Route::middleware('role:SUPER_ADMIN,ADMIN_SYSTEME,CHEF_AGENCE')->group(function () {
            Route::post('/',                    [ProduitEpargneController::class, 'store']);
            Route::put('/{produit}',            [ProduitEpargneController::class, 'update']);
            Route::patch('/{produit}',          [ProduitEpargneController::class, 'update']);
            Route::delete('/{produit}',         [ProduitEpargneController::class, 'destroy']);
            Route::post('/{produit}/reactiver', [ProduitEpargneController::class, 'reactiver']);
        });
    });

    // ---------- ÉPARGNE : COMPTES ----------
    Route::prefix('epargne/comptes')->group(function () {
        Route::get('/',                     [CompteEpargneController::class, 'index']);
        Route::post('/',                    [CompteEpargneController::class, 'store']);
        Route::get('/{compte}/solde',       [CompteEpargneController::class, 'solde']);
        Route::get('/{compte}',             [CompteEpargneController::class, 'show']);
        Route::get('/{compte}/transactions',[CompteEpargneController::class, 'transactions']);

        Route::post('/{compte}/cloturer',   [CompteEpargneController::class, 'cloturer']);
            //->middleware('role:SUPERVISEUR,SUPER_ADMIN,ADMIN_SYSTEME,CHEF_AGENCE');
    });

    // ---------- ÉPARGNE : TRANSACTIONS ----------
    Route::prefix('epargne/transactions')->group(function () {
        Route::get('/',                        [TransactionEpargneController::class, 'index']);
        Route::get('/{transaction}',           [TransactionEpargneController::class, 'show']);
        Route::post('/{transaction}/annuler', [TransactionEpargneController::class, 'annuler']);
        Route::post('/compte/{compte}/depot',  [TransactionEpargneController::class, 'depot']);
        Route::post('/compte/{compte}/retrait',[TransactionEpargneController::class, 'retrait']);

        Route::post('/{transaction}/confirmer',[TransactionEpargneController::class, 'confirmer']);
            //->middleware('role:SUPERVISEUR,SUPER_ADMIN,ADMIN_SYSTEME,CHEF_AGENCE');

        Route::post('/{transaction}/rejeter',  [TransactionEpargneController::class, 'rejeter']);
            //->middleware('role:SUPERVISEUR,SUPER_ADMIN,ADMIN_SYSTEME,CHEF_AGENCE');
    });

    // ---------- ÉPARGNE : PARAMÈTRES ----------
    Route::prefix('parametres-epargne')->group(function () {
        Route::get('/',                    [ParametreEpargneController::class, 'index']);
        Route::get('/plafonds-applicables',[ParametreEpargneController::class, 'plafondsApplicables']);
        Route::get('/{parametre}',         [ParametreEpargneController::class, 'show']);

       // Route::middleware('role:SUPER_ADMIN,ADMIN_SYSTEME,CHEF_AGENCE')->group(function () {
            Route::post('/',                       [ParametreEpargneController::class, 'store']);
            Route::put('/{parametre}',             [ParametreEpargneController::class, 'update']);
            Route::patch('/{parametre}',           [ParametreEpargneController::class, 'update']);
            Route::delete('/{parametre}',          [ParametreEpargneController::class, 'destroy']);
            Route::post('/{parametre}/reactiver',  [ParametreEpargneController::class, 'reactiver']);
            Route::delete('/{parametre}/force',    [ParametreEpargneController::class, 'forceDelete']);
       // });
    });

    // ---------- ÉPARGNE : STATISTIQUES ----------
    Route::prefix('epargne/stats')->group(function () {
        Route::get('/',                       [EpargneStatsController::class, 'stats']);
        Route::get('/agent/{agentDsaId}',     [EpargneStatsController::class, 'statsAgent']);
    });

    // ---------- TOURNÉES ----------
    Route::prefix('tournees')->group(function () {
        Route::get('/',              [TourneeController::class, 'index']);
        Route::get('/stats',         [TourneeController::class, 'stats']);
        Route::post('/',             [TourneeController::class, 'demarrer']);
        Route::get('/{tournee}',     [TourneeController::class, 'show']);
        Route::post('/{tournee}/cloturer', [TourneeController::class, 'cloturer']);
        Route::post('/{tournee}/annuler',  [TourneeController::class, 'annuler']);
    });

    // ---------- VISITES ----------
    Route::prefix('visites')->group(function () {
        Route::get('/',         [VisiteController::class, 'index']);
        Route::get('/stats',    [VisiteController::class, 'stats']);
        Route::post('/',        [VisiteController::class, 'store']);
        Route::get('/{visite}', [VisiteController::class, 'show']);
    });
    
    Route::middleware('auth:sanctum')->prefix('dsa/agents')->group(function () {
        Route::get('/',           [AgentDsaController::class, 'index']);
        Route::post('/',          [AgentDsaController::class, 'store']);
        Route::get('/options',    [AgentDsaController::class, 'options']);  // AVANT /{id}
        Route::get('/{id}',       [AgentDsaController::class, 'show'])->whereNumber('id');
        Route::put('/{id}',       [AgentDsaController::class, 'update'])->whereNumber('id');
        Route::delete('/{id}',    [AgentDsaController::class, 'destroy'])->whereNumber('id');
        Route::post('/{id}/statut',     [AgentDsaController::class, 'changerStatut'])->whereNumber('id');
        Route::put('/{id}/affectation', [AgentDsaController::class, 'affecter'])->whereNumber('id'); 
        Route::put('/affectationmultiple', [AgentDsaController::class, 'affecterMultiple'])->middleware('permission:dsa.agents.manage');
    });

    // ---------- CRUD ADMIN (zones + agents DSA) ----------
    // Route::middleware('permission:manage-users')->group(function () {
    //     // Route::apiResource('zones',      ZoneController::class);
    //     Route::apiResource('agents-dsa', AgentDsaController::class);
    // });

    // ============================================================
    // ---------- PARTENAIRES ----------
    // ============================================================
    Route::prefix('partenaires')->name('partenaires.')->group(function () {

        // ⚠️ SUPPRIMÉ : stats/globales, /stats, /reactiver → méthodes inexistantes

        // CRUD
        Route::get('/',        [PartenaireController::class, 'index'])->name('index');
        Route::post('/',       [PartenaireController::class, 'store'])->name('store');
        Route::get('/{partenaire}',          [PartenaireController::class, 'show'])->name('show');
        Route::put('/{partenaire}',          [PartenaireController::class, 'update'])->name('update');
        Route::patch('/{partenaire}',        [PartenaireController::class, 'update'])->name('update.patch');
        Route::delete('/{partenaire}',       [PartenaireController::class, 'destroy'])->name('destroy');

        // Statut
        Route::patch('/{partenaire}/statut', [PartenaireController::class, 'changerStatut'])->name('statut');

        // Dashboard, Suivi
        Route::get('/{partenaire}/dashboard', [PartenaireController::class, 'dashboard'])->name('dashboard');
        Route::get('/{partenaire}/produits',  [PartenaireController::class, 'suiviProduits'])->name('produits');
        Route::get('/{partenaire}/agents',    [PartenaireController::class, 'suiviAgents'])->name('agents');

        // ✨ NOUVEAU : RAPPORT complet
        Route::get('/{partenaire}/rapport',   [PartenaireController::class, 'rapport'])->name('rapport');

        // ✨ EXPORT (Excel / JSON)
        Route::get('/{partenaire}/export',    [PartenaireController::class, 'export'])->name('export');

        // Rapprochements
        Route::get('/{partenaire}/rapprochements',  [PartenaireController::class, 'rapprochements'])->name('rapprochements');
        Route::post('/{partenaire}/rapprochements', [PartenaireController::class, 'creerRapprochement'])->name('rapprochements.store');

        // CATALOGUE
        Route::get('/{partenaire}/catalogue',            [PartenaireController::class, 'catalogue'])->name('catalogue');
        Route::get('/{partenaire}/catalogue-disponible', [PartenaireController::class, 'catalogueDisponible'])->name('catalogue.disponible');
        Route::post('/{partenaire}/catalogue',           [PartenaireController::class, 'associerProduit'])->name('catalogue.associer');
        Route::delete('/{partenaire}/catalogue/{idProduitPivot}', [PartenaireController::class, 'retirerProduit'])->name('catalogue.retirer');
    });

    // ---------- REMUNERATION-DSA ----------
    Route::prefix('remunerations')->group(function () {
        Route::get('/',                    [RemunerationDsaController::class, 'index']);
        Route::get('/resume',              [RemunerationDsaController::class, 'resume']);
        Route::get('/{remuneration}',      [RemunerationDsaController::class, 'show']);

        //Route::middleware('role:SUPERVISEUR,SUPER_ADMIN,ADMIN_SYSTEME,CHEF_AGENCE')->group(function () {
            Route::post('/{remuneration}/valider',      [RemunerationDsaController::class, 'valider']);
            Route::post('/{remuneration}/payer',        [RemunerationDsaController::class, 'payer']);
            Route::post('/{remuneration}/annuler',      [RemunerationDsaController::class, 'annuler']);
            Route::post('/payer-masse',                 [RemunerationDsaController::class, 'payerMasse']);
        //});
    });
    

    Route::prefix('agents-dsa/')->group(function () {
        Route::get('/affectes',[AffectationAgentController::class, 'index']);
        Route::get('/{agentId}/affectations',[AffectationAgentController::class, 'enCours']);
        Route::middleware('role:SUPERVISEUR,SUPER_ADMIN,ADMIN_SYSTEME,CHEF_AGENCE')->group(function () {
            Route::post('/{agentId}/affectations',[AffectationAgentController::class, 'store']);
        });
    });


    // ---------- OBJECTIFS D'AGENTS DSA ----------
    Route::prefix('agents-dsa/{agent}/objectifs')->group(function () {
        Route::get('/',                   [ObjectifAgentController::class, 'index']);

        Route::middleware('role:SUPERVISEUR,SUPER_ADMIN,ADMIN_SYSTEME,CHEF_AGENCE')->group(function () {
            Route::post('/',                  [ObjectifAgentController::class, 'store']);
        });
    });

    // ---------- OBJECTIFS ----------
    Route::prefix('objectifs')->group(function () {
        Route::put('/{objectif}',          [ObjectifAgentController::class, 'update'])
            ->middleware('role:SUPERVISEUR,SUPER_ADMIN,ADMIN_SYSTEME,CHEF_AGENCE');
        Route::delete('/{objectif}',       [ObjectifAgentController::class, 'destroy'])
            ->middleware('role:SUPERVISEUR,SUPER_ADMIN,ADMIN_SYSTEME,CHEF_AGENCE');
        Route::post('/{objectif}/recalculer', [ObjectifAgentController::class, 'recalculer'])
            ->middleware('role:SUPERVISEUR,SUPER_ADMIN,ADMIN_SYSTEME,CHEF_AGENCE');
    });

    // ---------- RÈGLES DE COMMISSIONS ----------
    Route::prefix('regles-commission')->group(function () {
        Route::get('/',         [RegleCommissionController::class, 'index']);
        Route::get('/resoudre', [RegleCommissionController::class, 'resoudre']);
        Route::get('/{regle}',  [RegleCommissionController::class, 'show']);

        //Route::middleware('role:SUPER_ADMIN,ADMIN_SYSTEME')->group(function () {
            Route::post('/',                 [RegleCommissionController::class, 'store']);
            Route::put('/{regle}',           [RegleCommissionController::class, 'update']);
            Route::patch('/{regle}',         [RegleCommissionController::class, 'update']);
            Route::delete('/{regle}',        [RegleCommissionController::class, 'destroy']);
            Route::post('/{regle}/reactiver',[RegleCommissionController::class, 'reactiver']);
        //});
    });
    
    //  SEUIL
    Route::apiResource('seuils', SeuilTransactionnelController::class);
    // ---------- COMMISSIONS PARTENAIRES ----------
    Route::prefix('commissions-partenaires')->group(function () {
        Route::get('/',           [CommissionPartenaireController::class, 'index']);
        Route::get('/en-attente', [CommissionPartenaireController::class, 'enAttente']);
        Route::get('/{commissionPartenaire}', [CommissionPartenaireController::class, 'show']);
        Route::get('/stats',      [CommissionPartenaireController::class, 'stats']);

        //Route::middleware('role:SUPERVISEUR,SUPER_ADMIN,ADMIN_SYSTEME,CHEF_AGENCE')->group(function () {
            Route::post('/{commissionPartenaire}/reception', [CommissionPartenaireController::class, 'reception']);
        //});
    });

    // ---------- COMMISSIONS CONSOLIDÉES ----------
    Route::prefix('commissions')->group(function () {
        Route::get('/',      [CommissionConsolideeController::class, 'index']);
        Route::get('/bilan', [CommissionConsolideeController::class, 'bilan']);
    });

    // ---------- COMMISSIONS STAREHE ----------
    Route::prefix('commissions-starehe')->group(function () {
        Route::get('/',                  [CommissionStareheController::class, 'index']);
        Route::get('/en-attente',        [CommissionStareheController::class, 'enAttente']);
        Route::get('/stats',             [CommissionStareheController::class, 'stats']);
        Route::get('/{commissionStarehe}',        [CommissionStareheController::class, 'show']);
        Route::post('/{commissionStarehe}/reception', [CommissionStareheController::class, 'reception']);
        Route::post('/{commissionStarehe}/annuler',   [CommissionStareheController::class, 'annuler']);
    });

    // ---------- SUCCURSALES ----------
    Route::prefix('succursales')->group(function () {
        Route::get('/',                [SuccursaleController::class, 'index']);
        Route::post('/',               [SuccursaleController::class, 'store']);
        Route::get('/options',         [SuccursaleController::class, 'options']);
        Route::get('/responsables-potentiels', [SuccursaleController::class, 'responsablesPotentiels']);
        Route::get('/entites-disponibles',     [SuccursaleController::class, 'entitesDisponibles']);
        Route::get('/export',          [SuccursaleController::class, 'export']);
        Route::get('/{id}',            [SuccursaleController::class, 'show'])->whereNumber('id');
        Route::put('/{id}',            [SuccursaleController::class, 'update'])->whereNumber('id');
        Route::delete('/{id}',         [SuccursaleController::class, 'destroy'])->whereNumber('id');
        Route::post('/{id}/activer',   [SuccursaleController::class, 'activer'])->whereNumber('id');
        Route::post('/{id}/desactiver',[SuccursaleController::class, 'desactiver'])->whereNumber('id');
        Route::post('/{id}/maintenance',[SuccursaleController::class, 'maintenance'])->whereNumber('id');
        Route::post('/{id}/assign-responsable', [SuccursaleController::class, 'assignResponsable'])->whereNumber('id');
    });

    // ---------- CONSENTEMENTS ----------
    Route::prefix('dsa/clients/{clientId}/consentements')->group(function () {
        Route::get('/',  [ConsentementController::class, 'index'])->whereNumber('clientId');
        Route::post('/', [ConsentementController::class, 'store'])->whereNumber('clientId');
    });

    // ---------- DEVISES (ALIAS) ----------
    Route::prefix('devises')->group(function () {
        Route::get('/', [DeviseController::class, 'index']);
    });

    // ---------- DSA RÈGLES KYC / SOUSCRIPTIONS ----------
    Route::prefix('dsa')->group(function () {
        Route::get('regles-kyc',      [RegleKycPartenaireController::class, 'index']);
        Route::get('/produits-epargne', [ProduitEpargneController::class, 'index']);
        Route::post('regles-kyc',     [RegleKycPartenaireController::class, 'store']);
        Route::put('regles-kyc/{id}', [RegleKycPartenaireController::class, 'update']);
    });

    // ---------- CLIENTS DSA ----------
    Route::prefix('dsa/clients')->group(function () {
        Route::get('/',                               [ClientDsaController::class, 'index']);
        Route::get('/options',                        [ClientDsaController::class, 'options']);
        Route::get('/clients-pos-disponibles',        [ClientDsaController::class, 'clientsPosDisponibles']);
        Route::get('/import/modele', [ImportClientDsaController::class, 'downloadModele']);
        Route::post('/',                              [ClientDsaController::class, 'store']);
        Route::get('/{id}',                           [ClientDsaController::class, 'show'])->whereNumber('id');
        Route::put('/{id}',                           [ClientDsaController::class, 'update'])->whereNumber('id');
        Route::delete('/{id}',                        [ClientDsaController::class, 'destroy'])->whereNumber('id');
        Route::post('/{id}/statut',                   [ClientDsaController::class, 'changerStatut'])->whereNumber('id');
        Route::post('/import',       [ImportClientDsaController::class, 'importer']);
    });

    // ---------- KYC ----------
    Route::post('dsa/clients/{id}/kyc/ouvrir',   [KycController::class, 'ouvrir'])->whereNumber('id');
    Route::get ('dsa/clients/{id}/kyc/exigences',[KycController::class, 'exigences'])->whereNumber('id');
    Route::post('dsa/demandes/{id}/kyc/pieces',   [KycController::class, 'ajouterPiece'])->whereNumber('id');
    Route::post('dsa/demandes/{id}/kyc/signature',[KycController::class, 'signature'])->whereNumber('id');
    Route::post('dsa/kyc/pieces/{id}/validation', [KycController::class, 'validerPiece'])->whereNumber('id');
    Route::get ('dsa/kyc/pieces/{id}/telecharger',[KycController::class, 'telechargerPiece'])->whereNumber('id');

    // ---------- DEMANDES DSA ----------
    Route::prefix('dsa/demandes')->group(function () {
        Route::get('/',                 [DemandeController::class, 'index']);
        Route::get('/options',          [DemandeController::class, 'options']);
        Route::get('/{id}',             [DemandeController::class, 'show'])->whereNumber('id');
        Route::get('/{id}/historiques', [DemandeController::class, 'historiques'])->whereNumber('id');
        Route::post('/{id}/transition', [DemandeController::class, 'transitionner'])->whereNumber('id');
    });

   Route::middleware('auth:sanctum')->prefix('dsa/activations-sim')->group(function () {
        Route::get('/',     [ActivationSimController::class, 'index']);
        Route::get('/stats',[ActivationSimController::class, 'stats']);
    
        // Facture (existant)
        Route::get('cartes-a-renseigner/{facture_id}',  [ActivationSimController::class, 'cartesARenseigner'])
            ->whereNumber('facture_id');
        Route::post('renseigner/{facture_id}',          [ActivationSimController::class, 'renseignerCartes'])
            ->whereNumber('facture_id');
    
        // ✅ Commande (nouveau)
        Route::get('cartes-a-renseigner/commande/{commande_id}',  [ActivationSimController::class, 'cartesARenseignerCommande'])
            ->whereNumber('commande_id');
        Route::post('renseigner/commande/{commande_id}',          [ActivationSimController::class, 'renseignerCartesCommande'])
            ->whereNumber('commande_id');
    
        Route::post('/',       [ActivationSimController::class, 'store']);
        Route::post('/activer',[ActivationSimController::class, 'activer']);
    
        Route::get('/{id}',           [ActivationSimController::class, 'show'])->whereNumber('id');
        Route::post('/{id}/statut',   [ActivationSimController::class, 'changerStatut'])->whereNumber('id');
        Route::post('/{id}/preuve',   [ActivationSimController::class, 'joindrePreuve'])->whereNumber('id');
        Route::get('/{id}/preuve',    [ActivationSimController::class, 'telechargerPreuve'])->whereNumber('id');
        Route::delete('/{id}',        [ActivationSimController::class, 'destroy'])->whereNumber('id');
    });
    
    Route::middleware('auth:sanctum')->prefix('dsa')->group(function () {
        Route::get('souscriptions', [SouscriptionController::class, 'index']);
        Route::get('souscriptions/produits', [SouscriptionController::class, 'produits']);
        Route::get('souscriptions/produits/{produitId}/imeis-disponibles', [SouscriptionController::class, 'imeisDisponibles']);
        Route::get('souscriptions/mes-ventes', [SouscriptionController::class, 'mesVentes']);
        Route::post('souscriptions', [SouscriptionController::class, 'store']);
        Route::post('souscriptions/{id}/finaliser', [SouscriptionController::class, 'finaliser']);
        Route::get('clients/{clientId}/souscriptions-eligibles', [SouscriptionController::class, 'eligibles']);
    });

    Route::middleware('auth:sanctum')->prefix('dsa')->group(function () {
    // Commandes DSA (occurrences, paiement, préparation, expédition, livraison, annulation)
        Route::get('commandes', [CommandeDsaController::class, 'index']);
        Route::post('commandes', [CommandeDsaController::class, 'store']); 
        Route::get('commandes/{id}', [CommandeDsaController::class, 'show']);
        Route::post('commandes/{id}/paiement', [CommandeDsaController::class, 'payer']);
        Route::post('commandes/{id}/paiement/verifier', [CommandeDsaController::class, 'verifierPaiement']);
        Route::get('commandes/{id}/imeis-disponibles', [CommandeDsaController::class, 'imeisDisponibles']);
        Route::post('commandes/{id}/preparation', [CommandeDsaController::class, 'preparer']);
        Route::post('commandes/{id}/prete', [CommandeDsaController::class, 'marquerPrete']);
        Route::post('commandes/{id}/expedition', [CommandeDsaController::class, 'expedier']);
        Route::post('commandes/{id}/livraison', [CommandeDsaController::class, 'livrer']);
        Route::post('commandes/{id}/annulation', [CommandeDsaController::class, 'annuler']);

    // Livraisons centralisées (occurrences de commandes ET factures)
        Route::get('livraisons', [LivraisonDsaController::class, 'index']);
        Route::get('livraisons/{id}', [LivraisonDsaController::class, 'show']);
        Route::post('livraisons/{id}/livrer', [LivraisonDsaController::class, 'livrer']);
        Route::get('livraisons/{id}/preuves/{index}', [LivraisonDsaController::class, 'telechargerPreuve']);
        Route::get('factures/{id}/livraison', [LivraisonDsaController::class, 'pourFacture']);
    });

    // ---------- PLAINTES ----------
    Route::prefix('plaintes')->name('plaintes.')->group(function () {
        Route::get('kpi',        [PlainteController::class, 'kpi'])->name('kpi');
        Route::get('kpi/detail', [PlainteController::class, 'kpiDetail'])->name('kpi.detail');
        Route::get('export/pdf',   [PlainteController::class, 'exportPdf'])->name('export.pdf');
        Route::get('export/excel', [PlainteController::class, 'exportExcel'])->name('export.excel');
        Route::get('historique', [PlainteController::class, 'historique'])->name('historique');
        Route::get('/',        [PlainteController::class, 'index'])->name('index');
        Route::post('/',       [PlainteController::class, 'store'])->name('store');
        Route::get('/{id}',    [PlainteController::class, 'show'])->name('show');
        Route::put('/{id}',    [PlainteController::class, 'update'])->name('update');
        Route::delete('/{id}', [PlainteController::class, 'destroy'])->name('destroy');
        Route::post('/{id}/affecter', [PlainteController::class, 'affecter'])->name('affecter');
        Route::post('/{id}/statut', [PlainteController::class, 'changerStatut'])->name('statut');

        Route::prefix('{plainteId}/pieces-jointes')->name('pieces.')->group(function () {
            Route::get('/',            [PlaintePieceJointeController::class, 'index'])->name('index');
            Route::post('/',           [PlaintePieceJointeController::class, 'store'])->name('store');
            Route::get('/stats',       [PlaintePieceJointeController::class, 'stats'])->name('stats');
            Route::get('/par-periode', [PlaintePieceJointeController::class, 'parPeriode'])->name('parPeriode');
            Route::delete('/all',      [PlaintePieceJointeController::class, 'destroyAll'])->name('destroyAll');
        });

        Route::prefix('{plainteId}/historiques')->name('historiques.')->group(function () {
            Route::get('/',                             [PlainteHistoriqueController::class, 'index'])->name('index');
            Route::get('/stats',                        [PlainteHistoriqueController::class, 'stats'])->name('stats');
            Route::get('/dernier',                      [PlainteHistoriqueController::class, 'dernier'])->name('dernier');
            Route::get('/action/{action}',              [PlainteHistoriqueController::class, 'parAction'])->name('parAction');
            Route::get('/utilisateur/{utilisateurId}',  [PlainteHistoriqueController::class, 'parUtilisateur'])->name('parUtilisateur');
        });
    });

    // ---------- SUGGESTIONS ----------
    Route::prefix('suggestions')->name('suggestions.')->group(function () {
        Route::get('kpi',        [SuggestionController::class, 'kpi'])->name('kpi');
        Route::get('kpi/detail', [SuggestionController::class, 'kpiDetail'])->name('kpi.detail');
        Route::get('export/pdf',   [SuggestionController::class, 'exportPdf'])->name('export.pdf');
        Route::get('export/excel', [SuggestionController::class, 'exportExcel'])->name('export.excel');
        Route::get('historique', [SuggestionController::class, 'historique'])->name('historique');
        Route::get('/',        [SuggestionController::class, 'index'])->name('index');
        Route::post('/',       [SuggestionController::class, 'store'])->name('store');
        Route::get('/{id}',    [SuggestionController::class, 'show'])->name('show');
        Route::put('/{id}',    [SuggestionController::class, 'update'])->name('update');
        Route::delete('/{id}', [SuggestionController::class, 'destroy'])->name('destroy');
        Route::post('/{id}/affecter', [SuggestionController::class, 'affecter'])->name('affecter');
        Route::post('/{id}/statut', [SuggestionController::class, 'changerStatut'])->name('statut');

        Route::prefix('{suggestionId}/pieces-jointes')->name('pieces.')->group(function () {
            Route::get('/',            [SuggestionPieceJointeController::class, 'index'])->name('index');
            Route::post('/',           [SuggestionPieceJointeController::class, 'store'])->name('store');
            Route::get('/stats',       [SuggestionPieceJointeController::class, 'stats'])->name('stats');
            Route::get('/par-periode', [SuggestionPieceJointeController::class, 'parPeriode'])->name('parPeriode');
            Route::delete('/all',      [SuggestionPieceJointeController::class, 'destroyAll'])->name('destroyAll');
        });

        Route::prefix('{suggestionId}/historiques')->name('historiques.')->group(function () {
            Route::get('/',                             [SuggestionHistoriqueController::class, 'index'])->name('index');
            Route::get('/stats',                        [SuggestionHistoriqueController::class, 'stats'])->name('stats');
            Route::get('/dernier',                      [SuggestionHistoriqueController::class, 'dernier'])->name('dernier');
            Route::get('/action/{action}',              [SuggestionHistoriqueController::class, 'parAction'])->name('parAction');
            Route::get('/utilisateur/{utilisateurId}',  [SuggestionHistoriqueController::class, 'parUtilisateur'])->name('parUtilisateur');
        });
    });

    // ---------- PIECES JOINTES (ACCÈS DIRECT) ----------
    Route::prefix('pieces-jointes')->name('pieces-jointes.')->group(function () {
        Route::get('/{id}',          [PlaintePieceJointeController::class, 'show'])->name('show');
        Route::get('/{id}/voir',     [PlaintePieceJointeController::class, 'voir'])->name('voir');
        Route::get('/{id}/download', [PlaintePieceJointeController::class, 'download'])->name('download');
        Route::delete('/{id}',       [PlaintePieceJointeController::class, 'destroy'])->name('destroy');
    });

    // ============================================================
    // ---------- CAMPAGNES ----------
    // ============================================================


    // ---------- ZONES ----------
    Route::middleware('auth:sanctum')->prefix('dsa/zones')->group(function () {
        Route::get('/options', [ZoneController::class, 'options'])->middleware('permission:dsa.zones.view');
        Route::get('/superviseurs', [ZoneController::class, 'superviseurs'])->middleware('permission:dsa.zones.view');
    
        Route::get('/', [ZoneController::class, 'index'])->middleware('permission:dsa.zones.view');
        Route::post('/', [ZoneController::class, 'store'])->middleware('permission:dsa.zones.manage');
        Route::get('/{id}', [ZoneController::class, 'show'])->middleware('permission:dsa.zones.view');
        Route::put('/{id}', [ZoneController::class, 'update'])->middleware('permission:dsa.zones.manage');
        Route::delete('/{id}', [ZoneController::class, 'destroy'])->middleware('permission:dsa.zones.manage');
    });

    // ---------- PRODUITS ----------
    Route::prefix('produits')->name('produits.')->group(function () {
        Route::get('options',                [ProduitController::class, 'options'])->name('options');
        Route::get('generer-code-barre',     [ProduitController::class, 'genererCodeBarreUnique'])->name('generer-code-barre');
        Route::post('valider-code-barre',    [ProduitController::class, 'validerCodeBarre'])->name('valider-code-barre');
        Route::post('bulk-destroy',          [ProduitController::class, 'bulkDestroy'])->name('bulk-destroy');
        Route::post('imprimer-codes-barres', [ProduitController::class, 'imprimerCodesBarres'])->name('imprimer-codes-barres');

        Route::get('/',   [ProduitController::class, 'index'])->name('index');
        Route::post('/',  [ProduitController::class, 'store'])->name('store');

        Route::get('/{produit}',        [ProduitController::class, 'show'])->name('show');
        Route::put('/{produit}',        [ProduitController::class, 'update'])->name('update');
        Route::delete('/{produit}',     [ProduitController::class, 'destroy'])->name('destroy');

        Route::get('/{produit}/code-barre',   [ProduitController::class, 'genererCodeBarre'])->name('code-barre');
        Route::get('/{produit}/etiquette',    [ProduitController::class, 'genererEtiquette'])->name('etiquette');
        Route::get('/{produit}/images',       [ProduitController::class, 'getImages'])->name('images');
        Route::post('/{produit}/images',      [ProduitController::class, 'uploadImage'])->name('images.upload');
        Route::delete('/{produit}/images',    [ProduitController::class, 'deleteImage'])->name('images.delete');
    });

    // ---------- PRODUITS EPARGNE ----------
    Route::prefix('produits-epargne')->name('produits-epargne.')->group(function () {
        Route::get('/',   [ProduitEpargneController::class, 'index'])->name('index');
        Route::post('/',  [ProduitEpargneController::class, 'store'])->name('store');
        Route::get('/{produitEpargne}',    [ProduitEpargneController::class, 'show'])->name('show');
        Route::put('/{produitEpargne}',    [ProduitEpargneController::class, 'update'])->name('update');
        Route::delete('/{produitEpargne}', [ProduitEpargneController::class, 'destroy'])->name('destroy');
    });

    // ---------- OPERATIONS (ALIAS GLOBAL) ----------
    Route::prefix('operations')->name('operations.')->group(function () {
        Route::post('/', [CampagneController::class, 'enregistrerOperation'])->name('store');
        Route::get('/',  [CampagneController::class, 'listerOperations'])->name('index');
    });

    // ---------- COMMISSIONS CAMPAGNES (ALIAS GLOBAL) ----------
    Route::prefix('commissions-campagnes')->name('commissions-campagnes.')->group(function () {
        Route::patch('/{commission}/valider', [CampagneController::class, 'validerCommission'])->name('valider');
        Route::patch('/{commission}/payer',   [CampagneController::class, 'payerCommission'])->name('payer');
        Route::patch('/{commission}/annuler', [CampagneController::class, 'annulerCommission'])->name('annuler');
    });

    // ---------- MOBILE AGENT ----------
    Route::prefix('mobile')->name('mobile.')->group(function () {
        Route::get('dashboard', [CampagneController::class, 'mobileDashboard'])->name('dashboard');
    });
});


    Route::prefix('campagnes')->name('campagnes.')->group(function () {
        Route::get('types', [CampagneController::class, 'getTypesCampagne'])->name('types');

        // CRUD
        Route::get('/',        [CampagneController::class, 'index'])->name('index');
        Route::post('/',       [CampagneController::class, 'store'])->name('store');
        Route::get('/{campagne}',        [CampagneController::class, 'show'])->name('show');
        Route::put('/{campagne}',        [CampagneController::class, 'update'])->name('update');
        Route::delete('/{campagne}',     [CampagneController::class, 'destroy'])->name('destroy');

        // Cycle de vie
        Route::patch('/{campagne}/statut', [CampagneController::class, 'changerStatut'])->name('statut');

        // Agents
        Route::post('/{campagne}/agents',             [CampagneController::class, 'affecterAgent'])->name('agents.affecter');
        Route::delete('/{campagne}/agents/{idAgent}', [CampagneController::class, 'retirerAgent'])->name('agents.retirer');

        // Règles
        Route::post('/{campagne}/regles', [CampagneController::class, 'ajouterRegle'])->name('regles.store');

        // Stats & comparaisons
        Route::get('/{campagne}/stats',                 [CampagneController::class, 'statistiques'])->name('stats');
        Route::get('/{campagne}/comparaison/agents',    [CampagneController::class, 'comparaisonParAgent'])->name('comparaison.agents');
        Route::get('/{campagne}/comparaison/produits',  [CampagneController::class, 'comparaisonParProduit'])->name('comparaison.produits');
        Route::get('/{campagne}/comparaison/zones',     [CampagneController::class, 'comparaisonParZone'])->name('comparaison.zones');
        Route::get('/{campagne}/classement',            [CampagneController::class, 'classement'])->name('classement');

        // RAPPORT
        Route::get('/{campagne}/rapport', [CampagneController::class, 'rapport'])->name('rapport');

        // EXPORT
        Route::get('/{campagne}/export', [CampagneController::class, 'export'])->name('export');

        // Opérations
        Route::post('/operations',    [CampagneController::class, 'enregistrerOperation'])->name('operations.store');
        Route::get('/operations/list',[CampagneController::class, 'listerOperations'])->name('operations.index');

        // Commissions
        Route::patch('/commissions/{commission}/valider', [CampagneController::class, 'validerCommission'])->name('commissions.valider');
        Route::patch('/commissions/{commission}/payer',   [CampagneController::class, 'payerCommission'])->name('commissions.payer');
        Route::patch('/commissions/{commission}/annuler', [CampagneController::class, 'annulerCommission'])->name('commissions.annuler');
    });