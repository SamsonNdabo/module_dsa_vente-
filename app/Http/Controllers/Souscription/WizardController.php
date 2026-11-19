<?php

namespace App\Http\Controllers\Souscription;

use App\Http\Controllers\Controller;
use App\Models\Partenaire\PartenaireProduit;
use App\Models\Produit;
use App\Models\ProduitEpargne;

class WizardController extends Controller
{
    public function index()
    {
        // ─── Produits stock
        $produitsStock = Produit::where('actif', 1)
            ->with('devise:id,code')
            ->get()
            ->map(function (Produit $p) {
                $lien = PartenaireProduit::where('type_produit', 'STOCK')
                    ->where('id_produit', $p->id)
                    ->where('actif', 1)
                    ->with('partenaire:id,nom')
                    ->first();

                return [
                    'id'               => $p->id,
                    'type_produit'     => 'STOCK',
                    'code'             => $p->code_barre ?? "PRD-{$p->id}",
                    'nom'              => $p->nom,
                    'description'      => $p->description,
                    'image_url'        => $p->image_url,
                    'prix_vente'       => (float) $p->prix_vente,
                    'prix_vente_ttc'   => (float) ($p->prix_vente_TTC ?? $p->prix_vente * 1.16),
                    'devise'           => $p->devise?->code ?? 'USD',
                    'stock_disponible' => (int) $p->stock_total,
                    'gere_imei'        => in_array($p->type, Produit::TYPES_AVEC_IMEI, true),
                    'est_partenaire'   => $lien !== null,
                    'partenaire_id'    => $lien?->id_partenaire,
                    'partenaire_nom'   => $lien?->partenaire?->nom,
                ];
            })
            ->values();

        // ─── Produits épargne
        $produitsEpargne = ProduitEpargne::where('actif', 1)
            ->with('devise:id,code')
            ->get()
            ->map(function (ProduitEpargne $p) {
                $lien = PartenaireProduit::where('type_produit', 'EPARGNE')
                    ->where('id_produit', $p->id)
                    ->where('actif', 1)
                    ->with('partenaire:id,nom')
                    ->first();

                return [
                    'id'                => $p->id,
                    'type_produit'      => 'EPARGNE',
                    'code'              => $p->code,
                    'nom'               => $p->nom,
                    'description'       => null,
                    'image_url'         => null,
                    'prix_vente'        => null,
                    'prix_vente_ttc'    => null,
                    'solde_minimum'     => (float) $p->solde_minimum,
                    'plafond_maximum'   => (float) $p->plafond_maximum,
                    'montant_min_depot' => (float) $p->montant_min_depot,
                    'frais_depot_pct'   => (float) $p->frais_depot_pct,
                    'commission_dsa_pct'=> (float) $p->commission_dsa_pct,
                    'devise'            => $p->devise?->code ?? 'CDF',
                    'stock_disponible'  => null,
                    'gere_imei'         => false,
                    'est_partenaire'    => $lien !== null,
                    'partenaire_id'     => $lien?->id_partenaire,
                    'partenaire_nom'    => $lien?->partenaire?->nom,
                ];
            })
            ->values();

        return view('souscriptions.index', [
            'produitsStock'   => $produitsStock,
            'produitsEpargne' => $produitsEpargne,
            'step'            => 1,
        ]);
    }
}