<?php

namespace App\Models\AgentDsa;

use Illuminate\Database\Eloquent\Model;
use App\Models\{Zone, Succursale, Utilisateur};
use App\Models\Partenaire\Partenaire;

class AffectationAgent extends Model
{
    protected $table = 'affectations_agents';
    protected $fillable = [
        'agent_dsa_id','zone_id','succursale_id','superviseur_id','partenaire_id',
        'campagne','type_affectation','date_debut','date_fin',
        'motif_changement','cree_par',
    ];
    protected $casts = [
        'date_debut' => 'date',
        'date_fin'   => 'date',
    ];

    public function agent()      { return $this->belongsTo(AgentDsa::class, 'agent_dsa_id'); }
    public function zone()       { return $this->belongsTo(Zone::class, 'zone_id'); }
    public function succursale() { return $this->belongsTo(Succursale::class, 'succursale_id'); }
    public function superviseur(){ return $this->belongsTo(Utilisateur::class, 'superviseur_id'); }
    public function partenaire() { return $this->belongsTo(Partenaire::class, 'partenaire_id'); }
    public function creePar()    { return $this->belongsTo(Utilisateur::class, 'cree_par'); }

    public function scopeEnCours($q) { return $q->whereNull('date_fin'); }
}