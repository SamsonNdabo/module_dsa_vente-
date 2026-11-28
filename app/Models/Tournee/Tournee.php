<?php

namespace App\Models\Tournee;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\Auditable;
use App\Models\{
    AgentDsa\AgentDsa, 
    Visite\Visite, 
    Zone
};

class Tournee extends Model
{
    use Auditable, HasFactory;
    protected $table = 'tournees';
    protected $fillable = [
        'reference','agent_dsa_id','zone_id','date_tournee',
        'heure_debut','heure_fin','latitude_debut','longitude_debut',
        'latitude_fin','longitude_fin','distance_parcourue_km','statut',
        'objectif_visites','nb_visites_realisees','commentaire',
        'id_local_mobile','synchronise',
    ];
    protected $casts = [
        'date_tournee'         => 'date',
        'heure_debut'          => 'datetime',
        'heure_fin'            => 'datetime',
        'distance_parcourue_km'=> 'decimal:2',
        'synchronise'          => 'boolean',
    ];

    public function agent()   { return $this->belongsTo(AgentDsa::class, 'agent_dsa_id'); }
    public function zone()    { return $this->belongsTo(Zone::class, 'zone_id'); }
    public function visites() { return $this->hasMany(Visite::class, 'tournee_id'); }
}