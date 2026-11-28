<?php

namespace App\Services\Agent;

use App\Enums\AgentStatut;
use App\Models\AgentDsa;
use App\Models\Role;
use App\Models\Utilisateur;
use App\Models\Zone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AgentDsaService
{
    /**
     * Crée un agent DSA + son compte POS (TOUJOURS).
     *
     * @return array{agent: AgentDsa}
     */
    public function creer(array $d, Utilisateur $auteur): array
    {
        return DB::transaction(function () use ($d, $auteur) {
            $zone = $this->zoneAffectable((int) ($d['zone_id'] ?? 0));

            // Succursale de la zone → compte POS de l'agent.
            $d['succursale_id'] = $zone->succursale_id;

            $user = $this->creerUtilisateurPos($d, $auteur);

            $agent = AgentDsa::create([
                'code'                   => 'TMP-' . Str::uuid(),
                'utilisateur_id'         => $user->id,
                'succursale_id'          => $zone->succursale_id,
                'zone_id'                => $zone->id,
                'superviseur_id'         => $zone->superviseur_id,
                'sexe'                   => $d['sexe'] ?? null,
                'telephone'              => $d['telephone'] ?? null,
                'adresse'                => $d['adresse'] ?? null,
                'piece_identite_type'    => $d['piece_identite_type'],
                'piece_identite_numero'  => $d['piece_identite_numero'],
                'piece_identite_fichier' => $d['piece_identite_fichier'] ?? null,
                'date_embauche'          => $d['date_embauche'],
                'date_resiliation'       => null,
                'statut'                 => AgentStatut::ACTIF,
                'objectifs'              => $d['objectifs'] ?? null,
                'created_by'             => $auteur->id,
            ]);

            $agent->update(['code' => sprintf('AGT-%05d', $agent->id)]);

            $agent->statutHistoriques()->create([
                'ancien_statut'  => null,
                'nouveau_statut' => AgentStatut::ACTIF->value,
                'motif'          => 'Création',
                'effectue_par'   => $auteur->id,
            ]);

            $agent->affectations()->create([
                'zone_id'        => $zone->id,
                'superviseur_id' => $zone->superviseur_id,
                'date_debut'     => now(),
                'effectue_par'   => $auteur->id,
            ]);

            $auteur->logAudit('DSA_AGENT_CREE', null, [
                'agent_id'       => $agent->id,
                'code'           => $agent->code,
                'utilisateur_id' => $user->id,
                'zone_id'        => $zone->id,
                'succursale_id'  => $zone->succursale_id,
            ]);

            return ['agent' => $agent->fresh(['utilisateur', 'zone', 'superviseur'])];
        });
    }

    /** Modification du profil (hors statut, zone et superviseur : ils ont leurs propres méthodes). */
    public function modifier(AgentDsa $agent, array $d, Utilisateur $auteur): AgentDsa
    {
        return DB::transaction(function () use ($agent, $d, $auteur) {
            $avant = $agent->only(array_keys($d));

            // Mise à jour des colonnes sur `agents_dsa`
            // NB : `sexe` est volontairement mis à jour sur agents_dsa (source unique).
            $agent->update(
                collect($d)->except([
                    'prenom', 'nom', 'email', 'province', 'ville', 'commune',
                    'photo', 'photo_path', 'zone_id', 'superviseur_id', 'succursale_id', 'statut',
                ])->all()
            );

            // Mise à jour des informations personnelles sur `utilisateurs`
            if ($agent->utilisateur) {
                $user = $agent->utilisateur;
                $prefs = is_array($user->preferences) ? $user->preferences : [];

                // `sexe` n'est plus dupliqué dans les préférences.
                foreach (['prenom', 'nom', 'adresse', 'province', 'ville', 'commune'] as $champ) {
                    if (array_key_exists($champ, $d)) {
                        $prefs[$champ] = $d[$champ];
                    }
                }

                $nomComplet = $user->nom_complet;
                if (isset($d['prenom']) || isset($d['nom'])) {
                    $prenom = $d['prenom'] ?? ($prefs['prenom'] ?? explode(' ', (string) $user->nom_complet, 2)[0] ?? '');
                    $nom = $d['nom'] ?? ($prefs['nom'] ?? explode(' ', (string) $user->nom_complet, 2)[1] ?? '');
                    $nomComplet = trim($prenom . ' ' . $nom);
                }

                $updatesUser = array_filter([
                    'nom_complet'  => $nomComplet,
                    'email'        => $d['email'] ?? null,
                    'telephone'    => $d['telephone'] ?? null,
                    'photo_profil' => $d['photo_path'] ?? null,
                ], fn ($v) => ! is_null($v));

                $updatesUser['preferences'] = $prefs;

                $user->fill($updatesUser)->save();
            }

            $auteur->logAudit('DSA_AGENT_MODIFIE', $avant, $d);

            return $agent->fresh(['utilisateur', 'zone', 'superviseur']);
        });
    }

    public function changerStatut(AgentDsa $agent, AgentStatut $cible, ?string $motif, Utilisateur $auteur): AgentDsa
    {
        return DB::transaction(function () use ($agent, $cible, $motif, $auteur) {
            $agent = AgentDsa::lockForUpdate()->findOrFail($agent->id);

            if (! $agent->statut->peutPasserA($cible)) {
                throw ValidationException::withMessages([
                    'statut' => "Transition {$agent->statut->value} → {$cible->value} non autorisée.",
                ]);
            }

            if ($cible !== AgentStatut::ACTIF && blank($motif)) {
                throw ValidationException::withMessages(['motif' => 'Le motif est obligatoire.']);
            }

            $ancien = $agent->statut;

            $agent->update([
                'statut'           => $cible,
                'date_resiliation' => $cible === AgentStatut::RESILIE ? now()->toDateString() : $agent->date_resiliation,
            ]);

            $agent->statutHistoriques()->create([
                'ancien_statut'  => $ancien->value,
                'nouveau_statut' => $cible->value,
                'motif'          => $motif,
                'effectue_par'   => $auteur->id,
            ]);

            // Résiliation : l'affectation en cours est clôturée (l'historique reste).
            if ($cible === AgentStatut::RESILIE) {
                $agent->affectations()->whereNull('date_fin')->update(['date_fin' => now()]);
            }

            if ($agent->utilisateur) {
                $user = $agent->utilisateur;
                $user->update(['statut' => $cible->value]);

                if ($cible !== AgentStatut::ACTIF) {
                    $user->revokeAllTokens();
                    Cache::forget('user-is-online-' . $user->id);
                }
            }

            $auteur->logAudit('DSA_AGENT_STATUT', ['statut' => $ancien->value], [
                'agent_id' => $agent->id,
                'statut'   => $cible->value,
                'motif'    => $motif,
            ]);

            return $agent->fresh(['utilisateur', 'zone', 'superviseur']);
        });
    }

    /**
     * Change l'agent de zone (agent unique).
     */
    public function affecter(AgentDsa $agent, int $zoneId, Utilisateur $auteur): AgentDsa
    {
        return $this->affecterMultiple([$agent->id], $zoneId, $auteur)->first();
    }

    /**
     * Affecte un ou plusieurs agents DSA à une zone en une seule transaction.
     *
     * @param  int[]  $agentIds
     */
    public function affecterMultiple(array $agentIds, int $zoneId, Utilisateur $auteur): Collection
    {
        $agentIds = array_values(array_unique(array_map('intval', $agentIds)));

        return DB::transaction(function () use ($agentIds, $zoneId, $auteur) {
            $zone = $this->zoneAffectable($zoneId);
            $now = now();

            $agents = AgentDsa::whereIn('id', $agentIds)
                ->lockForUpdate()
                ->with('utilisateur')
                ->get()
                ->keyBy('id');

            if ($agents->count() !== count($agentIds)) {
                $manquants = array_diff($agentIds, $agents->keys()->all());
                throw ValidationException::withMessages([
                    'agent_ids' => ['Agent(s) introuvable(s) : ' . implode(', ', $manquants)],
                ]);
            }

            foreach ($agentIds as $id) {
                /** @var AgentDsa $agent */
                $agent = $agents->get($id);

                if ($agent->statut === AgentStatut::RESILIE) {
                    throw ValidationException::withMessages([
                        'agent_ids' => ["L'agent #{$agent->id} ({$agent->nomComplet()}) est résilié et ne peut pas être affecté."],
                    ]);
                }

                if ((int) $agent->zone_id === (int) $zone->id) {
                    throw ValidationException::withMessages([
                        'agent_ids' => ["L'agent #{$agent->id} ({$agent->nomComplet()}) est déjà affecté à cette zone."],
                    ]);
                }
            }

            $affectes = collect();

            foreach ($agentIds as $id) {
                /** @var AgentDsa $agent */
                $agent = $agents->get($id);

                $agent->affectations()->whereNull('date_fin')->update(['date_fin' => $now]);

                $agent->update([
                    'zone_id'        => $zone->id,
                    'superviseur_id' => $zone->superviseur_id,
                    'succursale_id'  => $zone->succursale_id,
                ]);

                if ($agent->utilisateur) {
                    $agent->utilisateur->update(['succursale_id' => $zone->succursale_id]);
                }

                $agent->affectations()->create([
                    'zone_id'        => $zone->id,
                    'superviseur_id' => $zone->superviseur_id,
                    'date_debut'     => $now,
                    'effectue_par'   => $auteur->id,
                ]);

                $auteur->logAudit('DSA_AGENT_AFFECTE', null, [
                    'agent_id'       => $agent->id,
                    'zone_id'        => $zone->id,
                    'superviseur_id' => $zone->superviseur_id,
                    'succursale_id'  => $zone->succursale_id,
                ]);

                $affectes->push($agent->fresh(['utilisateur', 'zone', 'superviseur']));
            }

            return $affectes;
        });
    }

    /* ═══════════════════════════════════════════════════════════
       INTERNE
       ═══════════════════════════════════════════════════════════ */

    private function zoneAffectable(int $zoneId): Zone
    {
        $zone = Zone::find($zoneId);

        if (! $zone) {
            throw ValidationException::withMessages(['zone_id' => 'La zone sélectionnée est introuvable.']);
        }

        if (! $zone->actif) {
            throw ValidationException::withMessages(['zone_id' => "La zone « {$zone->nom} » est inactive."]);
        }

        if (! $zone->superviseur_id) {
            throw ValidationException::withMessages(['zone_id' => "La zone « {$zone->nom} » n'a pas de superviseur."]);
        }

        if (! $zone->succursale_id) {
            throw ValidationException::withMessages([
                'zone_id' => "La zone « {$zone->nom} » n'a pas de succursale : réenregistrez la zone pour reprendre celle de son superviseur.",
            ]);
        }

        return $zone;
    }

    private function creerUtilisateurPos(array $d, Utilisateur $auteur): Utilisateur
    {
        $role = Role::where('code', 'AGENT_DSA')->first();

        if (! $role) {
            throw ValidationException::withMessages([
                'role' => "Le rôle AGENT_DSA n'existe pas. Créez-le d'abord.",
            ]);
        }

        // NB : `sexe` n'est plus stocké dans les préférences → source unique = agents_dsa.sexe
        $preferences = array_filter([
            'prenom'   => $d['prenom'] ?? null,
            'nom'      => $d['nom'] ?? null,
            'adresse'  => $d['adresse'] ?? null,
            'province' => $d['province'] ?? null,
            'ville'    => $d['ville'] ?? null,
            'commune'  => $d['commune'] ?? null,
        ], fn ($v) => ! is_null($v));

        $user = Utilisateur::create([
            'role_id'             => $role->id,
            'succursale_id'       => $d['succursale_id'],
            'matricule'           => $this->matriculeUnique(),
            'nom_complet'         => trim(($d['prenom'] ?? '') . ' ' . ($d['nom'] ?? '')),
            'email'               => $d['email'],
            'telephone'           => $d['telephone'] ?? null,
            'nom_utilisateur'     => $d['nom_utilisateur'] ?? $this->nomUtilisateurUnique($d['prenom'] ?? 'agent', $d['nom'] ?? ''),
            'password_hash'       => Hash::make($d['mot_de_passe']),
            'photo_profil'        => $d['photo_path'] ?? null,
            'preferences'         => $preferences,
            'statut'              => AgentStatut::ACTIF->value,
            'date_expiration_mdp' => now()->addMonths(3),
        ]);

        $auteur->logAudit('POS_UTILISATEUR_CREE', null, [
            'utilisateur_id' => $user->id,
            'email'          => $d['email'],
            'role'           => 'AGENT_DSA',
            'succursale_id'  => $d['succursale_id'],
            'source'         => 'creation_agent_dsa',
        ]);

        return $user;
    }

    private function matriculeUnique(): string
    {
        do {
            $matricule = 'AGT-DSA-' . strtoupper(Str::random(6));
        } while (Utilisateur::withTrashed()->where('matricule', $matricule)->exists());

        return $matricule;
    }

    private function nomUtilisateurUnique(string $prenom, string $nom): string
    {
        $base = Str::of($prenom . '.' . $nom)->ascii()->lower()->replaceMatches('/[^a-z0-9.]/', '')->toString();
        $base = $base !== '' ? $base : 'agent';

        $nomUtilisateur = $base;
        $i = 1;

        while (Utilisateur::withTrashed()->where('nom_utilisateur', $nomUtilisateur)->exists()) {
            $nomUtilisateur = $base . $i++;
        }

        return $nomUtilisateur;
    }
}