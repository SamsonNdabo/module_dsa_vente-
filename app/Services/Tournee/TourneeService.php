<?php

namespace App\Services\Tournee;

use App\Models\{AgentDsa, Tournee, Visite};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TourneeService
{
    public function __construct(
        protected NumeroService $numeroService
    ) {}

    // ============================================================
    // DÉMARRER
    // ============================================================

    public function demarrer(array $data, int $userId): Tournee
    {
        return DB::transaction(function () use ($data, $userId) {
            $agent = AgentDsa::findOrFail($data['agent_dsa_id']);

            // Refus si une tournée est déjà en cours pour cet agent
            $enCours = Tournee::where('agent_dsa_id', $agent->id)
                ->where('statut', 'EN_COURS')
                ->exists();

            if ($enCours) {
                throw ValidationException::withMessages([
                    'agent_dsa_id' => 'Cet agent a déjà une tournée en cours. Clôturez-la avant d\'en démarrer une nouvelle.',
                ]);
            }

            // Zone : fournie, sinon fallback sur la zone de l'agent
            $zoneId = $data['zone_id'] ?? $agent->zone_id;

            $reference = $this->numeroService->generer('TOURNEE', 'Ymd');

            $tournee = Tournee::create([
                'reference'         => $reference,
                'agent_dsa_id'      => $agent->id,
                'zone_id'           => $zoneId,
                'date_tournee'      => $data['date_tournee']    ?? now()->toDateString(),
                'heure_debut'       => $data['heure_debut']     ?? now(),
                'latitude_debut'    => $data['latitude_debut']  ?? null,
                'longitude_debut'   => $data['longitude_debut'] ?? null,
                'statut'            => 'EN_COURS',
                'objectif_visites'  => $data['objectif_visites'] ?? null,
                'nb_visites_realisees' => 0,
                'commentaire'       => $data['commentaire']     ?? null,
                'id_local_mobile'   => $data['id_local_mobile'] ?? null,
                'synchronise'       => false,
            ]);

            $tournee->logAudit('CREATE', null, $tournee->toArray(), 'Démarrage tournée');

            return $tournee;
        });
    }

    // ============================================================
    // CLÔTURER — le FRONT fournit la distance (plus de calcul backend)
    // ============================================================

    public function cloturer(Tournee $tournee, array $data, int $userId): Tournee
    {
        return DB::transaction(function () use ($tournee, $data) {
            $tournee = Tournee::lockForUpdate()->findOrFail($tournee->id);

            if ($tournee->statut !== 'EN_COURS') {
                throw ValidationException::withMessages([
                    'statut' => 'Seule une tournée EN_COURS peut être clôturée.',
                ]);
            }

            // B2 : la distance est obligatoire à la clôture
            if (!isset($data['distance_parcourue_km']) || $data['distance_parcourue_km'] === null) {
                throw ValidationException::withMessages([
                    'distance_parcourue_km' => 'La distance parcourue est obligatoire pour clôturer une tournée.',
                ]);
            }

            $avant = $tournee->toArray();

            $tournee->update([
                'statut'                => 'CLOTUREE',
                'heure_fin'             => $data['heure_fin']             ?? now(),
                'latitude_fin'          => $data['latitude_fin']          ?? null,
                'longitude_fin'         => $data['longitude_fin']         ?? null,
                'distance_parcourue_km' => $data['distance_parcourue_km'],
                'commentaire'           => $data['commentaire']           ?? $tournee->commentaire,
                'nb_visites_realisees'  => $tournee->visites()->count(),
            ]);

            $tournee->logAudit('UPDATE', $avant, $tournee->fresh()->toArray(), 'Clôture tournée');

            return $tournee->fresh();
        });
    }

    // ============================================================
    // ANNULER
    // ============================================================

    public function annuler(Tournee $tournee, int $userId, ?string $motif = null): Tournee
    {
        return DB::transaction(function () use ($tournee, $motif) {
            $tournee = Tournee::lockForUpdate()->findOrFail($tournee->id);

            if (in_array($tournee->statut, ['CLOTUREE', 'ANNULEE'], true)) {
                throw ValidationException::withMessages([
                    'statut' => "Une tournée {$tournee->statut} ne peut pas être annulée.",
                ]);
            }

            $avant = $tournee->toArray();
            $tournee->update([
                'statut'      => 'ANNULEE',
                'commentaire' => $motif ?? $tournee->commentaire,
            ]);

            $tournee->logAudit('CANCEL', $avant, $tournee->fresh()->toArray(),
                'Annulation tournée' . ($motif ? " — {$motif}" : ''));

            return $tournee->fresh();
        });
    }
}