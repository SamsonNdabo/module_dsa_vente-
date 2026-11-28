<?php
// app/Models/CommissionPartenaire.php

namespace App\Models\CommissionDsa;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\{
    Model, 
    Factories\HasFactory
};
use App\Models\{
    Partenaire\Partenaire, 
    Epargne\ProduitEpargne, 
    Transaction\TransactionEpargne, 
    Devise, 
    Utilisateur, 
    AgentDsa\RemunerationDsa
};


class CommissionPartenaire extends Model
{
    use Auditable, HasFactory;

    protected $table = 'commissions_partenaires';
    protected $fillable = [
        'partenaire_id', 'transaction_epargne_id', 'produit_epargne_id',
        'type_operation', 'devise_id',
        'base_calcul', 'taux',
        'montant_theorique', 'montant_confirme', 'montant_recu', 'ecart',
        'statut', 'periode',
        'date_reception', 'date_validation', 'valide_par', 'commentaire',
    ];
    protected $casts = [
        'base_calcul'        => 'decimal:4',
        'taux'               => 'decimal:4',
        'montant_theorique'  => 'decimal:4',
        'montant_confirme'   => 'decimal:4',
        'montant_recu'       => 'decimal:4',
        'ecart'              => 'decimal:4',
        'date_reception'     => 'date',
        'date_validation'    => 'date',
    ];

    public function partenaire()        { return $this->belongsTo(Partenaire::class); }
    public function transactionEpargne(){ return $this->belongsTo(TransactionEpargne::class); }
    public function produit()           { return $this->belongsTo(ProduitEpargne::class, 'produit_epargne_id'); }
    public function devise()            { return $this->belongsTo(Devise::class); }
    public function validePar()         { return $this->belongsTo(Utilisateur::class, 'valide_par'); }
    public function remunerations()     { return $this->hasMany(RemunerationDsa::class, 'commission_partenaire_id'); }

    public function scopeParPeriode($q, string $periode) { return $q->where('periode', $periode); }
    public function scopeCalculee($q) { return $q->where('statut', 'CALCULEE'); }
    public function scopeRecue($q)    { return $q->where('statut', 'RECUE'); }
}