<?php
// app/Models/LigneCommande.php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LigneCommande extends Model
{
    use HasFactory;

    protected $table = 'lignes_commande';

    // =============================================
    // FILLABLE
    // =============================================

    protected $fillable = [
        'commande_id',
        'produit_id',
        'quantite',
        'prix_unitaire',
        'remise_ligne',
        'total',
        'logisticien_id',
        'lots_fifo_utilises',
        'imeis_utilises',
        'metadata',
    ];

    // =============================================
    // CASTS
    // =============================================

    protected $casts = [
        'quantite'           => 'integer',
        'prix_unitaire'      => 'decimal:2',
        'remise_ligne'       => 'decimal:2',
        'total'              => 'decimal:2',
        'lots_fifo_utilises' => 'array',
        'imeis_utilises'     => 'array',
        'metadata'           => 'array',
    ];

    // =============================================
    // APPENDS (exposés automatiquement en JSON)
    // =============================================

    protected $appends = [
        'est_carte_sim',
        'necessite_activation',
    ];

    // =============================================
    // RELATIONS
    // =============================================

    public function commande()
    {
        return $this->belongsTo(CommandeClient::class, 'commande_id');
    }

    public function produit()
    {
        return $this->belongsTo(Produit::class);
    }

    public function logisticien()
    {
        return $this->belongsTo(Utilisateur::class, 'logisticien_id');
    }

    // =============================================
    // ACCESSORS
    // =============================================

    public function getTotalLigneAttribute(): float
    {
        return (float) (($this->prix_unitaire * $this->quantite) - $this->remise_ligne);
    }

    /**
     * Type canonique du produit (string ou tableau).
     */
    public function getTypeProduitAttribute(): ?string
    {
        if (! $this->produit) {
            return null;
        }

        return is_array($this->produit->type)
            ? ($this->produit->type[0] ?? null)
            : $this->produit->type;
    }

   public function getEstCarteSimAttribute(): bool
    {
        if (! $this->produit) {
            return false;
        }
    
        // Lecture brute : 'CARTE_SIM' (ENUM) — insensible aux casts/accesseurs
        $type = $this->produit->getRawOriginal('type');
    
        // Fallback si la relation a été chargée avec un select partiel
        if ($type === null) {
            $type = Produit::whereKey($this->produit_id)->value('type');
        }
    
        if (is_array($type)) {
            $type = $type[0] ?? null;
        }
    
        return is_string($type) && strtoupper(trim($type)) === 'CARTE_SIM';
    }
    
    public function getNecessiteActivationAttribute(): bool
    {
        return $this->est_carte_sim;
    }

    // =============================================
    // MÉTHODES MÉTIER
    // =============================================

    public function utiliseImeis(): bool
    {
        return ! empty($this->imeis_utilises);
    }

    public function utiliseFifo(): bool
    {
        return ! empty($this->lots_fifo_utilises);
    }

    // =============================================
    // SCOPES
    // =============================================

    public function scopeParCommande($query, $commandeId)
    {
        return $query->where('commande_id', $commandeId);
    }

    public function scopeParProduit($query, $produitId)
    {
        return $query->where('produit_id', $produitId);
    }

    public function scopeCartesSim($query)
    {
        return $query->whereHas('produit', function ($q) {
            $q->where('type', 'CARTE_SIM')
              ->orWhereJsonContains('type', 'CARTE_SIM');
        });
    }
}