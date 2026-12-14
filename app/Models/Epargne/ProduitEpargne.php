<?php

namespace App\Models\Epargne;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use App\Models\{
    Devise, Partenaire\Partenaire, 
    Epargne\ParametreEpargne, Epargne\CompteEpargne
};

class ProduitEpargne extends Model
{
    use Auditable, HasFactory;

    protected $table = 'produits_epargne';
    protected $fillable = [
        'code','nom','type','devise_id',
        'solde_minimum','plafond_maximum','montant_min_depot','montant_min_retrait',
        'frais_depot_pct','frais_retrait_pct',
        'periodicite','duree_min_mois','date_debut_validite','date_fin_validite',
        'actif','regles_specifiques','validation_retrait_obligatoire',
        'seuil_validation_retrait','partenaire_id','validation_depot_obligatoire',
    ];
    protected $casts = [
        'actif'                 => 'boolean',
        'regles_specifiques'    => 'array',
        'date_debut_validite'   => 'date',
        'date_fin_validite'     => 'date',
        'solde_minimum'         => 'decimal:4',
        'plafond_maximum'       => 'decimal:4',
        'montant_min_depot'     => 'decimal:4',
        'montant_min_retrait'   => 'decimal:4',
        'frais_depot_pct'       => 'decimal:4',
        'frais_retrait_pct'     => 'decimal:4',
        'validation_retrait_obligatoire' => 'boolean',
        'seuil_validation_retrait'       => 'decimal:4',
        'validation_depot_obligatoire'   => 'boolean',
    ];

    public function comptes()    { return $this->hasMany(CompteEpargne::class, 'produit_epargne_id'); }
    public function devise()     { return $this->belongsTo(Devise::class, 'devise_id'); }
    public function parametres() { return $this->hasMany(ParametreEpargne::class, 'produit_epargne_id'); }
    public function partenaire() { return $this->belongsTo(Partenaire::class, 'partenaire_id'); }

    /** Frais client pour ce produit et cette opération */
    public function fraisClient(string $typeOperation, float $montant): float
    {
        $pct = $typeOperation === 'DEPOT'
            ? (float) $this->frais_depot_pct
            : (float) $this->frais_retrait_pct;

        return round($montant * $pct / 100, 4);
    }
}