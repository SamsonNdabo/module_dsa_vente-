<?php
// app/Models/CommandeClient.php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasVisibilityScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class CommandeClient extends Model
{
    use HasFactory, SoftDeletes, Auditable, HasVisibilityScope;

    protected $table = 'commandes';

    // =============================================
    // CONSTANTES
    // =============================================

    const STATUTS = [
        'EN_ATTENTE_PAIEMENT' => 'En attente de paiement',
        'PAYEE'               => 'Payée',
        'EN_ATTENTE_LOGISTIQUE' => 'En attente logistique',
        'ASSIGNEE'            => 'Assignée',
        'EN_PREPARATION'      => 'En préparation',
        'PRETE'               => 'Prête',
        'EN_LIVRAISON'        => 'En livraison',
        'LIVREE'              => 'Livrée',
        'ANNULEE'             => 'Annulée',
    ];

    const STATUTS_LOGISTIQUE = [
        'EN_ATTENTE' => 'En attente',
        'ASSIGNEE'   => 'Assignée',
        'PREPARATION' => 'En préparation',
        'PRETE'      => 'Prête',
        'EXPEDIEE'   => 'Expédiée',
        'LIVREE'     => 'Livrée',
    ];

    const MODES_LIVRAISON = [
        'DOMICILE'         => 'Livraison à domicile',
        'POINT_RELAIS'     => 'Point relais',
        'RETRAIT_MAGASIN'  => 'Retrait en magasin',
    ];

    // =============================================
    // FILLABLE — ajout de agent_dsa_id (DSA)
    // =============================================

    protected $fillable = [
        'reference',
        'client_id',
        'agent_dsa_id',              // ← ajouté pour DSA
        'succursale_assignee_id',
        'assignee_par_id',
        'date_assignation',
        'statut',
        'statut_logistique',
        'sous_total',
        'remise',
        'frais_livraison',
        'total',
        'notes',
        'adresse_livraison',
        'adresse_facturation',
        'mode_livraison',
        'point_relais_id',
        'telephone_livraison',
        'date_commande',
        'date_paiement',
        'date_expedition',
        'date_livraison',
        'metadata',
        'date_livraison_souhaitee',
        'est_recurrente',
        'recurrence_type',
        'recurrence_intervalle',
        'recurrence_date_fin',
        'recurrence_nb_occurrences',
        'commande_parente_id',
    ];

    // =============================================
    // CASTS
    // =============================================

    protected $casts = [
        'sous_total'               => 'decimal:2',
        'remise'                   => 'decimal:2',
        'frais_livraison'          => 'decimal:2',
        'total'                    => 'decimal:2',
        'adresse_livraison'        => 'array',   // ← array, pas string (le mutator stocke du JSON)
        'adresse_facturation'      => 'array',
        'date_commande'            => 'datetime',
        'date_paiement'            => 'datetime',
        'date_expedition'          => 'datetime',
        'date_livraison'           => 'datetime',
        'date_assignation'         => 'datetime',
        'metadata'                 => 'array',
        'date_livraison_souhaitee' => 'date',
        'est_recurrente'           => 'boolean',
        'recurrence_intervalle'    => 'integer',
        'recurrence_date_fin'      => 'date',
        'recurrence_nb_occurrences' => 'integer',
    ];

    protected $appends = [
        'statut_label',
        'statut_logistique_label',
        'mode_livraison_label',
        'est_payee',
        'peut_annuler',
        'peut_assigner',
    ];

    // =============================================
    // BOOT
    // =============================================

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($commande) {
            if (empty($commande->reference)) {
                $commande->reference = static::genererReference();
            }
            if (empty($commande->statut)) {
                $commande->statut = 'EN_ATTENTE_PAIEMENT';
            }
            if (empty($commande->statut_logistique)) {
                $commande->statut_logistique = 'EN_ATTENTE';
            }
            if (empty($commande->date_commande)) {
                $commande->date_commande = now();
            }
        });
    }

    public static function genererReference(): string
    {
        return 'CMD' . now()->format('Ymd') . strtoupper(substr(uniqid(), -6));
    }

    // =============================================
    // MUTATORS
    // =============================================

    public function setAdresseLivraisonAttribute(mixed $value): void
    {
        if (is_null($value)) {
            $this->attributes['adresse_livraison'] = null;
            return;
        }

        $this->attributes['adresse_livraison'] = is_array($value)
            ? json_encode($value, JSON_UNESCAPED_UNICODE)
            : (string) $value;
    }

    public function setAdresseFacturationAttribute(mixed $value): void
    {
        if (is_null($value)) {
            $this->attributes['adresse_facturation'] = null;
            return;
        }

        $this->attributes['adresse_facturation'] = is_array($value)
            ? json_encode($value, JSON_UNESCAPED_UNICODE)
            : (string) $value;
    }

    // =============================================
    // RELATIONS
    // =============================================

    public function occurrences(): HasMany
    {
        return $this->hasMany(CommandeOccurrence::class, 'commande_id')->orderBy('numero');
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function agentDsa()
    {
        return $this->belongsTo(AgentDsa::class, 'agent_dsa_id');
    }

    public function succursaleAssignee()
    {
        return $this->belongsTo(Succursale::class, 'succursale_assignee_id');
    }

    public function assignePar()
    {
        return $this->belongsTo(Utilisateur::class, 'assignee_par_id');
    }

    public function lignes()
    {
        return $this->hasMany(LigneCommande::class, 'commande_id');
    }

    public function livraison(): HasOne
    {
        return $this->hasOne(Livraison::class, 'commande_id');
    }

    public function paiements()
    {
        return $this->hasMany(Paiement::class, 'commande_id');
    }

    // =============================================
    // ACCESSORS
    // =============================================

    public function getStatutLabelAttribute(): string
    {
        return self::STATUTS[$this->statut] ?? $this->statut ?? 'Non défini';
    }

    public function getStatutLogistiqueLabelAttribute(): string
    {
        return self::STATUTS_LOGISTIQUE[$this->statut_logistique] ?? $this->statut_logistique ?? 'En attente';
    }

    public function getModeLivraisonLabelAttribute(): string
    {
        return self::MODES_LIVRAISON[$this->mode_livraison] ?? $this->mode_livraison ?? 'Non spécifié';
    }

    public function getEstPayeeAttribute(): bool
    {
        return in_array($this->statut, [
            'PAYEE', 'EN_ATTENTE_LOGISTIQUE', 'ASSIGNEE',
            'EN_PREPARATION', 'PRETE', 'EN_LIVRAISON', 'LIVREE',
        ], true);
    }

    public function getPeutAnnulerAttribute(): bool
    {
        return in_array($this->statut, ['EN_ATTENTE_PAIEMENT', 'PAYEE', 'EN_ATTENTE_LOGISTIQUE'], true);
    }

    public function getPeutAssignerAttribute(): bool
    {
        return $this->statut === 'PAYEE' && $this->statut_logistique === 'EN_ATTENTE';
    }

    // =============================================
    // SCOPES
    // =============================================

    public function scopeParClient($query, $clientId)
    {
        return $query->where('client_id', $clientId);
    }

    public function scopeParStatut($query, $statut)
    {
        return $query->where('statut', $statut);
    }

    public function scopeParStatutLogistique($query, $statut)
    {
        return $query->where('statut_logistique', $statut);
    }

    public function scopeParSuccursale($query, $succursaleId)
    {
        return $query->where('succursale_assignee_id', $succursaleId);
    }

    public function scopeEnAttenteAssignation($query)
    {
        return $query->where('statut', 'PAYEE')->where('statut_logistique', 'EN_ATTENTE');
    }

    public function scopeParPeriode($query, $debut, $fin)
    {
        return $query->whereBetween('date_commande', [$debut, $fin]);
    }

    public function scopeDsa($query)
    {
        return $query->whereNotNull('agent_dsa_id');
    }
}