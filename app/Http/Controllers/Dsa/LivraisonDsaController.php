<?php

namespace App\Http\Controllers\Dsa;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Dsa\Concerns\ExigePermission;
use App\Models\Facture;
use App\Models\Livraison;
use App\Services\LivraisonDsaService;
use Illuminate\Http\Request;

class LivraisonDsaController extends Controller
{
    use ExigePermission;

    public function __construct(private LivraisonDsaService $service) {}

    /**
     * GET /dsa/livraisons
     * Liste paginée des livraisons, filtrable.
     */
    public function index(Request $request)
    {
        $this->exiger($request, 'dsa.livraisons.view');

        $query = $this->service->enAttentePour($request->user());

        if ($request->filled('statut')) {
            $query = Livraison::query()
                ->when($request->filled('statut'), fn ($q) => $q->where('statut', $request->string('statut')))
                ->when($request->user()->agentDsa?->succursale_id, function ($q) use ($request) {
                    $q->where('succursale_id', $request->user()->agentDsa->succursale_id);
                })
                ->with(['client:id,nom_complet,code_client,telephone']);
        }

        if ($request->filled('q')) {
            $q = $request->string('q');
            $query->where(function ($sub) use ($q) {
                $sub->where('reference', 'like', "%{$q}%")
                    ->orWhere('nom_destinataire', 'like', "%{$q}%");
            });
        }

        return $query->latest('id')->paginate(min($request->integer('per_page', 20), 100));
    }

    /**
     * GET /dsa/livraisons/{id}
     */
    public function show(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.livraisons.view');

        return Livraison::with([
            'client:id,nom_complet,code_client,telephone',
            'livreur:id,nom_complet',
            'factures:id,reference,total_ttc,statut,statut_logistique',
        ])->findOrFail($id);
    }

    /**
     * POST /dsa/livraisons/{id}/livrer (multipart/form-data)
     * Body :
     *   - fichiers[] : file (requis, multiples)
     *   - notes      : string (optionnel)
     */
    public function livrer(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.livraisons.gerer');

        $livraison = Livraison::findOrFail($id);

        $request->validate([
            'fichiers'   => 'required|array|min:1',
            'fichiers.*' => 'file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
            'notes'      => 'nullable|string|max:1000',
        ]);

        $fichiers = $request->file('fichiers') ?? [];
        if (!is_array($fichiers)) $fichiers = [$fichiers];

        return response()->json([
            'success' => true,
            'data'    => $this->service->livrer(
                $livraison,
                $fichiers,
                $request->input('notes'),
                $request->user()
            ),
        ]);
    }

    /**
     * GET /dsa/livraisons/{id}/preuves/{index}
     */
    public function telechargerPreuve(Request $request, int $id, int $index)
    {
        $this->exiger($request, 'dsa.livraisons.view');

        $livraison = Livraison::findOrFail($id);
        $preuve = $this->service->telechargerPreuve($livraison, $index);

        return response()->download(
            $preuve['path'],
            $preuve['nom_original'],
            ['Content-Type' => $preuve['mime_type']]
        );
    }

    /**
     * GET /dsa/factures/{id}/livraison
     * Retourne la livraison liée à une facture (ou null).
     */
    public function pourFacture(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.livraisons.view');

        $facture = Facture::with('livraison')->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => [
                'facture' => [
                    'id' => $facture->id,
                    'reference' => $facture->reference,
                    'statut' => $facture->statut,
                    'statut_logistique' => $facture->statut_logistique,
                ],
                'livraison' => $facture->livraison,
            ],
        ]);
    }
}