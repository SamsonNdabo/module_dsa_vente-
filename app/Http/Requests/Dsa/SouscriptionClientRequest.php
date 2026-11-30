<?php

namespace App\Http\Requests\Dsa;

use App\Models\ActivationSim;
use App\Models\Produit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SouscriptionClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'client_id'      => ['required', 'integer', 'exists:clients,id'],
            'type_produit'   => ['required', Rule::in(['STOCK', 'EPARGNE'])],

            // La souscription ne gère plus que la vente.
            // Les commandes (récurrentes ou non) passent par CommandeDsaService.
            'mode_execution' => ['nullable', Rule::in(['AUTO', 'VENTE'])],

            // ─── Panier multi-produits (STOCK) ─────────────────────────────
            'items'                 => ['required_if:type_produit,STOCK', 'array', 'min:1'],
            'items.*.id_produit'    => ['required_with:items', 'integer', Rule::exists(Produit::class, 'id')],
            'items.*.quantite'      => ['required_with:items', 'integer', 'min:1', 'max:9999'],
            'items.*.id_partenaire' => ['nullable', 'integer', 'exists:partenaires,id'],

            // Produit électronique : un IMEI en stock par unité.
            'items.*.imeis'         => ['nullable', 'array'],
            'items.*.imeis.*'       => ['string', 'regex:/^\d{15,17}$/'],

            // Produit CARTE_SIM : téléphone + date + statut, par carte.
            'items.*.cartes_sim'                              => ['nullable', 'array'],
            'items.*.cartes_sim.*.numero_telephone'           => ['required', 'string', 'max:20'],
            'items.*.cartes_sim.*.date'                       => ['required', 'date', 'before_or_equal:today'],
            'items.*.cartes_sim.*.statut'                     => ['required', Rule::in(ActivationSim::STATUTS)],

            // ─── Épargne ───────────────────────────────────────────────────
            'id_produit'      => ['required_if:type_produit,EPARGNE', 'integer', 'exists:produits_epargne,id'],
            'id_partenaire'   => ['nullable', 'integer', 'exists:partenaires,id'],
            'montant_initial' => ['nullable', 'numeric', 'min:0'],

            // ─── Vente ─────────────────────────────────────────────────────
            'caisse_id' => ['nullable', 'integer', 'exists:caisses,id'],
            'notes'     => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'client_id.required'                => 'Le client est obligatoire.',
            'type_produit.in'                   => 'Type invalide.',
            'mode_execution.in'                 => 'Seule la vente est autorisée ici. Les commandes passent par le service de commandes DSA.',
            'items.required_if'                 => 'Ajoutez au moins un produit au panier.',
            'items.*.id_produit.exists'       => 'Le produit sélectionné est introuvable.',
            'items.*.quantite.min'              => 'Quantité minimum : 1.',
            'items.*.imeis.*.regex'             => 'Un IMEI doit comporter entre 15 et 17 chiffres.',
            'items.*.cartes_sim.*.numero_telephone.required' => 'Le numéro de téléphone est obligatoire pour chaque carte SIM.',
            'items.*.cartes_sim.*.date.required'             => 'La date de la carte SIM est obligatoire.',
            'items.*.cartes_sim.*.statut.required'           => 'Le statut de la carte SIM est obligatoire.',
            'items.*.cartes_sim.*.statut.in'                 => 'Statut de carte SIM invalide.',
            'id_produit.required_if'            => 'Le produit est obligatoire pour l\'épargne.',
        ];
    }
}