<?php
// app/Models/Livraison.php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Livraison extends Model
{
    use HasFactory;

    protected $table = 'livraisons';

    public const STATUTS_DSA = ['EN_ATTENTE', 'LIVREE', 'ECHEC'];

    protected $fillable = [
        'reference', 'commande_id', 'client_id', 'statut',
        'transporteur', 'numero_suivi',
        'adresse_livraison', 'nom_destinataire', 'telephone_destinataire',
        'instructions_livraison',
        'date_pris_en_charge', 'date_livraison_estimee', 'date_livraison_reelle',
        'historique_statuts', 'preuve_livraison', 'motif_echec',
        'livreur_id', 'succursale_id',
    ];

    protected $casts = [
        'adresse_livraison'    => 'array',
        'historique_statuts'   => 'array',
        'preuve_livraison'     => 'array',
        'date_pris_en_charge'  => 'datetime',
        'date_livraison_estimee'=> 'datetime',
        'date_livraison_reelle'=> 'datetime',
        'created_at'           => 'datetime',
        'updated_at'           => 'datetime',
    ];

    protected $attributes = [
        'historique_statuts' => '[]',
        'preuve_livraison'   => '[]',
    ];

    /* =============================================
       RELATIONS
       ============================================= */

    public function commande()
    {
        return $this->belongsTo(CommandeClient::class, 'commande_id');
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function livreur()
    {
        return $this->belongsTo(Utilisateur::class, 'livreur_id');
    }

    public function succursale()
    {
        return $this->belongsTo(Succursale::class);
    }

    public function factures()
    {
        return $this->hasMany(Facture::class, 'livraison_id');
    }

    /* =============================================
       MÉTHODES MÉTIER
       ============================================= */

    public function ajouterHistorique(string $statut, string $description): void
    {
        $historique = $this->historique_statuts ?? [];
        $historique[] = [
            'date'        => now()->toDateTimeString(),
            'statut'      => $statut,
            'description' => $description,
        ];
        $this->historique_statuts = $historique;
        $this->save();
    }

    /** Créer une livraison DSA depuis une facture. */
    public static function creerDepuisFacture(Facture $facture, Utilisateur $agent): self
    {
        $facture->loadMissing(['client']);

        $adresse = $facture->metadata['adresse_livraison']
            ?? $facture->client?->adresse
            ?? null;

        return self::create([
            'reference'              => 'LIV-' . now()->format('YmdHis') . '-' . $facture->id,
            'commande_id'            => null,
            'client_id'              => $facture->client_id,
            'statut'                 => 'EN_ATTENTE',
            'transporteur'           => null,
            'numero_suivi'           => null,
            'adresse_livraison'      => $adresse ? ['adresse' => $adresse] : [],
            'nom_destinataire'       => $facture->client?->nom_complet,
            'telephone_destinataire' => $facture->client?->telephone,
            'instructions_livraison' => $facture->metadata['notes_livraison'] ?? null,
            'date_pris_en_charge'    => null,
            'date_livraison_estimee' => now()->addDays(2),
            'date_livraison_reelle'  => null,
            'historique_statuts'     => [[
                'date'        => now()->toDateTimeString(),
                'statut'      => 'EN_ATTENTE',
                'description' => "Livraison créée depuis la facture {$facture->reference}",
            ]],
            'preuve_livraison'       => [],
            'motif_echec'            => null,
            'livreur_id'             => $agent->id,
            'succursale_id'          => $facture->succursale_id,
        ]);
    }

    /** Marquer livrée avec preuve uploadée. */
    public function marquerLivreeDsa(array $preuve, ?string $notes = null): void
    {
        $this->statut = 'LIVREE';
        $this->date_livraison_reelle = now();

        $preuveExistante = $this->preuve_livraison ?? [];
        $this->preuve_livraison = array_merge($preuveExistante, $preuve);
        $this->save();

        $this->ajouterHistorique('LIVREE', $notes ?: 'Livraison effectuée avec preuve');
    }

    public function marquerEchec(string $motif): void
    {
        $this->statut = 'ECHEC';
        $this->motif_echec = $motif;
        $this->save();

        $this->ajouterHistorique('ECHEC', "Échec de livraison : {$motif}");
    }

    public function estLivree(): bool
    {
        return $this->statut === 'LIVREE';
    }

    public function getDernierStatutAttribute(): ?array
    {
        $h = $this->historique_statuts;
        return !empty($h) ? end($h) : null;
    }
}