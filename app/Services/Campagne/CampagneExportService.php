<?php

namespace App\Services\Campagne;

use App\Models\Campagne\Campagne;
use App\Models\Campagne\CampagneOperation;
use App\Models\Campagne\CampagneRealisation;
use App\Models\Campagne\CampagneRegle;
use App\Models\Campagne\CommissionGeneree;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class CampagneExportService
{
    public function __construct(private CampagneService $campagneService) {}

    // ============================================================
    // 1. RAPPORT COMPLET (JSON)
    // ============================================================

    public function construireRapport(int $idCampagne): array
    {
        return [
            'identification' => $this->identification($idCampagne),
            'objectifs'      => $this->objectifs($idCampagne),
            'resultats'      => $this->resultats($idCampagne),
            'agents'         => $this->agents($idCampagne),
            'commissions'    => $this->commissions($idCampagne),
            'meta'           => [
                'genere_le' => now()->format('d/m/Y H:i:s'),
                'version'   => '1.0',
            ],
        ];
    }

    private function identification(int $idCampagne): array
    {
        $campagne = Campagne::with(['partenaire', 'createur'])->findOrFail($idCampagne);

        return [
            'code'        => $campagne->code,
            'nom'         => $campagne->nom,
            'statut'      => $campagne->statut,
            'partenaire'  => $campagne->partenaire?->nom ?? '—',
            'date_debut'  => $campagne->date_debut->format('d/m/Y'),
            'date_fin'    => $campagne->date_fin->format('d/m/Y'),
            'duree_jours' => $campagne->date_debut->diffInDays($campagne->date_fin),
            'createur'    => $campagne->createur?->nom_complet,
        ];
    }

    /**
     * ✅ CORRECTION MAJEURE ICI
     * On utilise la même source de données que la page "Analyse" 
     * en appelant statistiquesCampagne() du CampagneService.
     */
    private function objectifs(int $idCampagne): array
    {
        // On récupère les statistiques globales calculées par le service
        $stats = $this->campagneService->statistiquesCampagne($idCampagne);
        
        // On extrait les objectifs par type (qui contient les objectifs des produits/stocks)
        $objectifsParType = $stats['objectifs']['par_type'] ?? [];

        $lignes = [];
        foreach ($objectifsParType as $type => $data) {
            if (($data['objectif'] ?? 0) > 0) {
                $objectif = (float) $data['objectif'];
                $realise = (float) ($data['realise'] ?? 0);
                $taux = $objectif > 0 ? round(($realise / $objectif) * 100, 2) : 0;

                $lignes[] = [
                    'indicateur' => $type, // ex: "client", "visite", "quantite"
                    'objectif'   => $objectif,
                    'realise'    => $realise,
                    'ecart'      => $realise - $objectif,
                    'taux'       => $taux,
                    'atteint'    => $taux >= 100,
                ];
            }
        }

        return [
            'defini' => count($lignes) > 0,
            'lignes' => $lignes,
        ];
    }

    private function resultats(int $idCampagne): array
    {
        $rows = CampagneOperation::where('id_campagne', $idCampagne)
            ->where('compte_dans_objectif', true)
            ->selectRaw("type_operation, COUNT(*) as nb,
                         COALESCE(SUM(quantite_operation),0) as qte,
                         COALESCE(SUM(montant_operation),0) as montant")
            ->groupBy('type_operation')
            ->get();

        $parType = [];
        $totalCA = 0;
        foreach ($rows as $r) {
            $parType[$r->type_operation] = [
                'nb'       => (int) $r->nb,
                'quantite' => (int) $r->qte,
                'montant'  => round((float) $r->montant, 2),
            ];
            $totalCA += (float) $r->montant;
        }

        return ['par_type' => $parType, 'ca_total' => round($totalCA, 2)];
    }

    private function agents(int $idCampagne): array
    {
        return $this->campagneService
            ->comparaisonParAgent($idCampagne)
            ->map(function ($a) use ($idCampagne) {
                $a['revenu'] = $this->revenuAgent($idCampagne, $a['id_agent']);
                return $a;
            })
            ->values()
            ->toArray();
    }

    private function commissions(int $idCampagne): array
    {
        $commissions = CommissionGeneree::where('id_campagne', $idCampagne)->get();

        $bonus = $commissions->filter(fn($c) =>
            str_starts_with((string) $c->id_operation_source, 'BONUS-')
        )->sum('montant_calcule');

        $operations = $commissions->reject(fn($c) =>
            str_starts_with((string) $c->id_operation_source, 'BONUS-')
        )->sum('montant_calcule');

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
        ];
    }

    public function revenuAgent(int $idCampagne, int $idAgent): array
    {
        $commissions = CommissionGeneree::where('id_campagne', $idCampagne)
            ->where('id_agent', $idAgent)
            ->get();

        $bonus = $commissions->filter(fn($c) =>
            str_starts_with((string) $c->id_operation_source, 'BONUS-')
        )->sum('montant_calcule');

        $operations = $commissions->reject(fn($c) =>
            str_starts_with((string) $c->id_operation_source, 'BONUS-')
        )->sum('montant_calcule');

        $total = $commissions->where('statut', '!=', 'ANNULEE')->sum('montant_calcule');

        return [
            'revenu_total'           => round($total, 2),
            'commissions_operations' => round($operations, 2),
            'bonus_classement'       => round($bonus, 2),
        ];
    }

    // ============================================================
    // 2. EXPORT EXCEL — 8 feuilles
    // ============================================================

    public function exporterExcel(Campagne $campagne)
    {
        $feuilles = $this->preparerFeuilles($campagne->id);
        $nomFichier = 'Rapport_Campagne_' . $campagne->code . '_' . now()->format('Y-m-d') . '.xlsx';

        return Excel::download(new CampagneRapportExcelExport($feuilles), $nomFichier);
    }

    private function preparerFeuilles(int $idCampagne): array
    {
        return [
            '01_Resume'      => $this->feuilleResume($idCampagne),
            '02_Ventes'      => $this->feuilleVentes($idCampagne),
            '03_Operations'  => $this->feuilleOperations($idCampagne),
            '04_Agents'      => $this->feuilleAgents($idCampagne),
            '05_Produits'    => $this->feuilleProduits($idCampagne),
            '06_Zones'       => $this->feuilleZones($idCampagne),
            '07_Commissions' => $this->feuilleCommissions($idCampagne),
            '08_Objectifs'   => $this->feuilleObjectifs($idCampagne),
        ];
    }

    private function feuilleResume(int $idCampagne): array
    {
        $r = $this->construireRapport($idCampagne);
        $id = $r['identification'];
        $res = $r['resultats'];
        $c = $r['commissions'];

        return [
            ['Section', 'Valeur'],
            ['Code campagne', $id['code']],
            ['Nom', $id['nom']],
            ['Statut', $id['statut']],
            ['Partenaire', $id['partenaire']],
            ['Date début', $id['date_debut']],
            ['Date fin', $id['date_fin']],
            ['Durée (jours)', $id['duree_jours']],
            ['', ''],
            ['CA total ($)', $res['ca_total']],
            ['', ''],
            ['Commissions totales ($)', $c['total']],
            ['  dont opérations ($)', $c['commissions_operations']],
            ['  dont bonus ($)', $c['bonus_total']],
            ['  Payées ($)', $c['par_statut']['PAYEE']],
            ['  Validées ($)', $c['par_statut']['VALIDEE']],
            ['  Calculées ($)', $c['par_statut']['CALCULEE']],
            ['  Annulées ($)', $c['par_statut']['ANNULEE']],
            ['', ''],
            ['Généré le', $r['meta']['genere_le']],
        ];
    }

    private function feuilleVentes(int $idCampagne): array
    {
        $ops = CampagneOperation::where('id_campagne', $idCampagne)
            ->where('type_operation', 'VENTE')
            ->with(['agent.utilisateur', 'produit'])
            ->orderByDesc('date_operation')
            ->get();

        $lignes = [['Référence', 'Date', 'Agent', 'Produit', 'Quantité', 'Montant ($)']];

        foreach ($ops as $op) {
            $lignes[] = [
                $op->id_operation_source,
                $op->date_operation?->format('d/m/Y H:i'),
                $op->agent?->utilisateur?->nom_complet ?? '—',
                $op->produit?->nom ?? '—',
                $op->quantite_operation,
                round((float) $op->montant_operation, 2),
            ];
        }

        return $lignes;
    }

    private function feuilleOperations(int $idCampagne): array
    {
        $ops = CampagneOperation::where('id_campagne', $idCampagne)
            ->where('compte_dans_objectif', true)
            ->with(['agent.utilisateur', 'produit'])
            ->orderByDesc('date_operation')
            ->get();

        $lignes = [['Type', 'Référence', 'Date', 'Agent', 'Produit', 'Quantité', 'Montant ($)']];

        foreach ($ops as $op) {
            $lignes[] = [
                $op->type_operation,
                $op->id_operation_source,
                $op->date_operation?->format('d/m/Y H:i'),
                $op->agent?->utilisateur?->nom_complet ?? '—',
                $op->produit?->nom ?? '—',
                $op->quantite_operation,
                round((float) $op->montant_operation, 2),
            ];
        }

        return $lignes;
    }

    private function feuilleAgents(int $idCampagne): array
    {
        $agents = $this->campagneService->comparaisonParAgent($idCampagne);

        $lignes = [[
            'Agent', 'Zone', 'Statut', 'Objectif', 'Réalisation', 'Taux (%)',
            'Nb opérations', 'CA ($)', 'Commissions ($)', 'Bonus ($)', 'Revenu total ($)',
        ]];

        foreach ($agents as $a) {
            $revenu = $this->revenuAgent($idCampagne, $a['id_agent']);
            $lignes[] = [
                $a['agent'],
                $a['zone'] ?? '—',
                $a['statut'],
                $a['objectif'],
                $a['realisation'],
                $a['taux_atteinte'],
                $a['nb_operations'],
                $a['ca_genere'],
                $revenu['commissions_operations'],
                $revenu['bonus_classement'],
                $revenu['revenu_total'],
            ];
        }

        return $lignes;
    }

    private function feuilleProduits(int $idCampagne): array
    {
        $produits = $this->campagneService->comparaisonParProduit($idCampagne);

        $lignes = [['Produit', 'Objectif', 'Vendu', 'Reste', 'Taux (%)', 'CA ($)']];

        foreach ($produits as $p) {
            $lignes[] = [
                $p['produit'] ?? '—',
                $p['objectif'],
                $p['vendu'],
                $p['reste_a_vendre'],
                $p['taux_atteinte'],
                $p['ca_genere'],
            ];
        }

        return $lignes;
    }

    private function feuilleZones(int $idCampagne): array
    {
        $zones = $this->campagneService->comparaisonParZone($idCampagne);

        $lignes = [['Zone', 'Nb agents', 'Objectif', 'Réalisation', 'Taux (%)', 'CA ($)']];

        foreach ($zones as $z) {
            $lignes[] = [
                $z['nom'],
                $z['nb_agents'],
                $z['objectif'],
                $z['realisation'],
                $z['taux_atteinte'],
                $z['ca_genere'],
            ];
        }

        return $lignes;
    }

    private function feuilleCommissions(int $idCampagne): array
    {
        $commissions = CommissionGeneree::where('id_campagne', $idCampagne)
            ->with(['agent.utilisateur', 'regle'])
            ->orderByDesc('created_at')
            ->get();

        $lignes = [[
            'Référence', 'Date', 'Agent', 'Type', 'Indicateur', 'Montant ($)', 'Statut',
        ]];

        foreach ($commissions as $c) {
            $isBonus = str_starts_with((string) $c->id_operation_source, 'BONUS-');
            $lignes[] = [
                $c->id_operation_source,
                $c->created_at?->format('d/m/Y H:i'),
                $c->agent?->utilisateur?->nom_complet ?? '—',
                $isBonus ? 'BONUS' : 'OPÉRATION',
                $c->regle?->type_indicateur ?? '—',
                round((float) $c->montant_calcule, 2),
                $c->statut,
            ];
        }

        return $lignes;
    }

    private function feuilleObjectifs(int $idCampagne): array
    {
        $obj = $this->objectifs($idCampagne);

        if (!$obj['defini']) {
            return [
                ['Message'],
                ['Aucun objectif défini sur cette campagne.'],
            ];
        }

        $lignes = [['Indicateur', 'Objectif', 'Réalisé', 'Écart', 'Taux (%)']];

        foreach ($obj['lignes'] as $l) {
            $lignes[] = [
                $l['indicateur'],
                $l['objectif'],
                $l['realise'],
                $l['ecart'],
                $l['taux'],
            ];
        }

        return $lignes;
    }
}

/**
 * Classe interne pour l'export multi-feuilles Excel.
 */
class CampagneRapportExcelExport implements WithMultipleSheets
{
    public function __construct(private array $feuilles) {}

    public function sheets(): array
    {
        $sheets = [];
        foreach ($this->feuilles as $nom => $lignes) {
            $sheets[] = new CampagneFeuilleInterne($nom, $lignes);
        }
        return $sheets;
    }
}

/**
 * Feuille individuelle.
 */
class CampagneFeuilleInterne implements FromArray, WithTitle, ShouldAutoSize, WithEvents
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