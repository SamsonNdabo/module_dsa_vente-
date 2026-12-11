<?php

namespace App\Http\Controllers\CommissionDsa;

use App\Http\Controllers\Controller;
use App\Models\{CommissionDsa\RegleCommission, Partenaire};
use App\Models\ProduitEpargne;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RegleCommissionController extends Controller
{
    // ============================================================
    // LISTE
    // ============================================================

    public function index(Request $r)
    {
        return RegleCommission::with(['partenaire:id,code,nom', 'produit:id,code,nom'])
            ->when($r->partenaire_id,      fn($q) => $q->where('partenaire_id', $r->partenaire_id))
            ->when($r->produit_epargne_id, fn($q) => $q->where('produit_epargne_id', $r->produit_epargne_id))
            ->when($r->type_beneficiaire,  fn($q) => $q->where('type_beneficiaire', $r->type_beneficiaire))
            ->when($r->type_operation,     fn($q) => $q->where('type_operation', $r->type_operation))
            ->when($r->actif !== null,     fn($q) => $q->where('actif', (bool) $r->actif))
            ->orderBy('type_beneficiaire')
            ->orderByDesc('id')
            ->paginate($r->per_page ?? 50);
    }

    // ============================================================
    // CRÉATION
    // ============================================================

    public function store(Request $r)
    {
        $data = $r->validate([
            'partenaire_id'      => 'nullable|exists:partenaires,id',
            'produit_epargne_id' => 'nullable|exists:produits_epargne,id',
            'type_beneficiaire'  => 'required|in:PARTENAIRE,AGENT_DSA',
            'type_operation'     => 'required|in:DEPOT,RETRAIT',
            'base_calcul'        => 'required|in:MONTANT_TRANSACTION,COMMISSION_RECUE,MONTANT_FIXE',
            'taux'               => 'nullable|numeric|min:0|max:100|required_unless:base_calcul,MONTANT_FIXE',
            'montant_fixe'       => 'nullable|numeric|min:0|required_if:base_calcul,MONTANT_FIXE',
            'actif'              => 'boolean',
        ]);

        // Anti-doublon : même (partenaire, produit, bénéficiaire, opération) actif
        $existe = RegleCommission::where('partenaire_id', $data['partenaire_id'] ?? null)
            ->where('produit_epargne_id', $data['produit_epargne_id'] ?? null)
            ->where('type_beneficiaire', $data['type_beneficiaire'])
            ->where('type_operation', $data['type_operation'])
            ->where('actif', true)
            ->exists();

        if ($existe) {
            throw ValidationException::withMessages([
                'regle' => 'Une règle active existe déjà pour ce périmètre. Désactivez-la ou modifiez-la.',
            ]);
        }

        $regle = RegleCommission::create($data);
        return response()->json($regle->load(['partenaire:id,code,nom', 'produit:id,code,nom']), 201);
    }

    // ============================================================
    // AFFICHER
    // ============================================================

    public function show(RegleCommission $regle)
    {
        return $regle->load(['partenaire:id,code,nom', 'produit:id,code,nom']);
    }

    // ============================================================
    // MODIFIER
    // ============================================================

    public function update(Request $r, RegleCommission $regle)
    {
        $data = $r->validate([
            'taux'         => 'sometimes|numeric|min:0|max:100',
            'montant_fixe' => 'nullable|numeric|min:0',
            'actif'        => 'sometimes|boolean',
        ]);

        $regle->update($data);
        return response()->json($regle->fresh(['partenaire:id,code,nom', 'produit:id,code,nom']));
    }

    // ============================================================
    // DÉSACTIVER (soft)
    // ============================================================

    public function destroy(RegleCommission $regle)
    {
        $regle->update(['actif' => false]);
        return response()->json(['message' => 'Règle désactivée.']);
    }

    // ============================================================
    // RÉACTIVER
    // ============================================================

    public function reactiver(RegleCommission $regle)
    {
        // Anti-doublon
        $existe = RegleCommission::where('id', '!=', $regle->id)
            ->where('partenaire_id', $regle->partenaire_id)
            ->where('produit_epargne_id', $regle->produit_epargne_id)
            ->where('type_beneficiaire', $regle->type_beneficiaire)
            ->where('type_operation', $regle->type_operation)
            ->where('actif', true)
            ->exists();

        if ($existe) {
            return response()->json([
                'success' => false,
                'error'   => 'Une autre règle active couvre le même périmètre.',
            ], 422);
        }

        $regle->update(['actif' => true]);
        return response()->json($regle->fresh());
    }

    // ============================================================
    // RÉSOUDRE — Voir quelle règle s'applique pour un contexte donné
    // ============================================================
    
    public function resoudre(Request $r)
    {
        $data = $r->validate([
            'type_beneficiaire' => 'required|in:PARTENAIRE,AGENT_DSA,STAREHE',
            'type_operation'    => 'required|in:DEPOT,RETRAIT,CHANGE,MOBILE_MONEY,AUTRE',
            'partenaire_id'     => 'nullable|exists:partenaires,id',
            'produit_epargne_id'=> 'nullable|exists:produits_epargne,id',
            'montant'           => 'nullable|numeric|min:0',           // pour simuler un calcul
            'commission_recue'  => 'nullable|numeric|min:0',           // si base=COMMISSION_RECUE
        ]);

        $regle = RegleCommission::resoudre(
            $data['type_beneficiaire'],
            $data['type_operation'],
            $data['partenaire_id'] ?? null,
            $data['produit_epargne_id'] ?? null
        );

        if (!$regle) {
            return response()->json([
                'success' => false,
                'message' => 'Aucune règle active trouvée pour ce périmètre.',
            ], 404);
        }

        $resultat = [
            'regle' => $regle->load(['partenaire:id,code,nom', 'produit:id,code,nom']),
        ];

        // Simulation de calcul si montant fourni
        if (isset($data['montant'])) {
            $resultat['calcul_simule'] = $regle->calculer(
                (float) $data['montant'],
                isset($data['commission_recue']) ? (float) $data['commission_recue'] : null
            );
        }

        return response()->json([
            'success' => true,
            'data'    => $resultat,
        ]);
    }
}