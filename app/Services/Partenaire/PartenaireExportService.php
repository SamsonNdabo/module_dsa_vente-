<?php

namespace App\Services\Partenaire;

use App\Models\Partenaire\Partenaire;
use App\Models\Partenaire\PartenaireCommissionRecue;
use App\Models\Campagne\Campagne;
use App\Models\Campagne\CampagneOperation;
use App\Models\Campagne\CampagneAgent;
use App\Models\Campagne\CommissionGeneree;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\Export; // ✅ AJOUT MAJEUR
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Illuminate\Support\Facades\DB;

class PartenaireExportService
{
    public function __construct(private PartenaireService $partenaireService) {}

    // ============================================================
    // 1. RAPPORT COMPLET (JSON)
    // ============================================================

    public function construireRapport(int $idPartenaire, ?string $dateDebut = null, ?string $dateFin = null): array
    {
        return [
            'identification'  => $this->identification($idPartenaire),
            'resume'          => $this->resume($idPartenaire, $dateDebut, $dateFin),
            'produits'        => $this->produits($idPartenaire, $dateDebut, $dateFin),
            'agents'          => $this->agents($idPartenaire, $dateDebut, $dateFin),
            'transactions'    => $this->transactions($idPartenaire, $dateDebut, $dateFin),
            'commissions'     => $this->commissions($idPartenaire, $dateDebut, $dateFin),
            'meta' => [
                'genere_le'   => now()->format('d/m/Y H:i:s'),
                'periode'     => [
                    'debut' => $dateDebut ?? 'Depuis le début',
                    'fin'   => $dateFin ?? 'Aujourd\'hui',
                ],
                'version'     => '1.0',
            ],
        ];
    }

    private function identification(int $idPartenaire): array
    {
        $partenaire = Partenaire::findOrFail($idPartenaire);

        return [
            'id'          => $partenaire->id,
            'code'        => $partenaire->code,
            'nom'         => $partenaire->nom,
            'type'        => $partenaire->type_partenaire,
            'email'       => $partenaire->email,
            'telephone'   => $partenaire->telephone,
            'nom_contact' => $partenaire->nom_contact,
            'statut'      => $partenaire->statut,
        ];
    }

    private function resume(int $idPartenaire, ?string $dateDebut, ?string $dateFin): array
    {
        $campagnesQuery = Campagne::where('id_partenaire', $idPartenaire);
        if ($dateDebut) $campagnesQuery->where('date_debut', '>=', $dateDebut);
        if ($dateFin)   $campagnesQuery->where('date_fin',   '<=', $dateFin);

        $idsCampagnes = $campagnesQuery->pluck('id');

        $operations = CampagneOperation::whereIn('id_campagne', $idsCampagnes)
            ->where('compte_dans_objectif', true);

        $nbOperations = (clone $operations)->count();
        $caTotal      = (clone $operations)->sum('montant_operation');

        $commissionsQuery = CommissionGeneree::where('id_partenaire', $idPartenaire);
        if ($dateDebut) $commissionsQuery->where('created_at', '>=', $dateDebut);
        if ($dateFin)   $commissionsQuery->where('created_at', '<=', $dateFin);

        $commissionsTotal     = (clone $commissionsQuery)->sum('montant_calcule');
        $commissionsPayees    = (clone $commissionsQuery)->where('statut', 'PAYEE')->sum('montant_calcule');
        $commissionsEnAttente = (clone $commissionsQuery)->whereIn('statut', ['CALCULEE', 'VALIDEE'])->sum('montant_calcule');

        return [
            'nb_campagnes'    => $idsCampagnes->count(),
            'nb_operations'   => $nbOperations,
            'ca_total'        => round($caTotal, 2),
            'commissions'     => [
                'total'      => round($commissionsTotal, 2),
                'payees'     => round($commissionsPayees, 2),
                'en_attente' => round($commissionsEnAttente, 2),
            ],
        ];
    }

    private function produits(int $idPartenaire, ?string $dateDebut, ?string $dateFin): array
    {
        $campagnesQuery = Campagne::where('id_partenaire', $idPartenaire);
        if ($dateDebut) $campagnesQuery->where('date_debut', '>=', $dateDebut);
        if ($dateFin)   $campagnesQuery->where('date_fin',   '<=', $dateFin);

        $idsCampagnes = $campagnesQuery->pluck('id');

        return CampagneOperation::whereIn('id_campagne', $idsCampagnes)
            ->where('compte_dans_objectif', true)
            ->whereNotNull('id_produit')
            ->select(
                'id_produit',
                DB::raw('SUM(quantite_operation) as quantite_vendue'),
                DB::raw('SUM(montant_operation) as ca_total')
            )
            ->groupBy('id_produit')
            ->with('produit:id,nom,code_barre')
            ->get()
            ->map(fn($row) => [
                'id_produit'      => $row->id_produit,
                'produit'         => $row->produit?->nom,
                'code_barre'      => $row->produit?->code_barre,
                'quantite_vendue' => (int) $row->quantite_vendue,
                'ca_total'        => round($row->ca_total, 2),
            ])
            ->toArray();
    }

    private function agents(int $idPartenaire, ?string $dateDebut, ?string $dateFin): array
    {
        $campagnesQuery = Campagne::where('id_partenaire', $idPartenaire);
        if ($dateDebut) $campagnesQuery->where('date_debut', '>=', $dateDebut);
        if ($dateFin)   $campagnesQuery->where('date_fin',   '<=', $dateFin);

        $idsCampagnes = $campagnesQuery->pluck('id');

        $agentsIds = CampagneAgent::whereIn('id_campagne', $idsCampagnes)
            ->distinct('id_agent')->pluck('id_agent');

        $agents = \App\Models\AgentDsa::with('utilisateur')
            ->whereIn('id', $agentsIds)->get()->keyBy('id');

        return $agentsIds->map(function ($idAgent) use ($idsCampagnes, $agents) {
            $operations = CampagneOperation::whereIn('id_campagne', $idsCampagnes)
                ->where('id_agent', $idAgent)
                ->where('compte_dans_objectif', true);

            $agent = $agents[$idAgent] ?? null;

            return [
                'id_agent'      => $idAgent,
                'agent'         => $agent?->utilisateur?->nom_complet ?? 'Inconnu',
                'telephone'     => $agent?->telephone,
                'nb_operations' => (clone $operations)->count(),
                'ca_genere'     => round((clone $operations)->sum('montant_operation'), 2),
                'commissions'   => round(
                    CommissionGeneree::whereIn('id_campagne', $idsCampagnes)
                        ->where('id_agent', $idAgent)
                        ->sum('montant_calcule'),
                    2
                ),
            ];
        })->sortByDesc('ca_genere')->values()->toArray();
    }

    private function transactions(int $idPartenaire, ?string $dateDebut, ?string $dateFin): array
    {
        $campagnesQuery = Campagne::where('id_partenaire', $idPartenaire);
        if ($dateDebut) $campagnesQuery->where('date_debut', '>=', $dateDebut);
        if ($dateFin)   $campagnesQuery->where('date_fin',   '<=', $dateFin);

        $idsCampagnes = $campagnesQuery->pluck('id');

        return CampagneOperation::whereIn('id_campagne', $idsCampagnes)
            ->with(['agent.utilisateur', 'produit', 'campagne:id,code,nom'])
            ->orderByDesc('date_operation')
            ->get()
            ->map(fn($op) => [
                'date'          => $op->date_operation?->format('d/m/Y H:i'),
                'campagne'      => $op->campagne?->code,
                'type'          => $op->type_operation,
                'agent'         => $op->agent?->utilisateur?->nom_complet ?? '',
                'produit'       => $op->produit?->nom,
                'quantite'      => $op->quantite_operation,
                'montant'       => round((float) $op->montant_operation, 2),
                'reference'     => $op->id_operation_source,
            ])
            ->toArray();
    }

    private function commissions(int $idPartenaire, ?string $dateDebut, ?string $dateFin): array
    {
        $query = CommissionGeneree::where('id_partenaire', $idPartenaire);

        if ($dateDebut) $query->where('created_at', '>=', $dateDebut);
        if ($dateFin)   $query->where('created_at', '<=', $dateFin);

        $commissions = $query->with(['agent.utilisateur', 'regle', 'campagne:id,code'])
            ->orderByDesc('created_at')
            ->get();

        $bonus = $commissions
            ->filter(fn($c) => str_starts_with((string) $c->id_operation_source, 'BONUS-'))
            ->sum('montant_calcule');

        $operations = $commissions
            ->reject(fn($c) => str_starts_with((string) $c->id_operation_source, 'BONUS-'))
            ->sum('montant_calcule');

        $parStatut = $commissions->groupBy('statut')->map(fn($g) => round($g->sum('montant_calcule'), 2));

        return [
            'total'                  => round($commissions->sum('montant_calcule'), 2),
            'commissions_operations' => round($operations, 2),
            'bonus_total'            => round($bonus, 2),
            'par_statut'             => [
                'CALCULEE' => $parStatut->get('CALCULEE', 0),
                'VALIDEE'  => $parStatut->get('VALIDEE', 0),
                'PAYEE'    => $parStatut->get('PAYEE', 0),
                'ANNULEE'  => $parStatut->get('ANNULEE', 0),
            ],
            'detail' => $commissions->map(fn($c) => [
                'reference'  => $c->id_operation_source,
                'campagne'   => $c->campagne?->code,
                'agent'      => $c->agent?->utilisateur?->nom_complet ?? '',
                'indicateur' => $c->regle?->type_indicateur,
                'montant'    => round((float) $c->montant_calcule, 2),
                'statut'     => $c->statut,
                'date'       => $c->created_at?->format('d/m/Y H:i'),
            ])->toArray(),
        ];
    }

    // ============================================================
    // 2. EXPORT EXCEL
    // ============================================================

    public function exporterExcel(Partenaire $partenaire, ?string $dateDebut = null, ?string $dateFin = null)
    {
        $feuilles = $this->preparerFeuilles($partenaire->id, $dateDebut, $dateFin);

        $suffixePeriode = '';
        if ($dateDebut || $dateFin) {
            $suffixePeriode = '_' . ($dateDebut ?? 'debut') . '_' . ($dateFin ?? 'fin');
        }

        $nomFichier = 'Rapport_Partenaire_' . $partenaire->code . $suffixePeriode . '.xlsx';

        return Excel::download(new PartenaireRapportExcelExport($feuilles), $nomFichier);
    }

    private function preparerFeuilles(int $idPartenaire, ?string $dateDebut, ?string $dateFin): array
    {
        $rapport = $this->construireRapport($idPartenaire, $dateDebut, $dateFin);

        return [
            '01_Resume'       => $this->feuilleResume($rapport),
            '02_Produits'     => $this->feuilleProduits($rapport),
            '03_Agents'       => $this->feuilleAgents($rapport),
            '04_Transactions' => $this->feuilleTransactions($rapport),
            '05_Commissions'  => $this->feuilleCommissions($rapport),
        ];
    }

    private function feuilleResume(array $rapport): array
    {
        $id = $rapport['identification'];
        $r  = $rapport['resume'];
        $c  = $r['commissions'];

        return [
            ['Section', 'Valeur'],
            ['Code partenaire',  $id['code']],
            ['Nom',              $id['nom']],
            ['Type',             $id['type']],
            ['Email',            $id['email']],
            ['Téléphone',        $id['telephone']],
            ['Contact',          $id['nom_contact'] ?? '—'],
            ['Statut',           $id['statut']],
            ['', ''],
            ['Nombre de campagnes', $r['nb_campagnes']],
            ['Nombre d\'opérations', $r['nb_operations']],
            ['CA total ($)',        $r['ca_total']],
            ['', ''],
            ['Commissions totales ($)', $c['total']],
            ['  Payées ($)',            $c['payees']],
            ['  En attente ($)',        $c['en_attente']],
            ['', ''],
            ['Période',          $rapport['meta']['periode']['debut'] . ' → ' . $rapport['meta']['periode']['fin']],
            ['Généré le',        $rapport['meta']['genere_le']],
        ];
    }

    private function feuilleProduits(array $rapport): array
    {
        $lignes = [['Produit', 'Code-barre', 'Quantité vendue', 'CA ($)']];

        foreach ($rapport['produits'] as $p) {
            $lignes[] = [
                $p['produit'] ?? '—',
                $p['code_barre'] ?? '—',
                $p['quantite_vendue'],
                $p['ca_total'],
            ];
        }

        if (count($lignes) === 1) {
            $lignes[] = ['Aucun produit vendu sur la période.'];
        }

        return $lignes;
    }

    private function feuilleAgents(array $rapport): array
    {
        $lignes = [['Agent', 'Téléphone', 'Nb opérations', 'CA ($)', 'Commissions ($)']];

        foreach ($rapport['agents'] as $a) {
            $lignes[] = [
                $a['agent'],
                $a['telephone'] ?? '—',
                $a['nb_operations'],
                $a['ca_genere'],
                $a['commissions'],
            ];
        }

        if (count($lignes) === 1) {
            $lignes[] = ['Aucun agent actif sur la période.'];
        }

        return $lignes;
    }

    private function feuilleTransactions(array $rapport): array
    {
        $lignes = [[
            'Date', 'Campagne', 'Type', 'Agent', 'Produit', 'Quantité', 'Montant ($)', 'Référence',
        ]];

        foreach ($rapport['transactions'] as $t) {
            $lignes[] = [
                $t['date'],
                $t['campagne'] ?? '—',
                $t['type'],
                $t['agent'] ?? '—',
                $t['produit'] ?? '—',
                $t['quantite'],
                $t['montant'],
                $t['reference'],
            ];
        }

        if (count($lignes) === 1) {
            $lignes[] = ['Aucune transaction sur la période.'];
        }

        return $lignes;
    }

    private function feuilleCommissions(array $rapport): array
    {
        $c = $rapport['commissions'];

        $lignes = [
            ['Synthèse', 'Montant ($)'],
            ['Total commissions',  $c['total']],
            ['  dont opérations',  $c['commissions_operations']],
            ['  dont bonus',       $c['bonus_total']],
            ['  Payées',           $c['par_statut']['PAYEE']],
            ['  Validées',         $c['par_statut']['VALIDEE']],
            ['  Calculées',        $c['par_statut']['CALCULEE']],
            ['  Annulées',         $c['par_statut']['ANNULEE']],
            ['', ''],
            ['Référence', 'Campagne', 'Agent', 'Indicateur', 'Montant ($)', 'Statut', 'Date'],
        ];

        foreach ($c['detail'] as $d) {
            $lignes[] = [
                $d['reference'],
                $d['campagne'] ?? '—',
                $d['agent'] ?? '—',
                $d['indicateur'] ?? '—',
                $d['montant'],
                $d['statut'],
                $d['date'],
            ];
        }

        return $lignes;
    }
}

/**
 * Classe interne pour l'export multi-feuilles Excel.
 * Elle implémente désormais "Export" et "WithMultipleSheets"
 */
class PartenaireRapportExcelExport implements WithMultipleSheets, Export
{
    public function __construct(private array $feuilles) {}

    public function sheets(): array
    {
        $sheets = [];
        foreach ($this->feuilles as $nom => $lignes) {
            $sheets[] = new PartenaireFeuilleInterne($nom, $lignes);
        }
        return $sheets;
    }
}

/**
 * Feuille individuelle.
 */
class PartenaireFeuilleInterne implements FromArray, WithTitle, ShouldAutoSize, WithEvents
{
    public function __construct(
        private string $nomFeuille,
        private array $lignes
    ) {}

    public function title(): string
    {
        return $this->nomFeuille;
    }

    public function array(): array
    {
        return array_slice($this->lignes, 1);
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();

                $entetes = $this->lignes[0] ?? [];
                $col = 'A';
                foreach ($entetes as $valeur) {
                    $sheet->setCellValue("{$col}1", $valeur);
                    $col++;
                }

                $derniereCol = chr(ord('A') + max(0, count($entetes) - 1));
                $sheet->getStyle("A1:{$derniereCol}1")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => [
                        'fillType'   => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => '1E3A5F'],
                    ],
                ]);
            },
        ];
    }
}