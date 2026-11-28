<?php

namespace App\Services\Agent;

use App\Models\{ObjectifAgent, Visite, CompteEpargne, TransactionEpargne};
use Carbon\Carbon;

class ObjectifService
{
    /**
     * Recalcule la valeur réalisée d'un objectif.
     * Sécurisé contre : stdClass, casts cassés, dates nulles.
     */
    public function recalculer(ObjectifAgent $obj): float
    {
        //  1. Recharger depuis la DB → garantit un vrai ObjectifAgent (pas stdClass)
        $obj = ObjectifAgent::find($obj->id);
        if (!$obj) return 0;

        //  2. Parser les dates en Carbon quoi qu'il arrive (string, Carbon, null…)
        $debut = $this->toCarbon($obj->date_debut)?->startOfDay();
        $fin   = $this->toCarbon($obj->date_fin)?->endOfDay();

        if (!$debut || !$fin) {
            // Dates invalides → on ne peut pas calculer
            return 0;
        }

        $valeur = match ($obj->type_indicateur) {
            'NB_VISITES'          => $this->compterVisites($obj, $debut, $fin),
            'NB_COMPTES_OUVERTS'  => $this->compterComptesOuverts($obj, $debut, $fin),
            'VOLUME_DEPOT'        => $this->volumeParType($obj, $debut, $fin, 'DEPOT'),
            'VOLUME_RETRAIT'      => $this->volumeParType($obj, $debut, $fin, 'RETRAIT'),
            'COMMISSIONS'         => $this->sommeCommissions($obj, $debut, $fin),
            'NB_NOUVEAUX_CLIENTS' => $this->compterNouveauxClients($obj, $debut, $fin),
            default               => 0,
        };

        // Statut automatique
        $cible  = (float) $obj->valeur_cible;
        $statut = 'ACTIF';
        if ($cible > 0) {
            if ($valeur >= $cible) $statut = 'ATTEINT';
            elseif (now()->greaterThan($fin)) $statut = 'NON_ATTEINT';
        }

        $obj->update([
            'valeur_realisee' => $valeur,
            'statut'          => $statut,
        ]);

        return $valeur;
    }

    /**
     * Recalcule tous les objectifs actifs (pour le job nocturne).
     * Itère par IDs → évite les problèmes de chunkById / stdClass.
     */
    public function recalculerTous(): int
    {
        $count = 0;

        $ids = ObjectifAgent::query()
            ->whereIn('statut', ['ACTIF', 'ATTEINT', 'DEPASSE', 'NON_ATTEINT'])
            ->where('date_fin', '>=', now()->subDays(30))
            ->pluck('id');

        foreach ($ids as $id) {
            $obj = ObjectifAgent::find($id);   //  vrai modèle à chaque itération
            if ($obj) {
                $this->recalculer($obj);
                $count++;
            }
        }

        return $count;
    }

    // ============================================================
    // HELPER — Convertit n'importe quelle valeur en Carbon
    // ============================================================
    protected function toCarbon($value): ?Carbon
    {
        if ($value instanceof Carbon)           return $value->copy();
        if ($value instanceof \DateTimeInterface) return Carbon::instance($value);
        if ($value === null || $value === '')   return null;

        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ============================================================
    // HELPERS MÉTIER
    // ============================================================
    protected function compterVisites(ObjectifAgent $obj, Carbon $debut, Carbon $fin): float
    {
        return (float) Visite::where('agent_dsa_id', $obj->agent_dsa_id)
            ->whereBetween('date_visite', [$debut->toDateString(), $fin->toDateString()])
            ->count();
    }

    protected function compterComptesOuverts(ObjectifAgent $obj, Carbon $debut, Carbon $fin): float
    {
        return (float) CompteEpargne::where('agent_dsa_id', $obj->agent_dsa_id)
            ->whereBetween('date_ouverture', [$debut->toDateString(), $fin->toDateString()])
            ->when($obj->produit_epargne_id, fn($q) => $q->where('produit_epargne_id', $obj->produit_epargne_id))
            ->when($obj->partenaire_id,      fn($q) => $q->where('partenaire_id', $obj->partenaire_id))
            ->count();
    }

    protected function volumeParType(ObjectifAgent $obj, Carbon $debut, Carbon $fin, string $type): float
    {
        return (float) TransactionEpargne::where('agent_dsa_id', $obj->agent_dsa_id)
            ->where('type_operation', $type)
            ->where('statut', 'CONFIRMEE')
            ->whereBetween('date_operation', [$debut, $fin])
            ->when($obj->partenaire_id, fn($q) => $q->where('partenaire_id', $obj->partenaire_id))
            ->when($obj->produit_epargne_id, function ($q) use ($obj) {
                $q->whereHas('compte', fn($q2) => $q2->where('produit_epargne_id', $obj->produit_epargne_id));
            })
            ->sum('montant');
    }

    protected function sommeCommissions(ObjectifAgent $obj, Carbon $debut, Carbon $fin): float
    {
        return (float) TransactionEpargne::where('agent_dsa_id', $obj->agent_dsa_id)
            ->where('statut', 'CONFIRMEE')
            ->whereBetween('date_operation', [$debut, $fin])
            ->sum('commission_dsa');
    }

    protected function compterNouveauxClients(ObjectifAgent $obj, Carbon $debut, Carbon $fin): float
    {
        return (float) CompteEpargne::where('agent_dsa_id', $obj->agent_dsa_id)
            ->whereBetween('date_ouverture', [$debut->toDateString(), $fin->toDateString()])
            ->distinct()
            ->count('client_id');
    }
}