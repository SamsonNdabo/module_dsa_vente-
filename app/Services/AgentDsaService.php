<?php

namespace App\Services;

use App\Enums\AgentStatut;
use App\Models\AgentDsa;
use App\Models\Role;
use App\Models\Utilisateur;
use App\Models\Zone;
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
     * Étape 2 :
     *  - zone obligatoire (active, avec succursale) ;
     *  - la succursale du compte POS est celle de la zone (jamais saisie) ;
     *  - le superviseur de l'agent est celui de la zone ;
     *  - mot de passe saisi par l'admin.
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
                'code' => 'TMP-'.Str::uuid(),
                'utilisateur_id' => $user->id,
                'zone_id' => $zone->id,
                'superviseur_id' => $zone->superviseur_id,
                'prenom' => $d['prenom'],
                'nom' => $d['nom'],
                'sexe' => $d['sexe'],
                'telephone' => $d['telephone'] ?? null,
                'adresse' => $d['adresse'] ?? null,
                'province' => $d['province'],
                'ville' => $d['ville'],
                'commune' => $d['commune'] ?? null,
                'photo_path' => $d['photo_path'] ?? null,
                'piece_identite_type' => $d['piece_identite_type'],
                'piece_identite_numero' => $d['piece_identite_numero'],
                'piece_identite_fichier' => $d['piece_identite_fichier'] ?? null,
                'date_embauche' => $d['date_embauche'],
                'date_resiliation' => null,
                'statut' => AgentStatut::ACTIF,
                'objectifs' => $d['objectifs'] ?? null,
                'created_by' => $auteur->id,
            ]);

            $agent->update(['code' => sprintf('AGT-%05d', $agent->id)]);

            $agent->statutHistoriques()->create([
                'ancien_statut' => null,
                'nouveau_statut' => AgentStatut::ACTIF->value,
                'motif' => 'Création',
                'effectue_par' => $auteur->id,
            ]);

            $agent->affectations()->create([
                'zone_id' => $zone->id,
                'superviseur_id' => $zone->superviseur_id,
                'date_debut' => now(),
                'effectue_par' => $auteur->id,
            ]);

            $auteur->logAudit('DSA_AGENT_CREE', null, [
                'agent_id' => $agent->id,
                'code' => $agent->code,
                'utilisateur_id' => $user->id,
                'zone_id' => $zone->id,
                'succursale_id' => $zone->succursale_id,
            ]);

            return ['agent' => $agent->fresh(['utilisateur', 'zone'])];
        });
    }

    /** Modification du profil (hors statut, zone et superviseur : ils ont leurs propres méthodes). */
    public function modifier(AgentDsa $agent, array $d, Utilisateur $auteur): AgentDsa
    {
        return DB::transaction(function () use ($agent, $d, $auteur) {
            $avant = $agent->only(array_keys($d));

            $agent->update(collect($d)->except(['email', 'zone_id', 'superviseur_id', 'succursale_id', 'statut'])->all());

            if ($agent->utilisateur) {
                $agent->utilisateur->fill(array_filter([
                    'nom_complet' => $agent->nom_complet,
                    'email' => $d['email'] ?? null,
                    'telephone' => $d['telephone'] ?? null,
                ]))->save();
            }

            $auteur->logAudit('DSA_AGENT_MODIFIE', $avant, $d);

            return $agent->fresh(['utilisateur', 'zone']);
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
                'statut' => $cible,
                'date_resiliation' => $cible === AgentStatut::RESILIE ? now()->toDateString() : $agent->date_resiliation,
            ]);

            $agent->statutHistoriques()->create([
                'ancien_statut' => $ancien->value,
                'nouveau_statut' => $cible->value,
                'motif' => $motif,
                'effectue_par' => $auteur->id,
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
                    Cache::forget('user-is-online-'.$user->id);
                }
            }

            $auteur->logAudit('DSA_AGENT_STATUT', ['statut' => $ancien->value], [
                'agent_id' => $agent->id,
                'statut' => $cible->value,
                'motif' => $motif,
            ]);

            return $agent->fresh(['utilisateur', 'zone']);
        });
    }

    /**
     * Change l'agent de zone : superviseur = celui de la nouvelle zone, et la succursale du compte POS
     * devient celle de la nouvelle zone.
     */
    public function affecter(AgentDsa $agent, int $zoneId, Utilisateur $auteur): AgentDsa
    {
        return DB::transaction(function () use ($agent, $zoneId, $auteur) {
            $agent = AgentDsa::lockForUpdate()->findOrFail($agent->id);

            if ($agent->statut === AgentStatut::RESILIE) {
                throw ValidationException::withMessages(['statut' => 'Un agent résilié ne peut plus être affecté.']);
            }

            $zone = $this->zoneAffectable($zoneId);

            if ((int) $agent->zone_id === (int) $zone->id) {
                throw ValidationException::withMessages(['zone_id' => 'Cet agent est déjà affecté à cette zone.']);
            }

            $agent->affectations()->whereNull('date_fin')->update(['date_fin' => now()]);

            $agent->update([
                'zone_id' => $zone->id,
                'superviseur_id' => $zone->superviseur_id,
            ]);

            // Succursale du compte POS = succursale de la zone.
            if ($agent->utilisateur) {
                $agent->utilisateur->update(['succursale_id' => $zone->succursale_id]);
            }

            $agent->affectations()->create([
                'zone_id' => $zone->id,
                'superviseur_id' => $zone->superviseur_id,
                'date_debut' => now(),
                'effectue_par' => $auteur->id,
            ]);

            $auteur->logAudit('DSA_AGENT_AFFECTE', null, [
                'agent_id' => $agent->id,
                'zone_id' => $zone->id,
                'superviseur_id' => $zone->superviseur_id,
                'succursale_id' => $zone->succursale_id,
            ]);

            return $agent->fresh(['utilisateur', 'zone']);
        });
    }

        /**
     * Affecte un ou plusieurs agents DSA à une zone en une seule transaction.
     *
     * @param  int[]  $agentIds
     * @return \Illuminate\Database\Eloquent\Collection<int, AgentDsa>
     */
    public function affecterMultiple(array $agentIds, int $zoneId, Utilisateur $auteur)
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

            // Vérification globale avant modification (évite les affectations partielles)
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
                    'zone_id' => $zone->id,
                    'superviseur_id' => $zone->superviseur_id,
                ]);

                if ($agent->utilisateur) {
                    $agent->utilisateur->update(['succursale_id' => $zone->succursale_id]);
                }

                $agent->affectations()->create([
                    'zone_id' => $zone->id,
                    'superviseur_id' => $zone->superviseur_id,
                    'date_debut' => $now,
                    'effectue_par' => $auteur->id,
                ]);

                $auteur->logAudit('DSA_AGENT_AFFECTE', null, [
                    'agent_id' => $agent->id,
                    'zone_id' => $zone->id,
                    'superviseur_id' => $zone->superviseur_id,
                    'succursale_id' => $zone->succursale_id,
                ]);

                $affectes->push($agent->fresh(['utilisateur', 'zone']));
            }

            return $affectes;
        });
    }



    /* ═══════════════════════════════════════════════════════════
       INTERNE
       ═══════════════════════════════════════════════════════════ */

    /** Zone où l'on peut affecter un agent : existante, active, avec superviseur et succursale. */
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

    /**
     * Crée l'utilisateur POS de l'agent (toujours). Mot de passe SAISI par l'admin.
     * La succursale (déjà fixée par la zone) est reprise telle quelle.
     */
    private function creerUtilisateurPos(array $d, Utilisateur $auteur): Utilisateur
    {
        $role = Role::where('code', 'AGENT_DSA')->first();

        if (! $role) {
            throw ValidationException::withMessages([
                'role' => "Le rôle AGENT_DSA n'existe pas. Créez-le d'abord.",
            ]);
        }

        $user = Utilisateur::create([
            'role_id' => $role->id,
            'succursale_id' => $d['succursale_id'],
            'matricule' => $this->matriculeUnique(),
            'nom_complet' => trim($d['prenom'].' '.$d['nom']),
            'email' => $d['email'],
            'telephone' => $d['telephone'] ?? null,
            'nom_utilisateur' => $d['nom_utilisateur'] ?? $this->nomUtilisateurUnique($d['prenom'], $d['nom']),
            'password_hash' => Hash::make($d['mot_de_passe']),
            'statut' => AgentStatut::ACTIF->value,
            'date_expiration_mdp' => now()->addMonths(3),
        ]);

        $auteur->logAudit('POS_UTILISATEUR_CREE', null, [
            'utilisateur_id' => $user->id,
            'email' => $d['email'],
            'role' => 'AGENT_DSA',
            'succursale_id' => $d['succursale_id'],
            'source' => 'creation_agent_dsa',
        ]);

        return $user;
    }

    private function matriculeUnique(): string
    {
        do {
            $matricule = 'AGT-DSA-'.strtoupper(Str::random(6));
        } while (Utilisateur::withTrashed()->where('matricule', $matricule)->exists());

        return $matricule;
    }

    private function nomUtilisateurUnique(string $prenom, string $nom): string
    {
        $base = Str::of($prenom.'.'.$nom)->ascii()->lower()->replaceMatches('/[^a-z0-9.]/', '')->toString();
        $base = $base !== '' ? $base : 'agent';

        $nomUtilisateur = $base;
        $i = 1;

        while (Utilisateur::withTrashed()->where('nom_utilisateur', $nomUtilisateur)->exists()) {
            $nomUtilisateur = $base.$i++;
        }

        return $nomUtilisateur;
    }
}