<?php

namespace App\Http\Resources;

use App\Enums\AgentStatut;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class AgentDsaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $u = $this->whenLoaded('utilisateur', fn () => $this->utilisateur, null);
        $prefs = is_array($u?->preferences) ? $u->preferences : [];

        // Extraction prénom / nom depuis nom_complet si non stockés séparément
        $prenom = $u?->prenom ?? $prefs['prenom'] ?? null;
        $nom = $u?->nom ?? $prefs['nom'] ?? null;

        if ((! $prenom || ! $nom) && ! empty($u?->nom_complet)) {
            $parts = preg_split('/\s+/', trim($u->nom_complet), 2);
            $prenom = $prenom ?? ($parts[0] ?? null);
            $nom = $nom ?? ($parts[1] ?? null);
        }

        // Pièce d'identité : masquer le numéro (sensible)
        $pieceNumeroMasque = null;
        if (! empty($this->piece_identite_numero)) {
            $len = strlen($this->piece_identite_numero);
            $pieceNumeroMasque = $len > 4
                ? str_repeat('*', $len - 4) . substr($this->piece_identite_numero, -4)
                : str_repeat('*', $len);
        }

        return [
            // ─── Identité agent
            'id'   => $this->id,
            'code' => $this->code,

            // ─── Données personnelles
            // `sexe` : source unique = agents_dsa.sexe (plus de fallback preferences)
            'prenom'          => $prenom,
            'nom'             => $nom,
            'nom_complet'     => $u?->nom_complet ?? null,
            'email'           => $u?->email ?? null,
            'telephone'       => $this->telephone ?? $u?->telephone ?? null,
            'nom_utilisateur' => $u?->nom_utilisateur ?? null,
            'sexe'            => $this->sexe ?? $u?->sexe ?? null,
            'adresse'         => $this->adresse ?? $prefs['adresse'] ?? $u?->adresse ?? null,
            'province'        => $prefs['province'] ?? $u?->province ?? null,
            'ville'           => $prefs['ville'] ?? $u?->ville ?? null,
            'commune'         => $prefs['commune'] ?? $u?->commune ?? null,
            'photo_url'       => $u?->photo_profil
                ? Storage::disk('public')->url($u->photo_profil)
                : null,

            // ─── Pièce d'identité (métier AgentDsa, jamais en clair)
            'piece_identite' => [
                'type'           => $this->piece_identite_type,
                'numero_masque'  => $pieceNumeroMasque,
                'fichier_existe' => ! empty($this->piece_identite_fichier),
            ],

            // ─── Statut & RH
            'statut'           => $this->statut instanceof AgentStatut
                ? $this->statut->value
                : $this->statut,
            'date_embauche'    => $this->date_embauche?->toDateString(),
            'date_resiliation' => $this->date_resiliation?->toDateString(),
            'objectifs'        => $this->objectifs,

            // ─── Rattachement
            'zone_id'        => $this->zone_id,
            'zone'           => $this->whenLoaded('zone', fn () => $this->zone ? [
                'id'   => $this->zone->id,
                'code' => $this->zone->code,
                'nom'  => $this->zone->nom,
            ] : null),
            'superviseur_id' => $this->superviseur_id,
            'superviseur'    => $this->whenLoaded('superviseur', fn () => $this->superviseur ? [
                'id'          => $this->superviseur->id,
                'nom_complet' => $this->superviseur->nom_complet,
                'email'       => $this->superviseur->email,
            ] : null),

            // ─── Relations secondaires
            'statut_historiques' => $this->whenLoaded('statutHistoriques'),
            'affectations'       => $this->whenLoaded('affectations'),

            // ─── Métadonnées
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}