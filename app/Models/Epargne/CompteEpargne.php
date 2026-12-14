<?php

namespace App\Models\Epargne;

use App\Models\{
    AgentDsa,
    Client,
    Devise,
    Partenaire\Partenaire,
    ProduitEpargne,
    Succursale,
    Transaction\TransactionEpargne
};
use App\Models\Kyc\Demande;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CompteEpargne extends Model
{
    use Auditable, HasFactory;

    protected $table = 'comptes_epargne';

    protected $fillable = [
        'numero_compte',
        'client_id',
        'demande_id',
        'produit_epargne_id',
        'agent_dsa_id',
        'succursale_id',
        'devise_id',
        'solde',
        'solde_bloque',
        'statut',
        'date_ouverture',
        'date_cloture',
        'date_derniere_operation',
        'created_by',
        'partenaire_id',
    ];

    protected $casts = [
        'solde'                   => 'decimal:4',
        'solde_bloque'            => 'decimal:4',
        'date_ouverture'          => 'date',
        'date_cloture'            => 'date',
        'date_derniere_operation' => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function demande(): BelongsTo
    {
        return $this->belongsTo(Demande::class, 'demande_id');
    }

    public function produit(): BelongsTo
    {
        return $this->belongsTo(ProduitEpargne::class, 'produit_epargne_id');
    }

    public function agentDsa(): BelongsTo
    {
        return $this->belongsTo(AgentDsa::class, 'agent_dsa_id');
    }

    public function succursale(): BelongsTo
    {
        return $this->belongsTo(Succursale::class, 'succursale_id');
    }

    public function devise(): BelongsTo
    {
        return $this->belongsTo(Devise::class, 'devise_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(TransactionEpargne::class, 'compte_epargne_id');
    }

    public function partenaire(): BelongsTo
    {
        return $this->belongsTo(Partenaire::class, 'partenaire_id');
    }
}