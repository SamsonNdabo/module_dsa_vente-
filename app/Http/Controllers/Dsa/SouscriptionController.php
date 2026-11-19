<?php

namespace App\Http\Controllers\Dsa;

use App\DTO\SouscriptionRequest;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Dsa\Concerns\ExigePermission;
use App\Http\Requests\Dsa\SouscriptionClientRequest;
use App\Models\Client;
use App\Models\Partenaire\PartenaireProduit;
use App\Models\Produit;
use App\Models\ProduitEpargne;
use App\Models\StockSuccursale;
use App\Services\Souscription\SouscriptionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SouscriptionController extends Controller
{
    use ExigePermission;

    public function __construct(private SouscriptionService $service) {}

    /** POST /api/dsa/souscriptions */
    public function store(SouscriptionClientRequest $request)
    {
        $this->exiger($request, 'dsa.souscriptions.creer');

        $dto = SouscriptionRequest::fromArray($request->validated());

        return response()->json([
            'success' => true,
            'data' => $this->service->souscrire($dto, $request->user()),
        ], 201);
    }

    /**
     * POST /api/dsa/souscriptions/{id}/finaliser
     * Erreurs métier (ValidationException, SouscriptionException) : 422. Toute autre exception est journalisée
     * par Laravel et renvoyée sans détail interne.
     */
    public function finaliser(Request $request, int $id)
    {
        $this->exiger($request, 'dsa.souscriptions.creer');

        $data = $request->validate([
            'mode_paiement' => 'nullable|string|in:ESPECES,MOBILE_MONEY,VIREMENT',
            'montant' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:500',
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->service->finaliserVente(
                factureId: $id,
                modePaiement: $data['mode_paiement'] ?? 'ESPECES',
                montant: isset($data['montant']) ? (float) $data['montant'] : null,
                notes: $data['notes'] ?? null,
                auteur: $request->user(),
            ),
        ]);
    }

    /**
     * GET /api/dsa/clients/{clientId}/souscriptions-eligibles
     *     ?type_produit=STOCK|EPARGNE&id_produit=X   (optionnel : évalue le KYC exigé par le partenaire du produit)
     */
    public function eligibles(Request $request, int $clientId)
    {
        $this->exiger($request, 'dsa.souscriptions.view');

        $data = $request->validate([
            'type_produit' => 'nullable|in:STOCK,EPARGNE|required_with:id_produit',
            'id_produit' => 'nullable|integer|required_with:type_produit',
        ]);

        $client = Client::findOrFail($clientId);

        $reponse = [
            'success' => true,
            'client' => [
                'id' => $client->id,
                'nom_complet' => $client->nom_complet,
                'code_client' => $client->code_client,
                'kyc_statut' => $client->kyc_statut,
            ],
            'kyc_statut' => $client->kyc_statut,
        ];

        if (! empty($data['id_produit'])) {
            $partenaireId = $this->service->resoudrePartenaire($data['type_produit'], (int) $data['id_produit'], null);
            $evaluation = $this->service->evaluerKyc($client, $partenaireId, $data['type_produit'], (int) $data['id_produit']);

            return response()->json($reponse + [
                'partenaire_id' => $partenaireId,
                'eligible' => $evaluation['conforme'],
                'exigences_kyc' => $evaluation,
                'message' => $evaluation['conforme']
                    ? 'Le client est éligible à ce produit.'
                    : 'Le dossier KYC ne satisfait pas les exigences du partenaire pour ce produit.',
            ]);
        }

        $valide = $client->kyc_statut === 'VALIDE';

        return response()->json($reponse + [
            'kyc_valide' => $valide,
            'eligible' => $valide,
            'message' => $valide
                ? 'Le KYC du client est validé.'
                : "Le KYC du client n'est pas validé : seuls les produits sans exigence KYC de partenaire sont accessibles.",
        ]);
    }

    /** GET /api/dsa/souscriptions/produits?type=STOCK|EPARGNE&partenaire_id=X */
    public function produits(Request $request)
    {
        $this->exiger($request, 'dsa.souscriptions.view');

        $data = $request->validate([
            'type' => 'required|in:STOCK,EPARGNE',
            'partenaire_id' => 'nullable|integer|exists:partenaires,id',
        ]);

        $type = $data['type'];
        $partenaireId = isset($data['partenaire_id']) ? (int) $data['partenaire_id'] : null;
        $succursaleId = (int) $request->user()->succursale_id;

        $produits = $type === 'STOCK'
            ? Produit::where('actif', 1)->with('devise:id,code')->get()
            : ProduitEpargne::where('actif', 1)->with('devise:id,code')->get();

        // Une requête pour les liens partenaires et une pour les stocks, au lieu d'une par produit.
        $liens = PartenaireProduit::where('type_produit', $type)
            ->whereIn('id_produit', $produits->pluck('id'))
            ->where('actif', 1)
            ->get()
            ->groupBy('id_produit')
            ->map(fn ($groupe) => $groupe->first());

        $stocks = $type === 'STOCK'
            ? StockSuccursale::where('succursale_id', $succursaleId)
                ->whereIn('produit_id', $produits->pluck('id'))
                ->get()
                ->keyBy('produit_id')
            : collect();

        $liste = $produits->map(function ($p) use ($type, $liens, $stocks) {
            $lien = $liens->get($p->id);

            if ($type === 'EPARGNE') {
                return [
                    'id' => $p->id,
                    'nom' => $p->nom,
                    'code' => $p->code,
                    'solde_minimum' => $p->solde_minimum,
                    'devise' => $p->devise,
                    'est_partenaire' => $lien !== null,
                    'partenaire_id' => $lien?->id_partenaire,
                ];
            }

            $stock = $stocks->get($p->id);

            return [
                'id' => $p->id,
                'nom' => $p->nom,
                'code' => $p->code_barre ?? $p->code ?? null,
                'type' => $this->service->typeProduit($p),
                'prix_vente' => $p->prix_vente,
                'prix_vente_TTC' => $p->prix_vente_TTC,
                'devise' => $p->devise,
                // IMEI | CARTE_SIM | null : ce que l'agent doit renseigner pour vendre ce produit.
                'exigence' => $this->service->exigenceProduit($p),
                // Disponible dans l'agence de l'utilisateur (et non le total tous sites confondus).
                'stock_agence' => $stock ? max(0, (int) $stock->quantite_disponible - (int) $stock->quantite_reserve) : 0,
                'est_partenaire' => $lien !== null,
                'partenaire_id' => $lien?->id_partenaire,
            ];
        });

        if ($partenaireId) {
            $liste = $liste->filter(fn ($p) => $p['partenaire_id'] === null || $p['partenaire_id'] === $partenaireId);
        }

        return response()->json(['success' => true, 'data' => $liste->values()]);
    }

    /** GET /api/dsa/souscriptions/produits/{produitId}/imeis-disponibles?client_id=X&limite=200 */
    public function imeisDisponibles(Request $request, int $produitId)
    {
        $this->exiger($request, 'dsa.souscriptions.view');

        $data = $request->validate([
            'client_id' => 'nullable|integer|exists:clients,id',
            'limite' => 'nullable|integer|min:1|max:500',
        ]);

        $produit = Produit::where('actif', 1)->findOrFail($produitId);

        if ($this->service->exigenceProduit($produit) !== SouscriptionService::EXIGENCE_IMEI) {
            throw ValidationException::withMessages(['produit' => 'Ce produit ne se vend pas avec un IMEI.']);
        }

        $succursaleId = isset($data['client_id'])
            ? $this->service->resoudreSuccursale(Client::findOrFail($data['client_id']), $request->user())
            : (int) $request->user()->succursale_id;

        return response()->json([
            'success' => true,
            'data' => $this->service->imeisDisponibles($produit, $succursaleId, (int) ($data['limite'] ?? 200)),
        ]);
    }
}