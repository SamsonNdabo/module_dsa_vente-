<?php

namespace App\Http\Requests\Dsa;

use App\Models\ActivationSim;
use Illuminate\Validation\Rule;

/**
 * Règles de validation des éléments d'identification d'une ligne de panier.
 * À fusionner dans SouscriptionClientRequest::rules() :
 *     return array_merge([ ...règles existantes... ], SouscriptionItemRules::rules());
 * (sans cela, validated() supprime imeis et cartes_sim avant qu'ils n'atteignent le service)
 */
class SouscriptionItemRules
{
    public static function rules(): array
    {
        return [
            // Produit électronique : un IMEI en stock par unité.
            'items.*.imeis' => ['nullable', 'array'],
            'items.*.imeis.*' => ['string', 'regex:/^\d{15,17}$/'],

            // Produit CARTE_SIM : numéro de téléphone + date + statut, par carte — et rien de plus.
            'items.*.cartes_sim' => ['nullable', 'array'],
            'items.*.cartes_sim.*.numero_telephone' => ['required', 'string', 'max:20'],
            'items.*.cartes_sim.*.date' => ['required', 'date', 'before_or_equal:today'],
            'items.*.cartes_sim.*.statut' => ['required', Rule::in(ActivationSim::STATUTS)],
        ];
    }
}