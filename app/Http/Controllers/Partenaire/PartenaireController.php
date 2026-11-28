<?php

namespace App\Http\Controllers\Partenaire;

use App\Http\Controllers\Controller;
use App\Models\Partenaire\Partenaire;
use App\Models\Partenaire\PartenaireProduit;
use App\Models\Produit;
use App\Models\ProduitEpargne;
use App\Services\Partenaire\PartenaireService;
use App\Services\Partenaire\PartenaireExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Exception;

class PartenaireController extends Controller
{
    public function __construct(
        private PartenaireService $service,
        private PartenaireExportService $exportService
    ) {
        // Middleware géré dans routes/api.php
    }

    // ═════════════════════════════════════════════════════════════
    // 1. CRUD PARTENAIRE
    // ═════════════════════════════════════════════════════════════

    public function index(Request $request)
    {
        $filtres = $request->only(['statut', 'type_partenaire', 'search']);

        $partenaires = $this->service->filtrerPartenaires($filtres)
            ->withCount('catalogue')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data'    => $partenaires,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'code'            => 'required|string|max:30|unique:partenaires,code',
            'nom'             => 'required|string|max:150',
            'nom_contact'     => 'nullable|string|max:150',
            'type_partenaire' => 'required|in:BANQUE,IMF,MOBILE_MONEY,ASSURANCE,COMMERCIAL,AUTRE',
            'email'           => 'required|email|max:150',
            'telephone'       => 'nullable|string|max:20',

            'logo'            => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'produits'        => 'nullable|array',
            'produits.*.id_produit'        => 'required|integer',
            'produits.*.type_produit'      => 'required|in:STOCK,EPARGNE',
            'produits.*.prix_specifique'   => 'nullable|numeric|min:0',
            'produits.*.commission_type'   => 'nullable|in:FIXE,POURCENTAGE',
            'produits.*.commission_valeur' => 'nullable|numeric|min:0',
        ]);

        try {
            $partenaire = $this->service->creerPartenaire($data, Auth::user());

            return response()->json([
                'success'    => true,
                'message'    => 'Partenaire créé avec succès.',
                'partenaire' => $partenaire,
            ], 201);

        } catch (Exception $e) {
            Log::error('Erreur création partenaire', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'error'   => $e->getMessage(),
            ], 422);
        }
    }

    public function show(Partenaire $partenaire)
    {
        $dashboard = $this->service->dashboard($partenaire->id);

        return response()->json([
            'success'    => true,
            'partenaire' => $partenaire,
            'dashboard'  => $dashboard,
        ]);
    }

    public function update(Request $request, Partenaire $partenaire)
    {
        $data = $request->validate([
            'nom'             => 'sometimes|string|max:150',
            'nom_contact'     => 'nullable|string|max:150',
            'type_partenaire' => 'sometimes|in:BANQUE,IMF,MOBILE_MONEY,ASSURANCE,COMMERCIAL,AUTRE',
            'email'           => 'sometimes|email|max:150',
            'telephone'       => 'nullable|string|max:20',
            'logo'            => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        try {
            $partenaire = $this->service->mettreAJourPartenaire($partenaire, $data);

            return response()->json([
                'success'    => true,
                'message'    => 'Partenaire mis à jour.',
                'partenaire' => $partenaire,
            ]);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'error'   => $e->getMessage(),
            ], 422);
        }
    }

    public function changerStatut(Request $request, Partenaire $partenaire)
    {
        $request->validate([
            'statut' => 'required|in:ACTIF,INACTIF,SUSPENDU',
        ]);

        try {
            $partenaire = $this->service->changerStatut($partenaire, $request->statut);

            return response()->json([
                'success'    => true,
                'message'    => "Statut changé en {$partenaire->statut}.",
                'partenaire' => $partenaire,
            ]);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'error'   => $e->getMessage(),
            ], 422);
        }
    }

    // ═════════════════════════════════════════════════════════════
    // 2. DASHBOARD & STATISTIQUES
    // ═════════════════════════════════════════════════════════════

    public function dashboard(Partenaire $partenaire)
    {
        $stats = $this->service->dashboard($partenaire->id);

        return response()->json([
            'success' => true,
            'data'    => $stats,
        ]);
    }

    public function statistiquesCampagne(Partenaire $partenaire, int $idCampagne)
    {
        try {
            $stats = $this->service->statistiquesCampagne($partenaire->id, $idCampagne);

            return response()->json([
                'success' => true,
                'data'    => $stats,
            ]);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'error'   => $e->getMessage(),
            ], 404);
        }
    }

    // ═════════════════════════════════════════════════════════════
    // 3. SUIVI MÉTIER
    // ═════════════════════════════════════════════════════════════

    public function suiviProduits(Partenaire $partenaire)
    {
        $produits = $this->service->suiviProduits($partenaire->id);

        return response()->json([
            'success' => true,
            'data'    => $produits,
        ]);
    }

    public function suiviAgents(Partenaire $partenaire)
    {
        $agents = $this->service->suiviAgents($partenaire->id);

        return response()->json([
            'success' => true,
            'data'    => $agents,
        ]);
    }

    // ═════════════════════════════════════════════════════════════
    // 4. ✨ NOUVEAU : RAPPORT COMPLET
    // ═════════════════════════════════════════════════════════════

    /**
     * GET /api/partenaires/{partenaire}/rapport
     * GET /api/partenaires/{partenaire}/rapport?date_debut=...&date_fin=...
     */
    public function rapport(Request $request, Partenaire $partenaire)
    {
        $request->validate([
            'date_debut' => 'nullable|date',
            'date_fin'   => 'nullable|date|after_or_equal:date_debut',
        ]);

        try {
            $rapport = $this->exportService->construireRapport(
                $partenaire->id,
                $request->input('date_debut'),
                $request->input('date_fin')
            );

            return response()->json([
                'success' => true,
                'data'    => $rapport,
            ]);

        } catch (Exception $e) {
            Log::error('Erreur génération rapport partenaire', [
                'partenaire_id' => $partenaire->id,
                'message'       => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // ═════════════════════════════════════════════════════════════
    // 5. ✨ NOUVEAU : EXPORT Excel / JSON
    // ═════════════════════════════════════════════════════════════

    /**
     * GET /api/partenaires/{partenaire}/export?format=xlsx|json
     * GET /api/partenaires/{partenaire}/export?format=xlsx&date_debut=...&date_fin=...
     */
    public function export(Request $request, Partenaire $partenaire)
    {
        $request->validate([
            'date_debut' => 'nullable|date',
            'date_fin'   => 'nullable|date|after_or_equal:date_debut',
            'format'     => 'nullable|in:xlsx,json',
        ]);

        $format = $request->input('format', 'xlsx');

        if (!in_array($format, ['xlsx', 'json'])) {
            return response()->json([
                'success' => false,
                'error'   => 'Format non supporté. Utilisez xlsx ou json.',
            ], 422);
        }

        try {
            $dateDebut = $request->input('date_debut');
            $dateFin   = $request->input('date_fin');

            if ($format === 'json') {
                return response()->json([
                    'success' => true,
                    'data'    => $this->exportService->construireRapport(
                        $partenaire->id,
                        $dateDebut,
                        $dateFin
                    ),
                ]);
            }

            return $this->exportService->exporterExcel($partenaire, $dateDebut, $dateFin);

        } catch (Exception $e) {
            Log::error('Erreur export partenaire', [
                'partenaire_id' => $partenaire->id,
                'format'        => $format,
                'message'       => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // ═════════════════════════════════════════════════════════════
    // 6. RAPPROCHEMENT FINANCIER
    // ═════════════════════════════════════════════════════════════

    public function rapprochements(Partenaire $partenaire)
    {
        $enEcart = $this->service->rapprochementsEnEcart($partenaire->id);

        return response()->json([
            'success' => true,
            'data'    => $enEcart,
        ]);
    }

    public function creerRapprochement(Request $request, Partenaire $partenaire)
    {
        $data = $request->validate([
            'periode_debut'    => 'required|date',
            'periode_fin'      => 'required|date|after_or_equal:periode_debut',
            'montant_confirme' => 'required|numeric|min:0',
            'commentaire'      => 'nullable|string|max:500',
        ]);

        try {
            $rapprochement = $this->service->creerRapprochement(
                $partenaire->id,
                $data['periode_debut'],
                $data['periode_fin'],
                (float) $data['montant_confirme'],
                $data['commentaire'] ?? null
            );

            return response()->json([
                'success'       => true,
                'message'       => 'Rapprochement enregistré.',
                'rapprochement' => $rapprochement,
            ], 201);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'error'   => $e->getMessage(),
            ], 422);
        }
    }

    // ═════════════════════════════════════════════════════════════
    // 7. CATALOGUE PRODUITS
    // ═════════════════════════════════════════════════════════════

    public function catalogue(Partenaire $partenaire)
    {
        $catalogue = $this->service->getCataloguePartenaire($partenaire->id);

        return response()->json([
            'success' => true,
            'data'    => $catalogue,
        ]);
    }

    public function catalogueDisponible(Partenaire $partenaire)
    {
        $disponibles = $this->service->getProduitsDisponibles($partenaire->id);

        return response()->json([
            'success' => true,
            'data'    => $disponibles,
        ]);
    }

    public function associerProduit(Request $request, Partenaire $partenaire)
    {
        $data = $request->validate([
            'type_produit'         => 'required|in:STOCK,EPARGNE',
            'id_produit'           => 'required|integer',
            'prix_specifique'      => 'nullable|numeric|min:0',
            'commission_specifique'=> 'nullable|numeric|min:0',
        ]);

        try {
            $produit = $data['type_produit'] === 'STOCK'
                ? Produit::findOrFail($data['id_produit'])
                : ProduitEpargne::findOrFail($data['id_produit']);

            $partenaire->catalogue()->updateOrCreate(
                [
                    'id_produit'   => $produit->id,
                    'type_produit' => $data['type_produit'],
                ],
                [
                    'actif'                 => true,
                    'prix_specifique'       => $data['prix_specifique'] ?? null,
                    'commission_specifique' => $data['commission_specifique'] ?? null,
                    'date_ajout'            => now(),
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Produit ajouté au catalogue.',
            ], 201);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'error'   => $e->getMessage(),
            ], 422);
        }
    }

    public function retirerProduit(Partenaire $partenaire, $idProduitPivot)
    {
        try {
            PartenaireProduit::where('id_partenaire', $partenaire->id)
                ->where('id', $idProduitPivot)
                ->delete();

            return response()->json([
                'success' => true,
                'message' => 'Produit retiré du catalogue.',
            ]);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'error'   => $e->getMessage(),
            ], 422);
        }
    }
}