<?php

namespace App\Http\Controllers\Dsa;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Dsa\Concerns\ExigePermission;
use App\Models\ActivationSim;
use App\Models\Client;
use App\Models\CommandeClient;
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
            // ✅ nouveau filtre : lister les SIM d'une commande
            ->when($request->filled('commande_id'), fn ($q) => $q->where('commande_id', $request->integer('commande_id')))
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
                'a_preuve'             => (bool) $activation->preuve_fichier_ref,
                'preuve_url'           => $activation->preuve_fichier_ref
                    ? url("/api/dsa/activations-sim/{$activation->id}/preuve")
                    : null,
                'preuve_mime_type'     => $activation->preuve_mime_type,
                'preuve_taille_octets' => $activation->preuve_taille_octets,
            ]),
        ]);
    }

    public function store(Request $request)
    {
        $this->exiger($request, 'dsa.sim.gerer');

        $data = $request->validate([
            'client_id'          => 'required|integer|exists:clients,id',
            'numero_telephone'   => 'required|string|max:20',
            'date'               => 'required|date|before_or_equal:today',
            'statut'             => ['required', Rule::in(ActivationSim::STATUTS)],
            'produit_id'         => 'nullable|integer|exists:produit,id',
            'facture_id'         => 'nullable|integer|exists:factures,id',
            'ligne_facture_id'   => 'nullable|integer|exists:ligne_factures,id',
            // ✅ nouveau : rattachement commande
            'commande_id'        => 'nullable|integer|exists:commandes,id',
            'ligne_commande_id'  => 'nullable|integer|exists:lignes_commande,id',
        ]);

        $activation = $this->service->enregistrer(
            Client::findOrFail($data['client_id']),
            $data,
            $request->user(),
            [
                'produit_id'        => $data['produit_id'] ?? null,
                'facture_id'        => $data['facture_id'] ?? null,
                'ligne_facture_id'  => $data['ligne_facture_id'] ?? null,
                'commande_id'       => $data['commande_id'] ?? null,
                'ligne_commande_id' => $data['ligne_commande_id'] ?? null,
            ]
        );

        return response()->json(['success' => true, 'data' => $activation], 201);
    }

    public function activer(Request $request)
    {
        $this->exiger($request, 'dsa.sim.gerer');

        $data = $request->validate([
            'client_id'         => 'nullable|integer|exists:clients,id',
            'facture_id'        => 'nullable|integer|exists:factures,id',
            'commande_id'       => 'nullable|integer|exists:commandes,id',
            'ligne_commande_id' => 'nullable|integer|exists:lignes_commande,id',
            'produit_id'        => 'nullable|integer|exists:produit,id',
            'numero_telephone'  => 'required|string|max:20',
            'date'              => 'nullable|date|before_or_equal:today',
            'notes'             => 'nullable|string|max:1000',
            'preuve'            => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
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

    public function changerStatut(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.sim.gerer');

        $activation = ActivationSim::visiblePour($request->user())->findOrFail($id);

        $data = $request->validate([
            'statut' => ['required', Rule::in(ActivationSim::STATUTS)],
            'date'   => 'nullable|date|before_or_equal:today',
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

    /* ═══════════════════════════════════════════════════════════
       FACTURE (existant)
       ═══════════════════════════════════════════════════════════ */

    public function cartesARenseigner(Request $request, int $factureId)
    {
        $this->exiger($request, 'dsa.sim.view');

        $facture = Facture::findOrFail($factureId);

        return response()->json([
            'success' => true,
            'data' => $this->service->cartesAttenduesPourFacture($facture),
        ]);
    }

    public function renseignerCartes(Request $request, int $factureId)
    {
        $this->exiger($request, 'dsa.sim.gerer');

        $facture = Facture::findOrFail($factureId);

        $data = $request->validate([
            'lignes' => 'required|array|min:1',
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

    /* ═══════════════════════════════════════════════════════════
       COMMANDE (nouveau)
       ═══════════════════════════════════════════════════════════ */

    public function cartesARenseignerCommande(Request $request, int $commandeId)
    {
        $this->exiger($request, 'dsa.sim.view');

        $commande = CommandeClient::findOrFail($commandeId);

        return response()->json([
            'success' => true,
            'data' => $this->service->cartesAttenduesPourCommande($commande),
        ]);
    }

    public function renseignerCartesCommande(Request $request, int $commandeId)
    {
        $this->exiger($request, 'dsa.sim.gerer');

        $commande = CommandeClient::findOrFail($commandeId);

        $data = $request->validate([
            'lignes' => 'required|array|min:1',
            'lignes.*.ligne_commande_id' => 'required|integer|exists:lignes_commande,id',
            'lignes.*.cartes' => 'required|array|min:1',
            'lignes.*.cartes.*.numero_telephone' => 'required|string|max:20',
            'lignes.*.cartes.*.date' => 'required|date|before_or_equal:today',
            'lignes.*.cartes.*.statut' => ['required', Rule::in(ActivationSim::STATUTS)],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->service->renseignerCartesPourCommande($commande, $data, $request->user()),
        ]);
    }
}