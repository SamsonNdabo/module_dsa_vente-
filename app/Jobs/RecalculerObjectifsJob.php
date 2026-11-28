<?php

namespace App\Jobs;

use App\Services\ObjectifService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class RecalculerObjectifsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(ObjectifService $service): void
    {
        $count = $service->recalculerTous();
        Log::info("RecalculerObjectifsJob : {$count} objectif(s) recalculé(s).");
    }
}