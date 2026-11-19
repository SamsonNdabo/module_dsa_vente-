<?php

namespace App\Services;

use App\Enums\AgentStatut;
use App\Models\AgentDsa;
use App\Models\Utilisateur;
use App\Models\Zone;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Zones : la succursale d'une zone est TOUJOURS celle de son superviseur (jamais saisie).
 * Les agents de la zone (superviseur de l'agent, succursale de son compte POS) suivent la zone.
 */
class ZoneService
{
    /**
     * Étape 1 — création de la zone.
     * Superviseur choisi dans le formulaire → succursale_id de la zone = succursale du superviseur.
     */
    public function creer(array $d, Utilisateur $auteur): Zone
    {
        return DB::transaction(function () use ($d, $auteur) {
            $superviseur = $this->superviseurValide((int) $d['superviseur_id']);

            $zone = Zone::create(array_merge(Arr::except($d, ['succursale_id']), [
                'superviseur_id' => $superviseur->id,
                'succursale_id' => $superviseur->succursale_id,
                'actif' => $d['actif'] ?? true,
            ]));

            $auteur->logAudit('DSA_ZONE_CREEE', null, [
                'zone_id' => $zone->id,
                'code' => $zone->code,
                'superviseur_id' => $zone->superviseur_id,
                'succursale_id' => $zone->succursale_id,
            ]);

            return $zone->load(['superviseur:id,nom_complet,email', 'succursale:id,nom']);
        });
    }

    /**
     * Modification : la succursale est recalculée depuis le superviseur. Si le superviseur (ou sa succursale)
     * change, les agents de la zone suivent automatiquement.
     */
    public function modifier(Zone $zone, array $d, Utilisateur $auteur): Zone
    {
        return DB::transaction(function () use ($zone, $d, $auteur) {
            $zone = Zone::lockForUpdate()->findOrFail($zone->id);

            $avant = $zone->only(['code', 'nom', 'superviseur_id', 'succursale_id', 'actif']);

            $superviseur = $this->superviseurValide((int) $d['superviseur_id']);

            $d = Arr::except($d, ['succursale_id']);
            $d['superviseur_id'] = $superviseur->id;
            $d['succursale_id'] = $superviseur->succursale_id;

            $change = (int) $zone->superviseur_id !== (int) $superviseur->id
                || (int) $zone->succursale_id !== (int) $superviseur->succursale_id;

            $zone->update($d);

            if ($change) {
                $this->propagerAuxAgents($zone, $auteur);
            }

            $auteur->logAudit('DSA_ZONE_MODIFIEE', $avant, $zone->only(['code', 'nom', 'superviseur_id', 'succursale_id', 'actif']));

            return $zone->fresh(['superviseur:id,nom_complet,email', 'succursale:id,nom']);
        });
    }

    /** Une zone qui a (ou a eu) des agents ne se supprime pas : la désactiver (actif = false). */
    public function supprimer(Zone $zone, Utilisateur $auteur): void
    {
        $nombre = AgentDsa::where('zone_id', $zone->id)->count();

        if ($nombre > 0) {
            throw ValidationException::withMessages([
                'zone' => "Impossible de supprimer : {$nombre} agent(s) rattaché(s). Désactivez la zone à la place.",
            ]);
        }

        $auteur->logAudit('DSA_ZONE_SUPPRIMEE', $zone->only(['id', 'code', 'nom']), null);

        $zone->delete();
    }

    /* ═══════════════════════════════════════════════════════════
       INTERNE
       ═══════════════════════════════════════════════════════════ */

    /** Le superviseur doit exister, être actif et avoir une succursale (c'est elle que la zone reprend). */
    private function superviseurValide(int $id): Utilisateur
    {
        $superviseur = Utilisateur::find($id);

        if (! $superviseur) {
            throw ValidationException::withMessages(['superviseur_id' => 'Superviseur introuvable.']);
        }

        if ($superviseur->statut !== 'ACTIF') {
            throw ValidationException::withMessages(['superviseur_id' => "Ce superviseur n'est pas actif."]);
        }

        if (empty($superviseur->succursale_id)) {
            throw ValidationException::withMessages([
                'superviseur_id' => "Ce superviseur n'est rattaché à aucune succursale : rattachez-le d'abord à une succursale.",
            ]);
        }

        return $superviseur;
    }

    /**
     * Les agents non résiliés de la zone reprennent le superviseur et la succursale de la zone.
     * Mises à jour modèle par modèle : les compteurs d'employés des succursales restent justes.
     */
    private function propagerAuxAgents(Zone $zone, Utilisateur $auteur): void
    {
        AgentDsa::query()
            ->where('zone_id', $zone->id)
            ->where('statut', '!=', AgentStatut::RESILIE->value)
            ->with('utilisateur')
            ->get()
            ->each(function (AgentDsa $agent) use ($zone, $auteur) {
                if ((int) $agent->superviseur_id !== (int) $zone->superviseur_id) {
                    $agent->affectations()->whereNull('date_fin')->update(['date_fin' => now()]);

                    $agent->update(['superviseur_id' => $zone->superviseur_id]);

                    $agent->affectations()->create([
                        'zone_id' => $zone->id,
                        'superviseur_id' => $zone->superviseur_id,
                        'date_debut' => now(),
                        'effectue_par' => $auteur->id,
                    ]);
                }

                if ($agent->utilisateur && (int) $agent->utilisateur->succursale_id !== (int) $zone->succursale_id) {
                    $agent->utilisateur->update(['succursale_id' => $zone->succursale_id]);
                }
            });
    }
}