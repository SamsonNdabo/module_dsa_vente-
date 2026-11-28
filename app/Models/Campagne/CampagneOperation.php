<?php

namespace App\Models\Campagne;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\AgentDsa;
use App\Models\Produit;
use App\Models\Visite;
use App\Models\Facture;
use App\Models\Client;
use App\Models\PlainteSuggestion\Suggestion;
use App\Models\PlainteSuggestion\Plainte;
use App\Models\Epargne\ProduitEpargne;

class CampagneOperation extends Model
{
    use HasFactory;

    protected $table = 'campagne_operations';

    protected $fillable = [
        'id_campagne',
        'type_operation',
        'id_operation_source',
        'id_agent',
        'id_produit',
        'montant_operation',
        'quantite_operation',
        'date_operation',
        'compte_dans_objectif',
    ];

    protected $casts = [
        'date_operation'       => 'datetime',
        'compte_dans_objectif' => 'boolean',
        'montant_operation'    => 'decimal:2',
        'quantite_operation'   => 'integer',
    ];

    // ============================================================
    // RELATIONS DIRECTES (clés étrangères)
    // ============================================================

    public function campagne(): BelongsTo
    {
        return $this->belongsTo(Campagne::class, 'id_campagne');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(AgentDsa::class, 'id_agent');
    }

    public function produit(): BelongsTo
    {
        return $this->belongsTo(Produit::class, 'id_produit');
    }

    /**
     * Commissions générées pour cette opération.
     * Le lien se fait via `id_operation_source` (string).
     */
    public function commissions(): HasMany
    {
        return $this->hasMany(
            CommissionGeneree::class,
            'id_operation_source',
            'id_operation_source'
        );
    }

    // ============================================================
    // RÉCUPÉRATION DE LA SOURCE (approche corrigée)
    // ============================================================
    //
    // ⚠️ On ne peut PAS retourner une relation `belongsTo` depuis un `match()`.
    //    PHP exécute la méthode `belongsTo()` et `match` attend un résultat,
    //    pas une déclaration. C'est la source du ParseError.
    //
    //    Solution : méthode utilitaire qui charge l'objet à la demande,
    //    retourne une instance de Model ou null.

    public function chargerSource(): ?Model
    {
        // Sécurité : BONUS-xxx n'a pas de source externe
        if (str_starts_with((string) $this->id_operation_source, 'BONUS-')) {
            return null;
        }

        return match ($this->type_operation) {
            'CREATION_CLIENT'  => Client::find($this->id_operation_source),
            'VENTE'            => Facture::find($this->id_operation_source),
            'VISITE'           => Visite::find($this->id_operation_source),
            'COLLECTE_EPARGNE' => ProduitEpargne::find($this->id_operation_source),
            'PLAINTE'          => Plainte::find($this->id_operation_source),
            'SUGGESTION'       => Suggestion::find($this->id_operation_source),
            default            => null,
        };
    }

    // ============================================================
    // HELPERS MÉTIER
    // ============================================================

    /**
     * Indique si cette opération est un bonus de classement
     * (et non une opération terrain).
     */
    public function estBonus(): bool
    {
        return str_starts_with((string) $this->id_operation_source, 'BONUS-');
    }

    /**
     * Indique si cette opération est une commission d'opération.
     */
    public function estCommissionOperation(): bool
    {
        return ! $this->estBonus();
    }

    /**
     * Libellé français du type d'opération.
     */
    public function libelleType(): string
    {
        return match ($this->type_operation) {
            'CREATION_CLIENT'  => 'Création client',
            'VENTE'            => 'Vente',
            'VISITE'           => 'Visite',
            'COLLECTE_EPARGNE' => 'Collecte épargne',
            'PLAINTE'          => 'Plainte',
            'SUGGESTION'       => 'Suggestion',
            default            => $this->type_operation ?? '—',
        };
    }

    /**
     * Extrait l'ID de facture depuis "42:7" → 42
     * Utile pour retrouver la facture source d'une vente multi-produits.
     */
    public function factureId(): ?int
    {
        if ($this->type_operation !== 'VENTE') {
            return null;
        }

        $parts = explode(':', (string) $this->id_operation_source);

        return isset($parts[0]) ? (int) $parts[0] : null;
    }

    /**
     * Extrait l'ID de produit depuis "42:7" → 7
     */
    public function produitIdDepuisSource(): ?int
    {
        if ($this->type_operation !== 'VENTE') {
            return null;
        }

        $parts = explode(':', (string) $this->id_operation_source);

        return isset($parts[1]) ? (int) $parts[1] : null;
    }

    // ============================================================
    // SCOPES UTILES
    // ============================================================

    public function scopeVentes($query)
    {
        return $query->where('type_operation', 'VENTE');
    }

    public function scopeDuType($query, string $type)
    {
        return $query->where('type_operation', $type);
    }

    public function scopePourAgent($query, int $idAgent)
    {
        return $query->where('id_agent', $idAgent);
    }

    public function scopeDansObjectif($query)
    {
        return $query->where('compte_dans_objectif', true);
    }

    public function scopeEntreDates($query, $debut, $fin)
    {
        return $query->whereBetween('date_operation', [$debut, $fin]);
    }

    public function scopeBonus($query)
    {
        return $query->where('id_operation_source', 'LIKE', 'BONUS-%');
    }

    public function scopeSansBonus($query)
    {
        return $query->where('id_operation_source', 'NOT LIKE', 'BONUS-%');
    }
}