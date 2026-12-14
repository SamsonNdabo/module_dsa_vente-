<?php

namespace App\Services\Numero;

use App\Models\NumeroSequence\NumeroSequence;
use Illuminate\Support\Facades\DB;

class NumeroService
{
    /**
     * Génère un numéro atomique : {prefix}-{periode}-{numero padé}
     * Ex : EP-2026-000001, TXEP-20260930-0001, VIS-20260930-0001, TOUR-20260930-0001
     */
    public function generer(string $code, string $formatPeriode = 'Y'): string
    {
        return DB::transaction(function () use ($code, $formatPeriode) {
            $periode = now()->format($formatPeriode);
            $config  = $this->configPour($code);

            $seq = NumeroSequence::where('code', $code)
                ->where('periode', $periode)
                ->lockForUpdate()
                ->first();

            if (!$seq) {
                $seq = NumeroSequence::create([
                    'code'             => $code,
                    'prefix'           => $config['prefix'],
                    'periode'          => $periode,
                    'dernier_numero'   => 0,
                    'longueur_padding' => $config['padding'],
                ]);
            }

            $seq->dernier_numero++;
            $seq->save();

            $numero = str_pad($seq->dernier_numero, $seq->longueur_padding, '0', STR_PAD_LEFT);
            return "{$seq->prefix}-{$periode}-{$numero}";
        });
    }

    protected function configPour(string $code): array
    {
        return match ($code) {
            'EPARGNE_COMPTE'      => ['prefix' => 'EP',   'padding' => 6],
            'TRANSACTION_EPARGNE' => ['prefix' => 'TXEP', 'padding' => 4],
            'TRANSACTION_GLOBALE' => ['prefix' => 'TXG', 'padding' => 6],
            'VISITE'              => ['prefix' => 'VIS',  'padding' => 4],
            'TOURNEE'             => ['prefix' => 'TOUR', 'padding' => 4],
            'AGENT_DSA'           => ['prefix' => 'DSA',  'padding' => 4],
            'CLIENT'              => ['prefix' => 'CLI', 'padding' => 4],
            default               => ['prefix' => strtoupper(substr($code, 0, 4)), 'padding' => 6],
        };
    }
}