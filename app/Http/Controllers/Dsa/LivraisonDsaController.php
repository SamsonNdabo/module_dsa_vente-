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
     *
     * Sans statut : livraisons en attente.
     * Un agent DSA ne voit QUE les livraisons de ses propres commandes
     * (filtre appliqué par LivraisonDsaService::visiblesPour()).
     *
     * ✅ Ajout : chaque livraison expose `necessite_activation` et
     *    `cartes_sim_a_activer` (calculés depuis commande.lignes.produit).
     */
    public function index(Request $request)
    {
        $this->exiger($request, 'dsa.livraisons.view');

        $statut = strtoupper((string) $request->input('statut', 'EN_ATTENTE'));
        $terme  = trim((string) $request->input('q', ''));

        $query = $this->service->visiblesPour($request->user())
            ->with([
                'client:id,nom_complet,code_client,telephone',
                'commande:id,reference,agent_dsa_id,succursale_assignee_id,mode_livraison,total,statut',
                // ✅ Nécessaire pour détecter les cartes SIM dans la liste
                'commande.lignes.produit:id,nom,code_barre,type,gere_imei,devise_id',
            ])
            ->when(
                $statut !== '' && $statut !== 'TOUS',
                fn ($q) => $q->where('statut', $statut)
            )
            ->when(
                $request->filled('occurrence_id'),
                fn ($q) => $q->where('occurrence_id', $request->integer('occurrence_id'))
            )
            ->when(
                $request->filled('commande_id'),
                fn ($q) => $q->where('commande_id', $request->integer('commande_id'))
            )
            ->when($terme !== '', function ($q) use ($terme) {
                $q->where(function ($sub) use ($terme) {
                    $sub->where('reference', 'like', "%{$terme}%")
                        ->orWhere('nom_destinataire', 'like', "%{$terme}%")
                        ->orWhere('telephone_destinataire', 'like', "%{$terme}%");
                });
            });

        $paginator = $query->latest('id')->paginate(min($request->integer('per_page', 20), 100));

        // ✅ Enrichit chaque livraison avec les flags SIM
        $paginator->getCollection()->transform(function ($livraison) {
            $cartesSim = collect($livraison->commande?->lignes ?? [])
                ->filter(fn ($l) => $l->produit?->estCarteSim())
                ->map(fn ($l) => [
                    'ligne_id'    => $l->id,
                    'produit_id'  => $l->produit_id,
                    'produit_nom' => $l->produit->nom,
                    'quantite'    => (int) $l->quantite,
                ])
                ->values()
                ->all();

            $livraison->setAttribute('necessite_activation', ! empty($cartesSim));
            $livraison->setAttribute('cartes_sim_a_activer', $cartesSim);

            return $livraison;
        });

        return $paginator;
    }

    /**
     * GET /dsa/livraisons/{id}
     *
     * Utilise livraisonVisible() : applique le périmètre AVANT le findOrFail
     * (=> 404 si hors périmètre, sans révéler l'existence).
     *
     * ✅ Ajout : `necessite_activation` + `cartes_sim_a_activer` dans data.
     *    `preuves_livraison` et `nombre_preuves` restent identiques.
     */
    public function show(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.livraisons.view');

        $livraison = $this->service->livraisonVisible($request->user(), $id)
            ->load([
                'client:id,nom_complet,code_client,telephone',
                'livreur:id,nom_complet',
                'factures:id,reference,total_ttc,statut,statut_logistique',
                'commande:id,reference,total,statut,statut_logistique,mode_livraison,agent_dsa_id,succursale_assignee_id',
                // ✅ Nécessaire pour détecter les cartes SIM
                'commande.lignes.produit:id,nom,code_barre,type,gere_imei,devise_id',
            ]);

        if ($livraison->occurrence_id) {
            $livraison->setRelation(
                'occurrence',
                CommandeOccurrence::with('commande:id,reference,total,statut,mode_livraison,agent_dsa_id')
                    ->find($livraison->occurrence_id)
            );
        }

        // ✅ Preuves de livraison exposées proprement (inchangé)
        $preuves = collect($livraison->preuve_livraison ?? [])
            ->filter(fn ($chemin) => is_string($chemin) && $chemin !== '')
            ->values()
            ->map(function ($chemin, $index) use ($livraison) {
                return [
                    'index'         => $index,
                    'chemin'        => $chemin,
                    'nom'           => basename($chemin),
                    'url'           => \Illuminate\Support\Facades\Storage::disk('public')->url($chemin),
                    'existe'        => \Illuminate\Support\Facades\Storage::disk('public')->exists($chemin),
                    'download_url'  => url("/dsa/livraisons/{$livraison->id}/preuves/{$index}"),
                ];
            })
            ->all();

        // ✅ Signalement carte SIM (aligné sur livrer())
        $cartesSim = collect($livraison->commande?->lignes ?? [])
            ->filter(fn ($l) => $l->produit?->estCarteSim())
            ->map(fn ($l) => [
                'ligne_id'    => $l->id,
                'produit_id'  => $l->produit_id,
                'produit_nom' => $l->produit->nom,
                'quantite'    => (int) $l->quantite,
            ])
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data'    => array_merge($livraison->toArray(), [
                'preuves_livraison'    => $preuves,
                'nombre_preuves'       => count($preuves),
                // ✅ Nouveaux flags (ajoutés à côté de l'existant)
                'necessite_activation' => ! empty($cartesSim),
                'cartes_sim_a_activer' => $cartesSim,
            ]),
        ]);
    }

    /**
     * POST /dsa/livraisons/{id}/livrer (multipart/form-data)
     *   fichiers[] : preuve(s), obligatoire(s) — notes : optionnel
     *
     * Origine occurrence de commande : stock, IMEI, écritures et statuts sont traités
     * dans le même geste par LivraisonDsaService::livrer().
     *
     * ⚠️ Le contrôle de périmètre est fait AVANT de toucher à la livraison.
     *
     * ✅ Inchangé : les flags SIM étaient déjà renvoyés ici.
     */
    public function livrer(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.livraisons.gerer');

        $livraison = $this->service->livraisonVisible($request->user(), $id);

        $request->validate([
            'fichiers'   => 'required|array|min:1',
            'fichiers.*' => 'file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
            'notes'      => 'nullable|string|max:1000',
        ]);

        $fichiers = $request->file('fichiers') ?? [];
        if (! is_array($fichiers)) {
            $fichiers = [$fichiers];
        }

        $resultat = $this->service->livrer(
            $livraison,
            $fichiers,
            $request->input('notes'),
            $request->user()
        );

        $commande = $livraison->commande()->with('lignes.produit')->first();

        $cartesSim = collect($commande?->lignes ?? [])
            ->filter(fn ($l) => $l->produit?->estCarteSim())
            ->map(fn ($l) => [
                'ligne_id'    => $l->id,
                'produit_id'  => $l->produit_id,
                'produit_nom' => $l->produit->nom,
                'quantite'    => $l->quantite,
            ])
            ->values()
            ->all();

        return response()->json([
            'success'              => true,
            'message'              => 'Livraison clôturée.',
            'data'                 => $resultat,
            'necessite_activation' => ! empty($cartesSim),
            'cartes_sim_a_activer' => $cartesSim,
        ]);
    }

    /**
     * GET /dsa/livraisons/{id}/preuves/{index}
     *
     * Téléchargement d'une preuve : périmètre vérifié avant lecture du fichier.
     */
    public function telechargerPreuve(Request $request, int $id, int $index)
    {
        $this->exiger($request, 'dsa.livraisons.view');

        $livraison = $this->service->livraisonVisible($request->user(), $id);

        $preuve = $this->service->telechargerPreuve($livraison, $index);

        return response()->download($preuve['path'], $preuve['nom_original'], [
            'Content-Type'  => $preuve['mime_type'],
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * GET /dsa/factures/{id}/livraison
     *
     * Retourne la facture + sa livraison éventuelle.
     *
     * ⚠️ Vérification du périmètre :
     *   - si la facture a une livraison → exigerAcces() sur la livraison
     *   - sinon → vérifier que la facture relève bien du périmètre de l'agent
     */
    public function pourFacture(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.livraisons.view');

        $facture = Facture::with([
            'livraison.commande:id,reference,agent_dsa_id,succursale_assignee_id',
        ])->findOrFail($id);

        if ($facture->livraison) {
            $this->service->exigerAcces($facture->livraison, $request->user());
        } else {
            $this->exigerAccesFacture($facture, $request->user());
        }

        return response()->json([
            'success' => true,
            'data' => [
                'facture' => [
                    'id'                 => $facture->id,
                    'reference'          => $facture->reference,
                    'statut'             => $facture->statut,
                    'statut_logistique'  => $facture->statut_logistique,
                ],
                'livraison' => $facture->livraison,
            ],
        ]);
    }

    /* ═══════════════════════════════════════════════════════════
       GARDE-FOUS INTERNES
       ═══════════════════════════════════════════════════════════ */

    /**
     * Vérifie qu'une facture SANS livraison relève bien du périmètre de l'utilisateur.
     * - SUPER_ADMIN / permission globale : OK
     * - Agent DSA : la facture doit être liée à une commande dont agent_dsa_id = agent.id
     * - Superviseur / Chef d'agence : la facture doit être rattachée à sa succursale
     * - Sinon : 403
     */
    private function exigerAccesFacture(Facture $facture, $user): void
    {
        if ($user->hasRole(['SUPER_ADMIN']) || $user->hasPermission('dsa.livraisons.superviser')) {
            return;
        }

        $agent = $user->agentDsa;

        if ($agent) {
            if (! $agent->estActif()) {
                abort(403, "Votre profil agent n'est pas actif.");
            }

            $agentIdCommande = $facture->commande?->agent_dsa_id;
            if ((int) $agentIdCommande !== (int) $agent->id) {
                abort(404, 'Facture introuvable.');
            }

            return;
        }

        if ($user->hasRole(['SUPERVISEUR', 'CHEF_AGENCE']) && $user->succursale_id) {
            $succursaleFacture = $facture->commande?->succursale_assignee_id ?? $facture->succursale_id;
            if ((int) $succursaleFacture !== (int) $user->succursale_id) {
                abort(404, 'Facture introuvable.');
            }

            return;
        }

        abort(404, 'Facture introuvable.');
    }
}