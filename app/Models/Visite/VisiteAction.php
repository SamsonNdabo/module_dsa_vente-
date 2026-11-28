<?php

namespace App\Models\Visite;

use Illuminate\Database\Eloquent\Model;
use App\Traits\Auditable;

class VisiteAction extends Model
{
    protected $table = 'visite_actions';
    public $timestamps = false;
    protected $fillable = ['visite_id','utilisateur_id','action','details','created_at'];
    protected $casts = ['created_at' => 'datetime'];

    public function visite()      { return $this->belongsTo(Visite::class, 'visite_id'); }
    public function utilisateur() { return $this->belongsTo(Utilisateur::class, 'utilisateur_id'); }
}