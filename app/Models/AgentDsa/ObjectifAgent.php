<?php

namespace App\Models\AgentDsa;

use Illuminate\Database\Eloquent\{
    Model, 
    Factories\HasFactory
};
use App\Models\{
    Partenaire\Partenaire, 
    Epargne\ProduitEpargne
};

class ObjectifAgent extends Model
{
    use HasFactory;
    protected $table = 'objectifs_agents';

    protected $fillable = [
        'agent_dsa_id','partenaire_id','produit_epargne_id',
        'type_indicateur','periode_type','periode_valeur',
        'valeur_cible','valeur_realisee','unite',
        'date_debut','date_fin','statut',
    ];

    protected $casts = [
        'valeur_cible'    => 'decimal:4',
        'valeur_realisee' => 'decimal:4',
        'date_debut'      => 'date',
        'date_fin'        => 'date',
    ];

    //  Accessor : sera automatiquement inclus dans le JSON
    protected $appends = ['taux_atteinte'];

    public function getTauxAtteinteAttribute(): float
    {
        if ((float) $this->valeur_cible <= 0) return 0;
        return round(((float) $this->valeur_realisee / (float) $this->valeur_cible) * 100, 2);
    }

    // Relations
    public function agent()     { return $this->belongsTo(AgentDsa::class, 'agent_dsa_id'); }
    public function partenaire(){ return $this->belongsTo(Partenaire::class, 'partenaire_id'); }
    public function produit()   { return $this->belongsTo(ProduitEpargne::class, 'produit_epargne_id'); }
}