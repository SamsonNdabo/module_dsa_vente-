<?php
// app/Http/Controllers/Dsa/ImportClientDsaController.php

namespace App\Http\Controllers\Dsa;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Dsa\Concerns\ExigePermission;
use App\Services\Client_Kyc\ImportClientDsaService;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportClientDsaController extends Controller
{
    use ExigePermission;

    public function __construct(private ImportClientDsaService $service) {}

    /**
     * POST /api/dsa/clients/import
     */
    public function importer(Request $request)
    {
        $this->exiger($request, 'dsa.clients.importer');

        $request->validate([
            'fichier' => 'required|file|mimes:xlsx,xls,csv|max:10240',
        ], [
            'fichier.required' => 'Le fichier est obligatoire.',
            'fichier.mimes'    => 'Formats acceptés : xlsx, xls, csv.',
            'fichier.max'      => 'Taille maximale : 10 Mo.',
        ]);

        $resultat = $this->service->importer(
            $request->file('fichier')->getPathname(),
            $request->user()
        );

        return response()->json($resultat, $resultat['success'] ? 200 : 422);
    }

    /**
     * GET /api/dsa/clients/import/modele
     * Génère dynamiquement le fichier Excel modèle.
     */
    public function downloadModele(Request $request): StreamedResponse
    {
        $this->exiger($request, 'dsa.clients.importer');

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Clients DSA');

        // ─── En-têtes
        $colonnes = [
            'nom_complet',
            'telephone',
            'type_client',
            'adresse',
            'est_pret',
            'agent_dsa_code',
            'email',
            'sexe',
        ];

        foreach ($colonnes as $i => $col) {
            $colLetter = Coordinate::stringFromColumnIndex($i + 1); // A, B, C...
            $sheet->setCellValue($colLetter . '1', $col);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }

        // ─── Ligne d'exemple : est_pret = 1 → client AVEC prêt bancaire
        $exemple = [
            'Kabila Mwamba',
            '+243810000000',
            'PERSONNE_PHYSIQUE',
            'Avenue du Commerce n°12, Kinshasa',
            1,                 // ← client qui contracte un prêt bancaire
            '',                // agent_dsa_code (optionnel)
            'client@example.com',
            'M',
        ];

        foreach ($exemple as $i => $val) {
            $colLetter = Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValue($colLetter . '2', $val);
        }

        // ─── Légende
        $sheet->setCellValue('A4', 'Légende :');
        $sheet->setCellValue('A5', '• est_pret : 1 = client qui contracte un prêt bancaire ; 0 = client sans prêt');
        $sheet->setCellValue('A6', '• type_client : PERSONNE_PHYSIQUE | ENTREPRISE | AUTRE');
        $sheet->setCellValue('A7', '• telephone : format international recommandé (+243...)');
        $sheet->setCellValue('A8', '• agent_dsa_code : optionnel, sinon le client n\'est rattaché à aucun agent');

        $writer = new Xlsx($spreadsheet);

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, 'modele_import_clients_dsa.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}