<?php

namespace App\Http\Controllers\Dsa;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Dsa\Concerns\ExigePermission;
use App\Models\ActivationSim;
use App\Models\Client;
use App\Models\Facture;
use App\Services\ActivationSimService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ActivationSimController extends Controller
{
    use ExigePermission;

    public function __construct(private ActivationSimService $service) {}

    public function index(Request $request)
    {
        $this->exiger($request, 'dsa.sim.view');

        return ActivationSim::visiblePour($request->user())
            ->with('client:id,code_client,nom_complet')
            ->when($request->filled('statut'), fn ($q) => $q->where('statut', $request->string('statut')))
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $request->integer('client_id')))
            ->when($request->filled('numero'), function ($q) use ($request) {
                $chiffres = preg_replace('/\D/', '', (string) $request->string('numero'));
                $q->where('numero_telephone', 'like', '%'.$chiffres.'%');
            })
            ->latest('id')
            ->paginate(min($request->integer('per_page', 20), 100));
    }

    public function show(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.sim.view');

        $activation = ActivationSim::visiblePour($request->user())
            ->with(['client', 'produit:id,nom'])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data'    => array_merge($activation->toArray(), [
                'a_preuve'            => (bool) $activation->preuve_fichier_ref,
                'preuve_url'          => $activation->preuve_fichier_ref
                    ? url("/api/dsa/activations-sim/{$activation->id}/preuve")
                    : null,
                'preuve_mime_type'    => $activation->preuve_mime_type,
                'preuve_taille_octets'=> $activation->preuve_taille_octets,
            ]),
        ]);
    }

    /**
     * Enregistrement manuel d'une carte à la souscription (sans preuve).
     * Le statut peut être ACTIVE ou DESACTIVE ; la preuve se joint ensuite.
     */
    public function store(Request $request)
    {
        $this->exiger($request, 'dsa.sim.gerer');

        $data = $request->validate([
            'client_id' => 'required|integer|exists:clients,id',
            'numero_telephone' => 'required|string|max:20',
            'date' => 'required|date|before_or_equal:today',
            'statut' => ['required', Rule::in(ActivationSim::STATUTS)],
            // ✅ `produit` (singulier) — conforme au dump SQL
            'produit_id' => 'nullable|integer|exists:produit,id',
            'facture_id' => 'nullable|integer|exists:factures,id',
            // ⚠️ À confirmer avec `SHOW TABLES LIKE '%facture%';`
            'ligne_facture_id' => 'nullable|integer|exists:ligne_factures,id',
        ]);

        // Les liens (produit/facture/ligne) sont renseignés par le système,
        // jamais saisis directement par l'agent : on les ignore ici.
        $activation = $this->service->enregistrer(
            Client::findOrFail($data['client_id']),
            $data,
            $request->user()
        );

        return response()->json(['success' => true, 'data' => $activation], 201);
    }

    /**
     * Activation explicite AVEC PREUVE obligatoire (photo / fichier opérateur).
     *
     * POST activations-sim/activer
     * multipart/form-data :
     *  - client_id (ou facture_id / commande_id)
     *  - produit_id (obligatoire si la carte n'existe pas encore)
     *  - numero_telephone
     *  - date (optionnel, défaut aujourd'hui)
     *  - notes (optionnel)
     *  - preuve (fichier obligatoire : jpg, png, pdf…)
     */
    public function activer(Request $request)
    {
        $this->exiger($request, 'dsa.sim.gerer');

        $data = $request->validate([
            'client_id' => 'nullable|integer|exists:clients,id',
            'facture_id' => 'nullable|integer|exists:factures,id',
            // ✅ CORRIGÉ : `commandes` au lieu de `commande_clients`
            'commande_id' => 'nullable|integer|exists:commandes,id',
            // ✅ `produit` (singulier)
            'produit_id' => 'nullable|integer|exists:produit,id',
            'numero_telephone' => 'required|string|max:20',
            'date' => 'nullable|date|before_or_equal:today',
            'notes' => 'nullable|string|max:1000',
            'preuve' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
        ]);

        if (! $request->hasFile('preuve')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'preuve' => 'La preuve (photo / fichier opérateur) est obligatoire pour activer une carte.',
            ]);
        }

        $activation = $this->service->activer(
            $data,
            $request->file('preuve'),
            $request->user()
        );

        return response()->json(['success' => true, 'data' => $activation], 201);
    }

    /**
     * Joindre (ou remplacer) la preuve d'une carte déjà enregistrée.
     *
     * POST activations-sim/{id}/preuve
     * multipart/form-data : preuve (fichier obligatoire)
     */
    public function joindrePreuve(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.sim.gerer');

        $activation = ActivationSim::visiblePour($request->user())->findOrFail($id);

        $request->validate([
            'preuve' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
        ]);

        $activation = $this->service->joindrePreuve(
            $activation,
            $request->file('preuve'),
            $request->user()
        );

        return response()->json(['success' => true, 'data' => $activation]);
    }

    /**
     * Télécharger la preuve d'une carte.
     *
     * GET activations-sim/{id}/preuve
     */
    public function telechargerPreuve(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.sim.view');

        $activation = ActivationSim::visiblePour($request->user())->findOrFail($id);

        $preuve = $this->service->telechargerPreuve($activation);

        return response()->download(
            $preuve['path'],
            $preuve['nom_original'],
            ['Content-Type' => $preuve['mime_type']]
        );
    }

    /**
     * Activer ou désactiver une carte existante.
     *
     * POST activations-sim/{id}/statut {statut: ACTIVE|DESACTIVE, date?}
     *
     * NB : le passage à ACTIVE exige qu'une preuve existe déjà ;
     *      sinon utiliser activer() ou joindrePreuve() d'abord.
     */
    public function changerStatut(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.sim.gerer');

        $activation = ActivationSim::visiblePour($request->user())->findOrFail($id);

        $data = $request->validate([
            'statut' => ['required', Rule::in(ActivationSim::STATUTS)],
            'date' => 'nullable|date|before_or_equal:today',
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->service->changerStatut(
                $activation,
                $data['statut'],
                $data['date'] ?? null,
                $request->user()
            ),
        ]);
    }

    /**
     * Supprimer une activation (réservé admin — à protéger côté permission).
     *
     * DELETE activations-sim/{id}
     */
    public function destroy(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.sim.supprimer');

        $activation = ActivationSim::visiblePour($request->user())->findOrFail($id);

        $this->service->supprimer($activation, $request->user());

        return response()->json(['success' => true]);
    }

    public function stats(Request $request)
    {
        $this->exiger($request, 'dsa.sim.view');

        $base = ActivationSim::visiblePour($request->user());

        return response()->json([
            'success' => true,
            'data' => [
                'activees'    => (clone $base)->where('statut', ActivationSim::STATUT_ACTIVE)->count(),
                'desactivees' => (clone $base)->where('statut', ActivationSim::STATUT_DESACTIVE)->count(),
                'total'       => (clone $base)->count(),
                'ce_mois'     => (clone $base)->where('statut', ActivationSim::STATUT_ACTIVE)
                                                ->whereMonth('date_statut', now()->month)
                                                ->whereYear('date_statut', now()->year)
                                                ->count(),
            ],
        ]);
    }

    /**
     * GET /dsa/activations-sim/cartes-a-renseigner/{facture_id}
     * Retourne la structure préremplie pour le formulaire SIM.
     */
    public function cartesARenseigner(Request $request, int $factureId)
    {
        $this->exiger($request, 'dsa.sim.view');

        $facture = Facture::findOrFail($factureId);

        return response()->json([
            'success' => true,
            'data' => $this->service->cartesAttenduesPourFacture($facture),
        ]);
    }

    /**
     * POST /dsa/activations-sim/renseigner/{facture_id}
     * Body : { lignes: [{ ligne_facture_id, cartes: [{numero_telephone, date, statut}] }] }
     */
    public function renseignerCartes(Request $request, int $factureId)
    {
        $this->exiger($request, 'dsa.sim.gerer');

        $facture = Facture::findOrFail($factureId);

        $data = $request->validate([
            'lignes' => 'required|array|min:1',
            // ⚠️ À confirmer avec `SHOW TABLES LIKE '%facture%';`
            'lignes.*.ligne_facture_id' => 'required|integer|exists:ligne_factures,id',
            'lignes.*.cartes' => 'required|array|min:1',
            'lignes.*.cartes.*.numero_telephone' => 'required|string|max:20',
            'lignes.*.cartes.*.date' => 'required|date|before_or_equal:today',
            'lignes.*.cartes.*.statut' => ['required', Rule::in(ActivationSim::STATUTS)],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->service->renseignerCartesPourFacture($facture, $data, $request->user()),
        ]);
    }
}