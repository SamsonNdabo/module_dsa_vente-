<?php
// app/Models/Livraison.php

namespace App\Models;

use App\Traits\HasVisibilityScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Livraison extends Model
{
    use HasFactory, HasVisibilityScope;

    protected $table = 'livraisons';

    protected $fillable = [
        'reference',
        'commande_id',
        'client_id',
        'statut',
        'transporteur',
        'numero_suivi',
        'adresse_livraison',
        'nom_destinataire',
        'telephone_destinataire',
        'instructions_livraison',
        'date_pris_en_charge',
        'date_livraison_estimee',
        'date_livraison_reelle',
        'historique_statuts',
        'preuve_livraison',
        'motif_echec',
        'livreur_id',
        'succursale_id',
    ];

    protected $casts = [
        'adresse_livraison' => 'array',
        'historique_statuts' => 'array',
        'preuve_livraison' => 'array',
        'date_pris_en_charge' => 'datetime',
        'date_livraison_estimee' => 'datetime',
        'date_livraison_reelle' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $attributes = [
        'historique_statuts' => '[]',
        'preuve_livraison' => '[]',
    ];

    // =============================================
    // RELATIONS
    // =============================================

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

    // =============================================
    // MÉTHODES MÉTIER
    // =============================================

    /**
     * Ajouter un historique de statut
     */
    public function ajouterHistorique(
        string $statut,
        string $description
    ): void {
        $historique = $this->historique_statuts ?? [];

        $historique[] = [
            'date' => now()->toDateTimeString(),
            'statut' => $statut,
            'description' => $description,
        ];

        $this->historique_statuts = $historique;
        $this->save();
    }

    /**
     * Marquer la livraison comme prise en charge
     */
    public function marquerPriseEnCharge(): void
    {
        $this->statut = 'PRISE_EN_CHARGE';
        $this->date_pris_en_charge = now();
        $this->save();

        $this->ajouterHistorique('PRISE_EN_CHARGE', 'Livraison prise en charge');
    }

    /**
     * Marquer la livraison comme livrée
     */
    public function marquerLivree(array $preuve = []): void
    {
        $this->statut = 'LIVREE';
        $this->date_livraison_reelle = now();

        $preuveExistante = $this->preuve_livraison ?? [];
        $this->preuve_livraison = array_merge(
            is_array($preuveExistante) ? $preuveExistante : [],
            $preuve
        );

        $this->save();

        $this->ajouterHistorique('LIVREE', 'Livraison effectuée avec succès');
    }

    /**
     * Marquer la livraison comme échouée
     */
    public function marquerEchec(string $motif): void
    {
        $this->statut = 'ECHOUEE';
        $this->motif_echec = $motif;
        $this->save();

        $this->ajouterHistorique('ECHOUEE', "Échec de livraison: {$motif}");
    }

    /**
     * Annuler la livraison
     */
    public function annuler(?string $motif = null): void
    {
        if (in_array($this->statut, ['LIVREE', 'ANNULEE'], true)) {
            return;
        }

        $this->statut = 'ANNULEE';

        $this->ajouterHistorique(
            'ANNULEE',
            $motif
                ? "Livraison annulée : {$motif}"
                : "Livraison annulée suite à l'annulation de la commande"
        );

        $this->save();
    }

    /**
     * Mettre à jour le numéro de suivi
     */
    public function mettreAJourSuivi(string $numeroSuivi, ?string $transporteur = null): void
    {
        $this->numero_suivi = $numeroSuivi;
        if ($transporteur) {
            $this->transporteur = $transporteur;
        }
        $this->save();

        $this->ajouterHistorique(
            'SUIVI_MIS_A_JOUR',
            "Numéro de suivi: {$numeroSuivi}" . ($transporteur ? " - {$transporteur}" : '')
        );
    }

    /**
     * Récupérer le dernier statut
     */
    public function getDernierStatutAttribute(): ?array
    {
        $historique = $this->historique_statuts ?? [];
        return !empty($historique) ? end($historique) : null;
    }
}