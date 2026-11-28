<?php

namespace App\Jobs;

use App\Models\{CommissionPartenaire, Utilisateur};
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\{DB, Log};

class AlertesCommissionsEnRetardJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $joursSeuil = 30;

    public function handle(): void
    {
        $enRetard = CommissionPartenaire::query()
            ->whereIn('statut', ['CALCULEE', 'CONFIRMEE'])
            ->where('created_at', '<', now()->subDays($this->joursSeuil))
            ->select(
                'partenaire_id',
                DB::raw('COUNT(*) as nb'),
                DB::raw('SUM(montant_theorique) as montant'),
                DB::raw('MIN(created_at) as plus_ancienne')
            )
            ->groupBy('partenaire_id')
            ->with('partenaire:id,nom')
            ->get();

        if ($enRetard->isEmpty()) {
            Log::info("[AlertesCommissions] Aucune commission en retard > {$this->joursSeuil} jours.");
            return;
        }

        // Récupérer les superviseurs/admins à notifier
        $destinataires = Utilisateur::whereHas('role', function ($q) {
            $q->whereIn('code', ['SUPERVISEUR', 'SUPER_ADMIN', 'ADMIN_SYSTEME']);
        })->get();

        foreach ($enRetard as $groupe) {
            $message = "⚠️ {$groupe->nb} commission(s) en attente de "
                . "{$groupe->partenaire?->nom} totalisant "
                . number_format((float) $groupe->montant, 2) . " CDF "
                . "(plus ancienne : {$groupe->plus_ancienne}).";

            Log::warning("[AlertesCommissions] {$message}");

            // Si tu as un système de notifications :
            // \Notification::send($destinataires, new CommissionEnRetardNotification($groupe));
        }

        Log::info("[AlertesCommissions] {$enRetard->count()} partenaire(s) notifié(s).");
    }
}