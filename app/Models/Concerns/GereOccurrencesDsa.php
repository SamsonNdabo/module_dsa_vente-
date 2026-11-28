<?php

namespace App\Models\Concerns;

use App\Models\AgentDsa;
use App\Models\CommandeOccurrence;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * À ajouter au modèle CommandeClient : `use \App\Models\Concerns\GereOccurrencesDsa;`
 * (ajoute agent_dsa_id aux champs remplissables et les relations occurrences / agentDsa).
 */
trait GereOccurrencesDsa
{
    public function initializeGereOccurrencesDsa(): void
    {
        $this->mergeFillable(['agent_dsa_id']);
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(CommandeOccurrence::class, 'commande_id')->orderBy('numero');
    }

    public function agentDsa(): BelongsTo
    {
        return $this->belongsTo(AgentDsa::class, 'agent_dsa_id');
    }

    /** Commande DSA = rattachée à un agent (les commandes e-commerce n'en ont pas). */
    public function estDsa(): bool
    {
        return $this->getAttribute('agent_dsa_id') !== null;
    }

    /** Première occurrence non terminée : c'est son statut que la commande reprend. */
    public function occurrenceCourante(): ?CommandeOccurrence
    {
        return $this->occurrences()->whereNotIn('statut', config('dsa_commandes.terminaux', ['LIVREE', 'ANNULEE']))->first();
    }
}