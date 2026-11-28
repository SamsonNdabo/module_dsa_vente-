<?php

namespace App\Models\Entrprise;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\{Zone, AgentDsa\AgentDsa, Visite\Visite};

class Entreprise extends Model
{
    use HasFactory;
    protected $table = 'entreprises';

    protected $fillable = [
        'nom_legal', 'nom_commercial', 'secteur', 'telephone',
        'email', 'adresse', 'ville', 'zone_id', 'cree_par_dsa_id',
    ];

    public function zone()       { return $this->belongsTo(Zone::class); }
    public function creeParDsa() { return $this->belongsTo(AgentDsa::class, 'cree_par_dsa_id'); }
    public function visites()    { return $this->hasMany(Visite::class); }
}