<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Carte SIM d'un client : numéro de téléphone + date + statut (ACTIVE / DESACTIVE), avec sa preuve.
 * Les colonnes de lien (produit, facture, ligne, commande, agent, référence) sont renseignées par le système.
 */
class ActivationSim extends Model
{
    public const STATUT_ACTIVE = 'ACTIVE';
    public const STATUT_DESACTIVE = 'DESACTIVE';

    /** Deux statuts, pas plus. */
    public const STATUTS = [self::STATUT_ACTIVE, self::STATUT_DESACTIVE];

    protected $table = 'activations_sim';

    protected $fillable = [
        'reference',
        'client_id',
        'agent_dsa_id',
        'produit_id',
        'facture_id',
        'ligne_facture_id',
        'commande_id',
        'numero_telephone',
        'statut',
        'date_statut',
        'preuve_fichier_ref',
        'preuve_mime_type',
        'preuve_taille_octets',
        'preuve_uploaded_by',
        'notes',
    ];

    protected $casts = [
        'date_statut' => 'date',
        'preuve_taille_octets' => 'integer',
    ];

    /** Le chemin du fichier n'est jamais exposé : la preuve se télécharge par l'endpoint dédié. */
    protected $hidden = ['preuve_fichier_ref'];

    protected $appends = ['a_preuve'];

    /* ─── Relations ─── */

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function agentDsa(): BelongsTo
    {
        return $this->belongsTo(AgentDsa::class, 'agent_dsa_id');
    }

    public function produit(): BelongsTo
    {
        return $this->belongsTo(Produit::class, 'produit_id');
    }

    public function facture(): BelongsTo
    {
        return $this->belongsTo(Facture::class, 'facture_id');
    }

    public function commande(): BelongsTo
    {
        return $this->belongsTo(CommandeClient::class, 'commande_id');
    }

    public function preuveUploadeePar(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'preuve_uploaded_by');
    }

    /* ─── Helpers ─── */

    public function estActive(): bool
    {
        return $this->statut === self::STATUT_ACTIVE;
    }

    public function aPreuve(): bool
    {
        return ! empty($this->preuve_fichier_ref);
    }

    public function getAPreuveAttribute(): bool
    {
        return $this->aPreuve();
    }

    /* ─── Scopes ─── */

    public function scopeActives(Builder $q): Builder
    {
        return $q->where('statut', self::STATUT_ACTIVE);
    }

    public function scopeSansPreuve(Builder $q): Builder
    {
        return $q->where(fn (Builder $w) => $w->whereNull('preuve_fichier_ref')->orWhere('preuve_fichier_ref', ''));
    }

    public function scopePourClient(Builder $q, int $clientId): Builder
    {
        return $q->where('client_id', $clientId);
    }

    public function scopePourAgent(Builder $q, int $agentId): Builder
    {
        return $q->where('agent_dsa_id', $agentId);
    }

    /** Admin : tout ; superviseur : son périmètre ; agent : ses cartes ; autres : rien. */
    public function scopeVisiblePour(Builder $q, Utilisateur $u): Builder
    {
        if ($u->hasRole(['SUPER_ADMIN', 'ADMIN_DSA'])) {
            return $q;
        }

        if ($u->hasRole('AGENT_DSA')) {
            return $q->whereIn('agent_dsa_id', AgentDsa::where('utilisateur_id', $u->id)->select('id'));
        }

        if ($u->hasRole('SUPERVISEUR_DSA')) {
            return $q->whereIn('agent_dsa_id', AgentDsa::visiblePour($u)->select('id'));
        }

        return $q->whereRaw('1 = 0');
    }
}