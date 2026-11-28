<?php

namespace App\Models\Zone;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\Auditable;

class Zone extends Model
{
    use Auditable, HasFactory;
    protected $table = 'zones';
    protected $fillable = ['code','nom','region','ville','superviseur_id','coordonnees_centre','rayon_km','actif'];
    protected $casts = ['coordonnees_centre' => 'array', 'actif' => 'boolean', 'rayon_km' => 'decimal:2'];

    public function superviseur() { return $this->belongsTo(Utilisateur::class, 'superviseur_id'); }
    public function agents()      { return $this->hasMany(AgentDsa::class, 'zone_id'); }
    public function tournees()    { return $this->hasMany(Tournee::class, 'zone_id'); }
}