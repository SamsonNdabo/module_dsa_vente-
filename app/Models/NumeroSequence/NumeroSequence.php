<?php

namespace App\Models\NumeroSequence;

use Illuminate\Database\Eloquent\Model;

class NumeroSequence extends Model
{
    protected $table = 'numero_sequences';
    protected $fillable = ['code', 'prefix', 'periode', 'dernier_numero', 'longueur_padding'];
}