<?php

namespace App\Models\CommissionDsa;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use App\Models\{
    Transaction\TransactionEpargne, 
    Epargne\ProduitEpargne, Devise, 
    AgentDsa\AgentDsa, 
    AgentDsa\RemunerationDsa, 
    Utilisateur
};

class CommissionStarehe extends Model
{
    use Auditable;

    protected $table = 'commissions_starehe';
    protected $fillable = [
        'transaction_epargne_id', 'produit_epargne_id',
        'type_operation', 'devise_id', 'agent_dsa_id',
        'base_calcul', 'taux',
        'montant_theorique', 'montant_recu', 'ecart',
        'statut', 'periode',
        'date_reception', 'valide_par', 'commentaire',
    ];
    protected $casts = [
        'base_calcul'       => 'decimal:4',
        'taux'              => 'decimal:4',
        'montant_theorique' => 'decimal:4',
        'montant_recu'      => 'decimal:4',
        'ecart'             => 'decimal:4',
        'date_reception'    => 'date',
    ];

    public function transactionEpargne() { return $this->belongsTo(TransactionEpargne::class); }
    public function produit()           { return $this->belongsTo(ProduitEpargne::class, 'produit_epargne_id'); }
    public function devise()            { return $this->belongsTo(Devise::class); }
    public function agentDsa()          { return $this->belongsTo(AgentDsa::class); }
    public function validePar()         { return $this->belongsTo(Utilisateur::class, 'valide_par'); }
    public function remunerations()     { return $this->hasMany(RemunerationDsa::class, 'commission_starehe_id'); }

    public function scopeParPeriode($q, string $periode) { return $q->where('periode', $periode); }
    public function scopeCalculee($q) { return $q->where('statut', 'CALCULEE'); }
    public function scopeRecue($q)    { return $q->where('statut', 'RECUE'); }
}