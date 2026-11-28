<?php

namespace App\Http\Controllers\Epargne;

use App\Http\Controllers\Controller;
use App\Models\ParametreEpargne;
use App\Models\ProduitEpargne;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ParametreEpargneController extends Controller
{
    // ============================================================
    // LISTE
    // ============================================================
    public function index(Request $r)
    {
        return ParametreEpargne::with('produit:id,code,nom')
            ->when($r->produit_epargne_id, fn($q) => $q->where('produit_epargne_id', $r->produit_epargne_id))
            ->when($r->type_limite,        fn($q) => $q->where('type_limite', $r->type_limite))
            ->when($r->role_cible,         fn($q) => $q->where('role_cible', $r->role_cible))
            ->when($r->actif !== null,     fn($q) => $q->where('actif', (bool) $r->actif))
            ->orderBy('produit_epargne_id')
            ->orderBy('type_limite')
            ->orderBy('role_cible')
            ->paginate($r->per_page ?? 50);
    }

    // ============================================================
    // CRÉATION
    // ============================================================
    public function store(Request $r)
    {
        $data = $r->validate([
            'produit_epargne_id' => 'nullable|exists:produits_epargne,id',
            'partenaire_id'      => 'nullable|exists:partenaires,id',   //  nouveau
            'type_limite'        => 'required|in:DEPOT_JOURNALIER,RETRAIT_JOURNALIER,SOLDE_MAX',
            'valeur_max'         => 'required|numeric|min:0',
            'role_cible'         => 'nullable|in:DSA,SUPERVISEUR,CLIENT',
            'actif'              => 'boolean',
        ]);

        // Anti-doublon : même (produit, type, rôle) actif
        $existe = ParametreEpargne::where('produit_epargne_id', $data['produit_epargne_id'] ?? null)
            ->where('partenaire_id', $data['partenaire_id'] ?? null)      //  nouveau
            ->where('type_limite', $data['type_limite'])
            ->where('role_cible', $data['role_cible'] ?? null)
            ->where('actif', true)
            ->exists();

        if ($existe) {
            return response()->json([
                'success' => false,
                'error'   => 'Un paramètre actif existe déjà pour ce produit, ce type et ce rôle. Désactivez-le ou modifiez-le.',
            ], 422);
        }

        // Contrôle de cohérence : SOLDE_MAX doit être > solde_minimum du produit
        if ($data['type_limite'] === 'SOLDE_MAX' && !empty($data['produit_epargne_id'])) {
            $produit = ProduitEpargne::find($data['produit_epargne_id']);
            if ($produit && (float) $data['valeur_max'] < (float) $produit->solde_minimum) {
                return response()->json([
                    'success' => false,
                    'error'   => "Le SOLDE_MAX ({$data['valeur_max']}) ne peut pas être inférieur au solde minimum du produit ({$produit->solde_minimum}).",
                ], 422);
            }
        }

        $param = ParametreEpargne::create($data);
        $param->load('produit:id,code,nom');

        return response()->json([
            'success' => true,
            'message' => 'Paramètre créé avec succès.',
            'data'    => $param,
        ], 201);
    }

    // ============================================================
    // AFFICHER
    // ============================================================
    public function show(ParametreEpargne $parametre)
    {
        return $parametre->load('produit:id,code,nom');
    }

    // ============================================================
    // MODIFIER
    // ============================================================
    public function update(Request $r, ParametreEpargne $parametre)
    {
        $data = $r->validate([
            'valeur_max' => 'sometimes|numeric|min:0',
            'actif'      => 'sometimes|boolean',
        ]);

        // Contrôle SOLDE_MAX vs solde_minimum
        if (isset($data['valeur_max'])
            && $parametre->type_limite === 'SOLDE_MAX'
            && $parametre->produit_epargne_id) {
            $produit = ProduitEpargne::find($parametre->produit_epargne_id);
            if ($produit && (float) $data['valeur_max'] < (float) $produit->solde_minimum) {
                return response()->json([
                    'success' => false,
                    'error'   => "Le SOLDE_MAX ne peut pas être inférieur au solde minimum du produit ({$produit->solde_minimum}).",
                ], 422);
            }
        }

        $parametre->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Paramètre mis à jour.',
            'data'    => $parametre->fresh('produit:id,code,nom'),
        ]);
    }

    // ============================================================
    // DÉSACTIVER (soft — on ne supprime jamais)
    // ============================================================
    public function destroy(ParametreEpargne $parametre)
    {
        if (!$parametre->actif) {
            return response()->json([
                'success' => false,
                'error'   => 'Ce paramètre est déjà désactivé.',
            ], 422);
        }

        $parametre->update(['actif' => false]);

        return response()->json([
            'success' => true,
            'message' => 'Paramètre désactivé.',
        ]);
    }

    // ============================================================
    // RÉACTIVER
    // ============================================================
    public function reactiver(ParametreEpargne $parametre)
    {
        // Anti-doublon : on ne peut pas réactiver si un autre actif couvre le même périmètre
        $existe = ParametreEpargne::where('id', '!=', $parametre->id)
            ->where('produit_epargne_id', $parametre->produit_epargne_id)
            ->where('partenaire_id', $parametre->partenaire_id)          //  nouveau
            ->where('type_limite', $parametre->type_limite)
            ->where('role_cible', $parametre->role_cible)
            ->where('actif', true)
            ->exists();

        if ($existe) {
            return response()->json([
                'success' => false,
                'error'   => 'Impossible de réactiver : un autre paramètre actif couvre le même périmètre.',
            ], 422);
        }

        $parametre->update(['actif' => true]);

        return response()->json([
            'success' => true,
            'message' => 'Paramètre réactivé.',
            'data'    => $parametre->fresh('produit:id,code,nom'),
        ]);
    }

    // ============================================================
    // SUPPRESSION DÉFINITIVE (usage admin uniquement)
    // ============================================================
    public function forceDelete(ParametreEpargne $parametre)
    {
        // Refus si utilisé activement... on ne trace pas les usages, donc on avertit juste
        if ($parametre->actif) {
            return response()->json([
                'success' => false,
                'error'   => 'Désactivez le paramètre avant de le supprimer définitivement.',
            ], 422);
        }

        $parametre->delete();

        return response()->json([
            'success' => true,
            'message' => 'Paramètre supprimé définitivement.',
        ]);
    }

    // ============================================================
    // HELPER — Voir les plafonds applicables pour un produit + rôle
    // ============================================================
    public function plafondsApplicables(Request $r)
    {
        $data = $r->validate([
            'produit_epargne_id' => 'required|exists:produits_epargne,id',
            'role_cible'         => 'nullable|in:DSA,SUPERVISEUR,CLIENT',
        ]);

        $types = ['DEPOT_JOURNALIER', 'RETRAIT_JOURNALIER', 'SOLDE_MAX'];
        $resultats = [];

        foreach ($types as $type) {
            $resultats[$type] = ParametreEpargne::plafondApplicable(
                $type,
                (int) $data['produit_epargne_id'],
                $data['role_cible'] ?? null
            );
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'produit_epargne_id' => $data['produit_epargne_id'],
                'role_cible'         => $data['role_cible'] ?? null,
                'plafonds'           => $resultats,
            ],
        ]);
    }
}