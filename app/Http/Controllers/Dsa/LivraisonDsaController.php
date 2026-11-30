<?php

namespace App\Http\Controllers\Dsa;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Dsa\Concerns\ExigePermission;
use App\Models\CommandeOccurrence;
use App\Models\Facture;
use App\Models\Livraison;
use App\Services\LivraisonDsaService;
use Illuminate\Http\Request;

class LivraisonDsaController extends Controller
{
    use ExigePermission;

    public function __construct(private LivraisonDsaService $service) {}

    /**
     * GET /dsa/livraisons?statut=EN_ATTENTE|LIVREE|...|TOUS&q=&occurrence_id=
     * Sans statut : livraisons en attente. Un agent ne voit que la succursale de sa zone.
     */
    public function index(Request $request)
    {
        $this->exiger($request, 'dsa.livraisons.view');

        $statut = strtoupper((string) $request->input('statut', 'EN_ATTENTE'));
        $terme = trim((string) $request->input('q', ''));

        $query = $this->service->visiblesPour($request->user())
            ->with(['client:id,nom_complet,code_client,telephone'])
            ->when($statut !== '' && $statut !== 'TOUS', fn ($q) => $q->where('statut', $statut))
            ->when($request->filled('occurrence_id'), fn ($q) => $q->where('occurrence_id', $request->integer('occurrence_id')))
            ->when($terme !== '', function ($q) use ($terme) {
                $q->where(function ($sub) use ($terme) {
                    $sub->where('reference', 'like', "%{$terme}%")
                        ->orWhere('nom_destinataire', 'like', "%{$terme}%");
                });
            });

        return $query->latest('id')->paginate(min($request->integer('per_page', 20), 100));
    }

    /** GET /dsa/livraisons/{id} */
    public function show(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.livraisons.view');

        $livraison = Livraison::with([
            'client:id,nom_complet,code_client,telephone',
            'livreur:id,nom_complet',
            'factures:id,reference,total_ttc,statut,statut_logistique',
        ])->findOrFail($id);

        $this->service->exigerAcces($livraison, $request->user());

        if ($livraison->occurrence_id) {
            $livraison->setRelation(
                'occurrence',
                CommandeOccurrence::with('commande:id,reference,total,statut,mode_livraison')->find($livraison->occurrence_id)
            );
        }

        return $livraison;
    }

    /**
     * POST /dsa/livraisons/{id}/livrer (multipart/form-data)
     *   fichiers[] : preuve(s), obligatoire(s) — notes : optionnel
     * Origine occurrence de commande : stock, IMEI, écritures et statuts sont traités dans le même geste.
     */
    public function livrer(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.livraisons.gerer');

        $livraison = Livraison::findOrFail($id);

        $request->validate([
            'fichiers' => 'required|array|min:1',
            'fichiers.*' => 'file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
            'notes' => 'nullable|string|max:1000',
        ]);

        $fichiers = $request->file('fichiers') ?? [];
        if (! is_array($fichiers)) {
            $fichiers = [$fichiers];
        }

        return response()->json([
            'success' => true,
            'data' => $this->service->livrer($livraison, $fichiers, $request->input('notes'), $request->user()),
        ]);
    }

    /** GET /dsa/livraisons/{id}/preuves/{index} */
    public function telechargerPreuve(Request $request, int $id, int $index)
    {
        $this->exiger($request, 'dsa.livraisons.view');

        $livraison = Livraison::findOrFail($id);
        $this->service->exigerAcces($livraison, $request->user());

        $preuve = $this->service->telechargerPreuve($livraison, $index);

        return response()->download($preuve['path'], $preuve['nom_original'], [
            'Content-Type' => $preuve['mime_type'],
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** GET /dsa/factures/{id}/livraison */
    public function pourFacture(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.livraisons.view');

        $facture = Facture::with('livraison')->findOrFail($id);

        if ($facture->livraison) {
            $this->service->exigerAcces($facture->livraison, $request->user());
        }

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