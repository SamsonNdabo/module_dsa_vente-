<?php

namespace App\Models\Partenaire;

use Illuminate\Database\Eloquent\Model;

class PartenaireProduit extends Model
{
    protected $table = 'partenaire_produits';
    
    // Désactivé car on utilise 'date_ajout'
    public $timestamps = false; 

    protected $fillable = [
        'id_partenaire',
        'type_produit', // 'STOCK' ou 'EPARGNE'
        'id_produit',
        'prix_specifique',    
        'commission_specifique', 
        'actif',
        'date_ajout',
    ];

    protected $casts = [
        'actif' => 'boolean',
        'prix_specifique' => 'decimal:2',
        'commission_specifique' => 'decimal:2',
        'date_ajout' => 'datetime',
    ];

    /**
     * Relation vers le partenaire
     */
    public function partenaire()
    {
        return $this->belongsTo(Partenaire::class, 'id_partenaire');
    }
    
    //  AJOUT UTILE : Accès direct au produit (Stock)
    public function produitStock()
    {
        return $this->belongsTo(\App\Models\Produit::class, 'id_produit');
    }

    //  AJOUT UTILE : Accès direct au produit (Épargne)
    public function produitEpargne()
    {
        return $this->belongsTo(\App\Models\ProduitEpargne::class, 'id_produit');
    }
}