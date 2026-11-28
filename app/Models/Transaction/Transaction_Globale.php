<?php

namespace App\Models\Transaction;

use Illuminate\Database\Eloquent\Model;
use App\Models\{
    Devise, Succursale, OperationChange, Seuil_Transactionnels, Client, Utilisateur
};

class Transaction_Globale extends Model
{
    protected $table = 'transaction_globale';

    protected $fillable = [
        'reference',
        'type',
        'montant_local',
        'devise_id',
        'client_id',
        'date_transaction',
        'statut',
        'source_payement',      
        'commission_starehe',
        'id_succursale',
        'caisse_id',
        'caisse_mobile_id',
        'caisse_physique_id',
        'id_seuil_transaction',
        'montant_devise_pivot',
        'operation_change_id',
        'transfert_international_id',
        'transactionid',
        'id_creator',
        'description',
        'frais_client',
    ];

    protected $casts = [
        'montant_local'        => 'decimal:4',
        'commission_starehe'   => 'decimal:4',
        'montant_devise_pivot' => 'decimal:4',
        'date_transaction'     => 'date',
    ];

    // ============================================================
    // RELATIONS
    // ============================================================

    public function devise()
    {
        return $this->belongsTo(Devise::class, 'devise_id');
    }

    public function succursale()
    {
        return $this->belongsTo(Succursale::class, 'id_succursale');
    }

    public function operationChange()
    {
        return $this->belongsTo(OperationChange::class, 'operation_change_id');
    }

    public function seuil()
    {
        return $this->belongsTo(Seuil_Transactionnels::class, 'id_seuil_transaction');
    }

    public function client()
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function creator()
    {
        return $this->belongsTo(Utilisateur::class, 'id_creator');
    }

    // ============================================================
    // SCOPES
    // ============================================================

    public function scopeParType($query, string $type)
    {
        return $query->where('type', $type);
    }

    public function scopeParStatut($query, string $statut)
    {
        return $query->where('statut', $statut);
    }

    public function scopeParSuccursale($query, int $succursaleId)
    {
        return $query->where('id_succursale', $succursaleId);
    }

    public function scopeAujourdhui($query)
    {
        return $query->whereDate('date_transaction', today());
    }
}