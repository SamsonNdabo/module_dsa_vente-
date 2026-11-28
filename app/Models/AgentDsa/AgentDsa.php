<?php

namespace App\Models\AgentDsa;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use illuminate\Database\Eloquent\Model;
use App\Traits\Auditable;
use App\Models\{Utilisateur, Succursale, Zone, CompteEpargne};
use App\Models\Transaction\TransactionEpargne;
use App\Models\Visite\Visite;
use App\Models\Tournee\Tournee;

class AgentDsa extends Model
{
    use Auditable, HasFactory;
    protected $table = 'agents_dsa';
    protected $fillable = [
        'code','utilisateur_id','succursale_id','zone_id','superviseur_id',
        'telephone','adresse','date_embauche','statut','objectifs',
    ];
    protected $casts = ['objectifs' => 'array', 'date_embauche' => 'date'];

    public function utilisateur() { return $this->belongsTo(Utilisateur::class, 'utilisateur_id'); }
    public function succursale()  { return $this->belongsTo(Succursale::class, 'succursale_id'); }
    public function zone()        { return $this->belongsTo(Zone::class, 'zone_id'); }
    public function superviseur() { return $this->belongsTo(Utilisateur::class, 'superviseur_id'); }

    public function comptesEpargne()      { return $this->hasMany(CompteEpargne::class, 'agent_dsa_id'); }
    public function transactionsEpargne() { return $this->hasMany(TransactionEpargne::class, 'agent_dsa_id'); }
    public function tournees()            { return $this->hasMany(Tournee::class, 'agent_dsa_id'); }
    public function visites()             { return $this->hasMany(Visite::class, 'agent_dsa_id'); }
}