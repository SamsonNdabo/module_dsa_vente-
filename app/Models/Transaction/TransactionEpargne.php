<?php

namespace App\Models\Transaction;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use App\Models\{
    Epargne\CompteEpargne, AgentDsa\AgentDsa, Devise, Utilisateur, Partenaire\Partenaire
};

class TransactionEpargne extends Model
{
    use Auditable, HasFactory;

    protected $table = 'transaction_epargne';
    protected $fillable = [
        'reference','compte_epargne_id','agent_dsa_id','type_operation','montant','frais',
        'commission_dsa','devise_id','mode_paiement','reference_paiement',
        'solde_avant','solde_apres','statut','motif_rejet',
        'latitude','longitude','date_operation','date_confirmation','confirme_par',
        'id_local_mobile','synchronise','transaction_globale_id','partenaire_id',
    ];
    protected $casts = [
        'montant'           => 'decimal:4',
        'frais'             => 'decimal:4',
        'commission_dsa'    => 'decimal:4',
        'solde_avant'       => 'decimal:4',
        'solde_apres'       => 'decimal:4',
        'latitude'          => 'decimal:7',
        'longitude'         => 'decimal:7',
        'date_operation'    => 'datetime',
        'date_confirmation' => 'datetime',
        'synchronise'       => 'boolean',
    ];

    public function compte()       { return $this->belongsTo(CompteEpargne::class, 'compte_epargne_id'); }
    public function agentDsa()     { return $this->belongsTo(AgentDsa::class, 'agent_dsa_id'); }
    public function devise()       { return $this->belongsTo(Devise::class, 'devise_id'); }
    public function confirmePar()  { return $this->belongsTo(Utilisateur::class, 'confirme_par'); }
    public function transactionGlobale()
    {
        return $this->belongsTo(Transaction_Globale::class, 'transaction_globale_id');
    }
    public function partenaire()
    {
        return $this->belongsTo(Partenaire::class, 'partenaire_id');
    }
}