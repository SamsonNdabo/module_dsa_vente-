<?php

namespace App\Models\AgentDsa;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use App\Models\{
    AgentDsa, Devise, 
    Partenaire\Partenaire, 
    Epargne\ProduitEpargne, 
    Transaction\TransactionEpargne, 
    Utilisateur, CommissionDsa\CommissionPartenaire,
    CommissionDsa\CommissionStarehe
};


class RemunerationDsa extends Model
{
    use Auditable, HasFactory;

    protected $table = 'remunerations_dsa';
    protected $fillable = [
        'agent_dsa_id','commission_id','transaction_epargne_id',
        'partenaire_id','produit_epargne_id','type_operation',
        'base_calcul','taux','montant_du','montant_paye',
        'statut','periode','provisoire', 'devise_id',
        'date_validation','valide_par','date_paiement','paye_par',
        'motif_annulation','commission_partenaire_id',
        'base_calcul_type','commission_starehe_id',
    ];
    protected $casts = [
        'base_calcul'    => 'decimal:4',
        'taux'           => 'decimal:4',
        'montant_du'     => 'decimal:4',
        'montant_paye'   => 'decimal:4',
        'date_validation'=> 'date',
        'date_paiement'  => 'date',
        'provisoire'     => 'boolean',
    ];

    public function agentDsa()          { return $this->belongsTo(AgentDsa::class, 'agent_dsa_id'); }
    public function devise()            { return $this->belongsTo(Devise::class, 'devise_id'); }
    public function transactionEpargne(){ return $this->belongsTo(TransactionEpargne::class, 'transaction_epargne_id'); }
    public function partenaire()        { return $this->belongsTo(Partenaire::class, 'partenaire_id'); }
    public function produit()           { return $this->belongsTo(ProduitEpargne::class, 'produit_epargne_id'); }
    public function validePar()         { return $this->belongsTo(Utilisateur::class, 'valide_par'); }
    public function payePar()           { return $this->belongsTo(Utilisateur::class, 'paye_par'); }
    public function commissionPartenaire()
    {
        return $this->belongsTo(CommissionPartenaire::class, 'commission_partenaire_id');
    }
    public function commissionStarehe()
    {
        return $this->belongsTo(CommissionStarehe::class, 'commission_starehe_id');
    }

    public function scopeCalculee($q) { return $q->where('statut', 'CALCULEE'); }
    public function scopeValidee($q)  { return $q->where('statut', 'VALIDEE'); }
    public function scopePayee($q)    { return $q->where('statut', 'PAYEE'); }
    public function scopePeriode($q, string $periode) { return $q->where('periode', $periode); }
}