<?php

namespace App\Models\Visite;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\Auditable;
use App\Models\{
    AgentDsa\AgentDsa, 
    Client, Tournee\Tournee,
    Entreprise\Entreprise,
};

class Visite extends Model
{
    use Auditable, HasFactory;
    protected $table = 'visites';
    protected $fillable = [
        'reference','tournee_id','agent_dsa_id','client_id',
        'entreprise_nom_legal','entreprise_nom_commercial','entreprise_secteur',
        'contact_nom','contact_telephone','date_visite','heure_debut','heure_fin',
        'latitude','longitude','adresse','objet','resultat','commentaire',
        'prochaine_action','date_prochaine_action','photo_visite','signature_client',
        'statut_sync','id_local_mobile','entreprise_id',
    ];
    protected $casts = [
        'date_visite'          => 'date',
        'heure_debut'          => 'datetime',
        'heure_fin'            => 'datetime',
        'date_prochaine_action'=> 'date',
        'latitude'             => 'decimal:7',
        'longitude'            => 'decimal:7',
    ];

    public function tournee() { return $this->belongsTo(Tournee::class, 'tournee_id'); }
    public function agent()   { return $this->belongsTo(AgentDsa::class, 'agent_dsa_id'); }
    public function client()  { return $this->belongsTo(Client::class, 'client_id'); }
    public function actions() { return $this->hasMany(VisiteAction::class, 'visite_id'); }
    public function entreprise()
    {
        return $this->belongsTo(Entreprise::class, 'entreprise_id');
    }
}