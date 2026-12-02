<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

class CommandeOccurrence extends Model
{
    protected $table = 'commande_occurrences';

    private const UNITES_PAR_DEFAUT = [
        'jour' => ['JOUR', 'JOURS', 'DAY', 'DAYS', 'QUOTIDIEN'],
        'semaine' => ['SEMAINE', 'SEMAINES', 'WEEK', 'WEEKS', 'HEBDOMADAIRE'],
        'mois' => ['MOIS', 'MONTH', 'MONTHS', 'MENSUEL'],
        'an' => ['AN', 'ANS', 'ANNEE', 'ANNEES', 'YEAR', 'YEARS', 'ANNUEL'],
    ];

    protected $fillable = [
        'commande_id',
        'numero',
        'date_prevue',
        'statut',
        'statut_logistique',
        'date_paiement',
        'date_preparation',
        'date_expedition',
        'date_livraison',
        'paiement_id',
        'details',
        'historique',
        'motif_annulation',
        'annulee_at',
    ];

    protected $casts = [
        'numero' => 'integer',
        'date_prevue' => 'date',
        'date_paiement' => 'datetime',
        'date_preparation' => 'datetime',
        'date_expedition' => 'datetime',
        'date_livraison' => 'datetime',
        'annulee_at' => 'datetime',
        'details' => 'array',
        'historique' => 'array',
    ];

    public function commande(): BelongsTo
    {
        return $this->belongsTo(CommandeClient::class, 'commande_id');
    }

    public function livraison(): HasOne
    {
        return $this->hasOne(Livraison::class, 'occurrence_id');
    }

    public function estTerminale(): bool
    {
        return in_array($this->statut, config('dsa_commandes.terminaux', ['LIVREE', 'ANNULEE']), true);
    }

    /* ═══════════════════════════════════════════════════════════
       DATES DES OCCURRENCES (sans accès base : testable seule)
       ═══════════════════════════════════════════════════════════ */

    /**
     * Dates des occurrences d'une commande.
     * Commande simple : une occurrence à la date souhaitée. Récurrente : une date tous les $pas (jour / semaine / mois / an)
     * jusqu'au nombre d'occurrences OU à la date de fin, selon la première limite atteinte.
     *
     * @return list<Carbon>
     *
     * @throws ValidationException
     */
    public static function calculerDates(
        ?CarbonInterface $debut,
        bool $recurrente,
        ?string $type,
        int $pas,
        ?int $nombre,
        ?CarbonInterface $fin,
        ?int $max = null,
    ): array {
        $max = max(1, $max ?? (int) config('dsa_commandes.occurrences_max', 366));
        $debut = ($debut ? Carbon::instance($debut) : Carbon::today())->startOfDay();

        if (! $recurrente) {
            return [$debut];
        }

        if (! $nombre && ! $fin) {
            throw ValidationException::withMessages([
                'recurrence_nb_occurrences' => "Une commande récurrente exige un nombre d'occurrences ou une date de fin.",
            ]);
        }

        if ($nombre && $nombre > $max) {
            throw ValidationException::withMessages([
                'recurrence_nb_occurrences' => "Maximum {$max} occurrences par commande.",
            ]);
        }

        $unite = self::unite((string) $type);
        $pas = max(1, $pas);
        $fin = $fin ? Carbon::instance($fin)->endOfDay() : null;

        $dates = [];

        for ($i = 0; $i < $max; $i++) {
            $date = self::avancer($debut, $unite, $pas * $i);

            if ($fin && $date->gt($fin)) {
                break;
            }

            $dates[] = $date;

            if ($nombre && count($dates) >= $nombre) {
                break;
            }
        }

        if (! $dates) {
            throw ValidationException::withMessages([
                'recurrence_date_fin' => 'La date de fin précède la première occurrence.',
            ]);
        }

        return $dates;
    }

    public static function unite(string $type): string
    {
        $t = strtoupper(trim($type));
        $configUnites = config('dsa_commandes.unites_recurrence');
        $unites = is_array($configUnites) && ! empty($configUnites)
            ? $configUnites
            : self::UNITES_PAR_DEFAUT;

        foreach ($unites as $unite => $mots) {
            if (! is_array($mots)) {
                continue;
            }

            foreach ($mots as $mot) {
                $motNormalise = strtoupper(trim((string) $mot));
                if ($t !== '' && $motNormalise !== '' && str_contains($t, $motNormalise)) {
                    return (string) $unite;
                }
            }
        }

        throw ValidationException::withMessages([
            'recurrence_type' => "Type de récurrence inconnu : « {$type} ».",
        ]);
    }

    private static function avancer(Carbon $debut, string $unite, int $n): Carbon
    {
        return match ($unite) {
            'jour' => $debut->copy()->addDays($n),
            'semaine' => $debut->copy()->addWeeks($n),
            'mois' => $debut->copy()->addMonthsNoOverflow($n),   // 31 janvier + 1 mois = 28 février
            'an' => $debut->copy()->addYearsNoOverflow($n),
            default => throw ValidationException::withMessages([
                'recurrence_type' => "Unité de récurrence non prise en charge : « {$unite} ».",
            ]),
        };
    }
}