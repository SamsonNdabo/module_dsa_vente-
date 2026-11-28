<?php

namespace App\Http\Controllers\Dsa;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Dsa\Concerns\ExigePermission;
use App\Models\Livraison;
use App\Services\CommandeDsaService;
use App\Services\LivraisonDsaService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Commandes DSA. La création passe par la souscription (client + panier + KYC du partenaire) ;
 * la succursale est celle de la zone de l'agent : il n'y a ni assignation ni logisticien.
 */
class CommandeDsaController extends Controller
{
    use ExigePermission;

    public function __construct(
        private CommandeDsaService $service,
        private LivraisonDsaService $livraisons,
    ) {}

    /** GET /dsa/commandes?statut=&client_id=&agent_dsa_id=&q=&recurrente=&du=&au= */
    public function index(Request $request)
    {
        $this->exiger($request, 'dsa.commandes.view');

        return $this->service->commandesVisiblesPour($request->user())
            ->with(['client:id,nom_complet,code_client,telephone', 'succursaleAssignee:id,nom'])
            ->withCount('occurrences')
            ->when($request->filled('statut'), fn ($q) => $q->where('statut', $request->string('statut')))
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $request->integer('client_id')))
            ->when($request->filled('agent_dsa_id'), fn ($q) => $q->where('agent_dsa_id', $request->integer('agent_dsa_id')))
            ->when($request->filled('recurrente'), fn ($q) => $q->where('est_recurrente', $request->boolean('recurrente')))
            ->when($request->filled('q'), fn ($q) => $q->where('reference', 'like', '%'.$request->string('q').'%'))
            ->when($request->filled('du'), fn ($q) => $q->whereDate('date_commande', '>=', $request->date('du')))
            ->when($request->filled('au'), fn ($q) => $q->whereDate('date_commande', '<=', $request->date('au')))
            ->latest('id')
            ->paginate(min($request->integer('per_page', 20), 100));
    }

    /** GET /dsa/commandes/{id} : lignes, occurrences (avec leur livraison) et paiements. */
    public function show(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.commandes.view');

        $commande = $this->service->commandeVisible($request->user(), $id);

        return $commande->load([
            'client:id,nom_complet,code_client,telephone',
            'succursaleAssignee:id,nom',
            'lignes.produit:id,nom,code_barre,gere_imei',
            'occurrences.livraison',
            'paiements',
        ]);
    }

    /**
     * POST /dsa/commandes/{id}/paiement
     *   occurrence_id? (défaut : occurrence en cours), mode_paiement (ESPECES | MOBILE_MONEY | VIREMENT hors-caisse),
     *   montant? (espèces), numero_mobile? (mobile money), caisse_id? (espèces)
     */
    public function payer(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.commandes.payer');

        $data = $request->validate([
            'occurrence_id' => 'nullable|integer',
            'mode_paiement' => ['required', Rule::in(['ESPECES', 'MOBILE_MONEY', 'VIREMENT'])],
            'montant' => 'nullable|numeric|min:0',
            'numero_mobile' => 'nullable|string|max:20',
            'caisse_id' => 'nullable|integer',
        ]);

        $commande = $this->service->commandeVisible($request->user(), $id);

        return response()->json($this->service->payer($commande, $data, $request->user()));
    }

    /** POST /dsa/commandes/{id}/paiement/verifier : confirmation Mobile Money (KelPay). */
    public function verifierPaiement(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.commandes.payer');

        $data = $request->validate(['occurrence_id' => 'nullable|integer']);

        $commande = $this->service->commandeVisible($request->user(), $id);
        $resultat = $this->service->verifierPaiementMobileMoney($commande, $data['occurrence_id'] ?? null, $request->user());

        // Argent reçu mais stock indisponible : conflit à traiter, distinct d'un simple « en attente ».
        return response()->json($resultat, ($resultat['statut'] ?? null) === 'PAYE_STOCK_INDISPONIBLE' ? 409 : 200);
    }

    /** GET /dsa/commandes/{id}/imeis-disponibles?ligne_id= */
    public function imeisDisponibles(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.commandes.preparer');

        $data = $request->validate(['ligne_id' => 'required|integer']);

        $commande = $this->service->commandeVisible($request->user(), $id);

        return response()->json([
            'success' => true,
            'data' => $this->service->imeisDisponibles($commande, $data['ligne_id'], $request->user()),
        ]);
    }

    /** POST /dsa/commandes/{id}/preparation {occurrence_id?, imeis: {ligne_id: [imei_id, ...]}} */
    public function preparer(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.commandes.preparer');

        $data = $request->validate([
            'occurrence_id' => 'nullable|integer',
            'imeis' => 'nullable|array',
            'imeis.*' => 'array',
            'imeis.*.*' => 'integer',
        ]);

        $commande = $this->service->commandeVisible($request->user(), $id);

        return response()->json([
            'success' => true,
            'data' => $this->service->preparer($commande, $data['occurrence_id'] ?? null, $data['imeis'] ?? [], $request->user()),
        ]);
    }

    /** POST /dsa/commandes/{id}/prete {occurrence_id?} */
    public function marquerPrete(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.commandes.preparer');

        $data = $request->validate(['occurrence_id' => 'nullable|integer']);

        $commande = $this->service->commandeVisible($request->user(), $id);

        return response()->json([
            'success' => true,
            'data' => $this->service->marquerPrete($commande, $data['occurrence_id'] ?? null, $request->user()),
        ]);
    }

    /** POST /dsa/commandes/{id}/expedition {occurrence_id?} : domicile / point relais uniquement. */
    public function expedier(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.commandes.preparer');

        $data = $request->validate(['occurrence_id' => 'nullable|integer']);

        $commande = $this->service->commandeVisible($request->user(), $id);

        return response()->json([
            'success' => true,
            'data' => $this->service->expedier($commande, $data['occurrence_id'] ?? null, $request->user()),
        ]);
    }

    /**
     * POST /dsa/commandes/{id}/livraison (multipart) : occurrence_id?, fichiers[] (preuve obligatoire), notes?
     * Remise au client (retrait en magasin) ou livraison : passe par la livraison de l'occurrence (LivraisonDsaService).
     */
    public function livrer(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.livraisons.gerer');

        $request->validate([
            'occurrence_id' => 'nullable|integer',
            'fichiers' => 'required|array|min:1',
            'fichiers.*' => 'file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
            'notes' => 'nullable|string|max:1000',
        ]);

        $commande = $this->service->commandeVisible($request->user(), $id);

        $livraison = $request->filled('occurrence_id')
            ? Livraison::where('commande_id', $commande->id)->where('occurrence_id', $request->integer('occurrence_id'))->first()
            : Livraison::where('commande_id', $commande->id)
                ->whereIn('occurrence_id', $commande->occurrences()->whereNotIn('statut', config('dsa_commandes.terminaux'))->pluck('id'))
                ->orderBy('occurrence_id')
                ->first();

        abort_unless($livraison, 404, 'Aucune livraison en cours pour cette commande.');

        $fichiers = $request->file('fichiers') ?? [];
        if (! is_array($fichiers)) {
            $fichiers = [$fichiers];
        }

        return response()->json([
            'success' => true,
            'data' => $this->livraisons->livrer($livraison, $fichiers, $request->input('notes'), $request->user()),
        ]);
    }

    /** POST /dsa/commandes/{id}/annulation {occurrence_id?, motif} : une occurrence, ou toute la commande si absent. */
    public function annuler(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.commandes.annuler');

        $data = $request->validate([
            'occurrence_id' => 'nullable|integer',
            'motif' => 'required|string|max:500',
        ]);

        $commande = $this->service->commandeVisible($request->user(), $id);

        return response()->json($this->service->annuler($commande, $data['occurrence_id'] ?? null, $data['motif'], $request->user()));
    }
}