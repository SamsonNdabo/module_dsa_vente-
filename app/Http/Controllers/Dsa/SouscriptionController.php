<?php

namespace App\Http\Controllers\Dsa;

use App\DTO\SouscriptionRequest;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Dsa\Concerns\ExigePermission;
use App\Http\Requests\Dsa\SouscriptionClientRequest;
use App\Models\Client;
use App\Models\Facture;
use App\Models\Partenaire\PartenaireProduit;
use App\Models\Produit;
use App\Models\ProduitEpargne;
use App\Services\Souscription\SouscriptionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SouscriptionController extends Controller
{
    use ExigePermission;

    public function __construct(private SouscriptionService $service) {}

    /**
     * GET /api/dsa/admin/souscriptions (ou /api/dsa/souscriptions)
     *
     * Liste toutes les souscriptions / ventes DSA pour l'administration
     * avec filtres (agent, succursale, client, statut, mode_paiement, dates, recherche).
     */
   public function index(Request $request)
    {
        $this->exiger($request, 'dsa.souscriptions.superviser');

        $data = $request->validate([
            'du'            => 'nullable|date',
            'au'            => 'nullable|date|after_or_equal:du',
            'statut'        => 'nullable|in:PAYEE,EN_ATTENTE_PAIEMENT,VALIDEE,ANNULEE,REMBOURSEE,BROUILLON',
            'client_id'     => 'nullable|integer|exists:clients,id',
            'succursale_id' => 'nullable|integer|exists:succursales,id',
            'agent_dsa_id'  => 'nullable|integer',
            'mode_paiement' => 'nullable|in:ESPECES,MOBILE_MONEY,VIREMENT',
            'q'             => 'nullable|string|max:100',
            'per_page'      => 'nullable|integer|min:1|max:100',
        ]);

        $query = Facture::query()
            ->with([
                'client:id,nom_complet,code_client,telephone,kyc_statut',
                'lignes.produit:id,nom,code_barre,type,gere_imei,prix_vente_TTC',
                'paiements:id,facture_id,reference,mode_paiement,montant,statut,date_paiement',
                'succursale:id,nom',
            ])
            ->where('type_facture', 'VENTE');

        $query
            ->when($request->filled('du'), fn ($q) => $q->whereDate('date_facture', '>=', $data['du']))
            ->when($request->filled('au'), fn ($q) => $q->whereDate('date_facture', '<=', $data['au']))
            ->when($request->filled('statut'), fn ($q) => $q->where('statut', $data['statut']))
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $data['client_id']))
            ->when($request->filled('succursale_id'), fn ($q) => $q->where('succursale_id', $data['succursale_id']))
            ->when($request->filled('agent_dsa_id'), function ($q) use ($data) {
                $q->where('metadata->agent_dsa_id', $data['agent_dsa_id']);
            })
            ->when($request->filled('mode_paiement'), function ($q) use ($data) {
                $q->whereHas('paiements', fn ($p) => $p->where('mode_paiement', $data['mode_paiement']));
            })
            ->when($request->filled('q'), function ($q) use ($data) {
                $q->where(function ($sub) use ($data) {
                    $sub->where('reference', 'like', '%' . $data['q'] . '%')
                        ->orWhereHas('client', fn ($c) => $c->where('nom_complet', 'like', '%' . $data['q'] . '%')
                            ->orWhere('code_client', 'like', '%' . $data['q'] . '%'));
                });
            });

        $ventes = $query->latest('id')->paginate($data['per_page'] ?? 20);

        $deviseIds = $ventes->getCollection()
            ->pluck('devise_id')
            ->filter()
            ->unique()
            ->values();

        $devises = $deviseIds->isNotEmpty()
            ? \App\Models\Devise::whereIn('id', $deviseIds)
                ->get(['id', 'code', 'nom', 'symbole', 'position_symbole'])
                ->keyBy('id')
            : collect();

        $ventes->getCollection()->transform(function (Facture $facture) use ($devises) {
            $facture->lignes->each(function ($ligne) {
                $imeiIds = $ligne->imeis_utilises ?? [];
                if (is_string($imeiIds)) {
                    $imeiIds = json_decode($imeiIds, true) ?? [];
                }
                $ligne->setAttribute('nb_imeis', is_array($imeiIds) ? count($imeiIds) : 0);
                $ligne->setAttribute('demande_activation', (bool) ($ligne->produit?->estCarteSim() ?? false));
            });

            $devise = $facture->devise_id ? $devises->get($facture->devise_id) : null;

            $facture->setRelation('devise', $devise);
            $facture->setAttribute('code_devise', $devise?->code);
            $facture->setAttribute('symbole_devise', $devise?->symbole);
            $facture->setAttribute('activation_sim_requise', (bool) ($facture->metadata['activation_sim_requise'] ?? false));
            $facture->setAttribute('circuit', $facture->metadata['hors_caisse'] ?? false ? 'HORS_CAISSE' : 'CAISSE');
            $facture->setAttribute('agent_dsa_id', $facture->metadata['agent_dsa_id'] ?? null);

            return $facture;
        });

        return response()->json([
            'success' => true,
            'data'    => $ventes,
            'meta'    => [
                'total_ventes' => $ventes->total(),
            ],
        ]);
    }
    /**
     * POST /api/dsa/souscriptions
     *
     * Crée une VENTE (stock ou épargne). Les commandes (récurrentes ou non)
     * passent par CommandeDsaService — endpoint dédié.
     */
    public function store(SouscriptionClientRequest $request)
    {
        $this->exiger($request, 'dsa.souscriptions.creer');

        $dto      = SouscriptionRequest::fromArray($request->validated());
        $resultat = $this->service->souscrire($dto, $request->user());

        return response()->json([
            'success' => true,
            'data'    => $resultat,
        ], 201);
    }

    /**
     * POST /api/dsa/souscriptions/{id}/finaliser
     *
     * Finalise une facture EN_ATTENTE_PAIEMENT issue d'une souscription
     * (paiement + sortie FIFO + caisse/écriture selon le circuit).
     */
    public function finaliser(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.souscriptions.creer');

        $data = $request->validate([
            'mode_paiement' => 'nullable|string|in:ESPECES,MOBILE_MONEY,VIREMENT',
            'montant'       => 'nullable|numeric|min:0',
            'notes'         => 'nullable|string|max:500',
        ]);

        try {
            $resultat = $this->service->finaliserVente(
                factureId:    $id,
                modePaiement: $data['mode_paiement'] ?? 'ESPECES',
                montant:      $data['montant'] ?? null,
                notes:        $data['notes'] ?? null,
                auteur:       $request->user(),
            );

            return response()->json([
                'success' => true,
                'data'    => $resultat,
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Log::error('[SOUSCRIPTION] Erreur finalisation', [
                'facture_id' => $id,
                'error'      => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la finalisation : ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/dsa/clients/{clientId}/souscriptions-eligibles
     */
    public function eligibles(Request $request, int $clientId)
    {
        $this->exiger($request, 'dsa.souscriptions.view');

        $client    = Client::findOrFail($clientId);
        $kycValide = $client->kyc_statut === 'VALIDE';

        return response()->json([
            'success'    => true,
            'kyc_valide' => $kycValide,
            'kyc_statut' => $client->kyc_statut,
            'client'     => [
                'id'          => $client->id,
                'nom_complet' => $client->nom_complet,
                'code_client' => $client->code_client,
                'kyc_statut'  => $client->kyc_statut,
            ],
            'eligible'   => $kycValide,
            'message'    => $kycValide
                ? 'Le client est éligible aux souscriptions.'
                : 'Le KYC du client doit être validé avant toute souscription.',
        ]);
    }

    /**
     * GET /api/dsa/souscriptions/produits?type=STOCK|EPARGNE&partenaire_id=X
     */
    public function produits(Request $request)
    {
        $this->exiger($request, 'dsa.souscriptions.view');
    
        $data = $request->validate([
            'type'          => 'required|in:STOCK,EPARGNE',
            'partenaire_id' => 'nullable|integer|exists:partenaires,id',
        ]);
    
        $type         = $data['type'];
        $partenaireId = $data['partenaire_id'] ?? null;
    
        if ($type === 'STOCK') {
            $produits = Produit::where('actif', 1)
                ->with('devise:id,code')
                ->get();
    
            // Une seule requête pour tous les liens partenaires (évite le N+1)
            $liens = PartenaireProduit::where('type_produit', 'STOCK')
                ->whereIn('id_produit', $produits->pluck('id'))
                ->where('actif', 1)
                ->get()
                ->keyBy('id_produit');
    
            $produits = $produits->map(function ($p) use ($liens) {
                $lien = $liens->get($p->id);
    
                $gereImei         = (bool) $p->gere_imei;
                $demandeActivation = $p->estCarteSim();
    
                return [
                    'id'                  => $p->id,
                    'nom'                 => $p->nom,
                    'code'                => $p->code_barre ?? $p->code ?? null,
                    'type'                => $p->type,
                    'type_label'          => $p->type_label,
                    'prix_vente'          => $p->prix_vente,
                    'prix_vente_TTC'      => $p->prix_vente_TTC,
                    'devise'              => $p->devise,
                    'stock_disponible'    => $p->stock_total ?? null,
                    'est_partenaire'      => $lien !== null,
                    'partenaire_id'       => $lien?->id_partenaire,
    
                    // 🆕 Indicateurs métier
                    'gere_imei'           => $gereImei,
                    'demande_activation'  => $demandeActivation,
                ];
            });
    
            if ($partenaireId) {
                $produits = $produits->filter(
                    fn ($p) => $p['partenaire_id'] === null || $p['partenaire_id'] === (int) $partenaireId
                )->values();
            }
        } else {
            $produits = ProduitEpargne::where('actif', 1)
                ->with('devise:id,code')
                ->get();
    
            $liens = PartenaireProduit::where('type_produit', 'EPARGNE')
                ->whereIn('id_produit', $produits->pluck('id'))
                ->where('actif', 1)
                ->get()
                ->keyBy('id_produit');
    
            $produits = $produits->map(function ($p) use ($liens) {
                $lien = $liens->get($p->id);
    
                return [
                    'id'             => $p->id,
                    'nom'            => $p->nom,
                    'code'           => $p->code,
                    'solde_minimum'  => $p->solde_minimum,
                    'devise'         => $p->devise,
                    'est_partenaire' => $lien !== null,
                    'partenaire_id'  => $lien?->id_partenaire,
    
                    // 🆕 Indicateurs métier (épargne : jamais d'IMEI ni d'activation)
                    'gere_imei'          => false,
                    'demande_activation' => false,
                ];
            });
    
            if ($partenaireId) {
                $produits = $produits->filter(
                    fn ($p) => $p['partenaire_id'] === null || $p['partenaire_id'] === (int) $partenaireId
                )->values();
            }
        }
    
        return response()->json([
            'success' => true,
            'data'    => $produits,
        ]);
    }
    
    /** GET /api/dsa/souscriptions/produits/{produitId}/imeis-disponibles?client_id=X&limite=200 */
    public function imeisDisponibles(Request $request, int $produitId)
    {
        $this->exiger($request, 'dsa.souscriptions.view');

        $data = $request->validate([
            'client_id' => 'nullable|integer|exists:clients,id',
            'limite'    => 'nullable|integer|min:1|max:500',
        ]);

        $produit = Produit::where('actif', 1)->findOrFail($produitId);

        $gereImei = (bool) $produit->gere_imei
            || in_array($produit->type, Produit::TYPES_AVEC_IMEI, true);

        if (! $gereImei) {
            throw ValidationException::withMessages([
                'produit' => 'Ce produit ne se vend pas avec un IMEI.',
            ]);
        }

        $succursaleId = isset($data['client_id'])
            ? $this->service->resoudreSuccursale(Client::findOrFail($data['client_id']), $request->user())
            : (int) $request->user()->succursale_id;

        return response()->json([
            'success' => true,
            'data'    => $this->service->imeisDisponibles(
                $produit,
                $succursaleId,
                (int) ($data['limite'] ?? 200)
            ),
        ]);
    }
    
    /**
     * GET /api/dsa/souscriptions/mes-ventes
     *
     * Liste toutes les ventes (factures VENTE) liées à l'agent DSA connecté,
     * avec le détail des lignes produits, le client, la caisse et le paiement.
     *
     * Filtres optionnels :
     *  - du / au          : plage de dates (date_facture)
     *  - statut           : PAYEE | EN_ATTENTE_PAIEMENT | VALIDEE | ANNULEE | REMBOURSEE
     *  - client_id        : filtrer par client
     *  - mode_paiement    : ESPECES | MOBILE_MONEY | VIREMENT
     *  - q                : recherche sur la référence facture ou le nom du client
     *  - per_page         : 1..100 (défaut 20)
     */
    public function mesVentes(Request $request)
    {
        $this->exiger($request, 'dsa.souscriptions.view');

        $user = $request->user();

        // L'agent peut ne pas avoir de profil DSA (superviseur/admin) : on gère les deux cas.
        $agentId = $user->agentDsa?->id;

        $data = $request->validate([
            'du'            => 'nullable|date',
            'au'            => 'nullable|date|after_or_equal:du',
            'statut'        => 'nullable|in:PAYEE,EN_ATTENTE_PAIEMENT,VALIDEE,ANNULEE,REMBOURSEE,BROUILLON',
            'client_id'     => 'nullable|integer|exists:clients,id',
            'mode_paiement' => 'nullable|in:ESPECES,MOBILE_MONEY,VIREMENT',
            'q'             => 'nullable|string|max:100',
            'per_page'      => 'nullable|integer|min:1|max:100',
        ]);

        $query = Facture::query()
            ->with([
                'client:id,nom_complet,code_client,telephone',
                'lignes:id,facture_id,produit_id,stock_succursale_id,quantite,prix_unitaire_ht,prix_unitaire_ttc,remise_ligne,type_remise_ligne,total_ht,total_ttc,imeis_utilises,notes',
                'lignes.produit:id,nom,code_barre,type,gere_imei,prix_vente_TTC',
                'paiements:id,facture_id,reference,mode_paiement,montant,statut,date_paiement',
                'succursale:id,nom',
            ])
            ->where('type_facture', 'VENTE');

        // ── Périmètre : ventes de l'agent, ou de sa succursale si superviseur/admin ──
        if ($agentId) {
            $query->where(function ($q) use ($agentId, $user) {
                $q->where('metadata->agent_dsa_id', $agentId)
                  ->orWhere('utilisateur_id', $user->id);
            });
        } elseif ($user->hasPermission('dsa.souscriptions.superviser')) {
            // Superviseur/admin : ventes de sa succursale
            if ($user->succursale_id) {
                $query->where('succursale_id', $user->succursale_id);
            }
        } else {
            // Pas de périmètre : uniquement ses propres ventes
            $query->where('utilisateur_id', $user->id);
        }

        // ── Filtres ──
        $query
            ->when($request->filled('du'), fn ($q) => $q->whereDate('date_facture', '>=', $data['du']))
            ->when($request->filled('au'), fn ($q) => $q->whereDate('date_facture', '<=', $data['au']))
            ->when($request->filled('statut'), fn ($q) => $q->where('statut', $data['statut']))
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $data['client_id']))
            ->when($request->filled('mode_paiement'), function ($q) use ($data) {
                $q->whereHas('paiements', fn ($p) => $p->where('mode_paiement', $data['mode_paiement']));
            })
            ->when($request->filled('q'), function ($q) use ($data) {
                $q->where(function ($sub) use ($data) {
                    $sub->where('reference', 'like', '%' . $data['q'] . '%')
                        ->orWhereHas('client', fn ($c) => $c->where('nom_complet', 'like', '%' . $data['q'] . '%'));
                });
            });

        $ventes = $query->latest('id')->paginate($data['per_page'] ?? 20);

        // ── Enrichissement des lignes (IMEI utilisés + indicateur d'activation) ──
        $ventes->getCollection()->transform(function (Facture $facture) {
            $facture->lignes->each(function ($ligne) {
                $imeiIds = $ligne->imeis_utilises ?? [];
                if (is_string($imeiIds)) {
                    $imeiIds = json_decode($imeiIds, true) ?? [];
                }
                $ligne->setAttribute('nb_imeis', is_array($imeiIds) ? count($imeiIds) : 0);
                $ligne->setAttribute('demande_activation', (bool) ($ligne->produit?->estCarteSim() ?? false));
            });

            $facture->setAttribute('activation_sim_requise', (bool) ($facture->metadata['activation_sim_requise'] ?? false));
            $facture->setAttribute('circuit', $facture->metadata['hors_caisse'] ?? false ? 'HORS_CAISSE' : 'CAISSE');

            return $facture;
        });

        return response()->json([
            'success' => true,
            'data'    => $ventes,
            'meta'    => [
                'agent_dsa_id' => $agentId,
                'total_ventes' => $ventes->total(),
            ],
        ]);
    }
}