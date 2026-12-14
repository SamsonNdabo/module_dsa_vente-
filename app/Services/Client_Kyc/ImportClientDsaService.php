<?php
// app/Services/Client_Kyc/ImportClientDsaService.php

namespace App\Services\Client_Kyc;

use App\Models\AgentDsa;
use App\Models\Client;
use App\Models\Utilisateur;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ImportClientDsaService
{
    /** Colonnes obligatoires du fichier Excel. */
    public const COLONNES_OBLIGATOIRES = [
        'nom_complet',
        'telephone',
        'type_client',
        'adresse',
        'est_pret',
    ];

    /** Colonnes optionnelles. */
    public const COLONNES_OPTIONNELLES = [
        'agent_dsa_code',
        'email',
        'sexe',
    ];

    public function __construct(private ClientDsaService $clientService) {}

    /**
     * Importe un fichier Excel de clients DSA.
     *
     * @return array{success: bool, message: string, resume: array, lignes: array}
     */
    public function importer(string $cheminFichier, Utilisateur $auteur): array
    {
        try {
            $spreadsheet = IOFactory::load($cheminFichier);
            $worksheet = $spreadsheet->getActiveSheet();
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Fichier illisible : ' . $e->getMessage(),
                'resume'  => ['total' => 0, 'crees' => 0, 'ignores' => 0, 'erreurs' => 0],
                'lignes'  => [],
            ];
        }

        $headers = [];
        $lignesResultat = [];
        $firstRow = true;
        $numeroLigne = 1;

        $crees = $erreurs = $ignores = 0;

        DB::beginTransaction();

        try {
            foreach ($worksheet->getRowIterator() as $row) {
                $numeroLigne++;
                $cellIterator = $row->getCellIterator();
                $cellIterator->setIterateOnlyExistingCells(false);

                $rowData = [];
                foreach ($cellIterator as $cell) {
                    $rowData[] = $cell->getValue();
                }

                // ─── En-tête
                if ($firstRow) {
                    $headers = array_map(fn ($v) => trim((string) $v), $rowData);
                    $manquantes = array_diff(self::COLONNES_OBLIGATOIRES, $headers);

                    if (! empty($manquantes)) {
                        DB::rollBack();

                        return [
                            'success' => false,
                            'message' => 'Colonnes obligatoires manquantes : ' . implode(', ', $manquantes),
                            'resume'  => ['total' => 0, 'crees' => 0, 'ignores' => 0, 'erreurs' => 1],
                            'lignes'  => [],
                        ];
                    }

                    $firstRow = false;
                    continue;
                }

                // ─── Ligne vide
                $nonEmpty = array_filter($rowData, fn ($v) => trim((string) $v) !== '');
                if (empty($nonEmpty)) {
                    continue;
                }

                $data = array_combine($headers, $rowData);

                if ($data === false) {
                    $lignesResultat[] = $this->ligneErreur($numeroLigne, 'Ligne mal formatée.');
                    $erreurs++;
                    continue;
                }

                $resultat = $this->traiterLigne($data, $numeroLigne, $auteur);

                match ($resultat['status']) {
                    'success' => $crees++,
                    'ignore'  => $ignores++,
                    default   => $erreurs++,
                };

                $lignesResultat[] = $resultat;
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[IMPORT_CLIENT_DSA] Échec global', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return [
                'success' => false,
                'message' => 'Échec de l\'import : ' . $e->getMessage(),
                'resume'  => ['total' => $crees + $erreurs + $ignores, 'crees' => 0, 'ignores' => 0, 'erreurs' => 1],
                'lignes'  => $lignesResultat,
            ];
        }

        return [
            'success' => true,
            'message' => sprintf(
                'Import terminé : %d créé(s), %d ignoré(s), %d erreur(s).',
                $crees,
                $ignores,
                $erreurs
            ),
            'resume' => [
                'total'   => $crees + $ignores + $erreurs,
                'crees'   => $crees,
                'ignores' => $ignores,
                'erreurs' => $erreurs,
            ],
            'lignes' => $lignesResultat,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Traitement d'une ligne                                             */
    /* ------------------------------------------------------------------ */

    private function traiterLigne(array $data, int $numeroLigne, Utilisateur $auteur): array
    {
        try {
            // ─── 1. Champs obligatoires
            foreach (self::COLONNES_OBLIGATOIRES as $col) {
                if (! isset($data[$col]) || trim((string) $data[$col]) === '') {
                    return $this->ligneErreur($numeroLigne, "Champ '$col' manquant ou vide.");
                }
            }

            $nomComplet = trim((string) $data['nom_complet']);
            $telephone  = trim((string) $data['telephone']);
            $typeClient = strtoupper(trim((string) $data['type_client']));
            $adresse    = trim((string) $data['adresse']);
            $estPret    = $this->parseBool($data['est_pret']);

            // ─── 2. Validations métier
            if (! in_array($typeClient, array_keys(Client::TYPES_CLIENT), true)) {
                return $this->ligneErreur(
                    $numeroLigne,
                    "type_client invalide '$typeClient' (attendu : " . implode(', ', array_keys(Client::TYPES_CLIENT)) . ').'
                );
            }

            if (strlen($telephone) < 8) {
                return $this->ligneErreur($numeroLigne, 'Téléphone trop court.');
            }

            // ─── 3. Résolution agent optionnel
            $agentId = null;
            if (! empty($data['agent_dsa_code'])) {
                $agent = AgentDsa::where('code_agent', trim((string) $data['agent_dsa_code']))->first();
                if (! $agent) {
                    return $this->ligneErreur(
                        $numeroLigne,
                        "agent_dsa_code '{$data['agent_dsa_code']}' introuvable."
                    );
                }
                $agentId = $agent->id;
            }

            // ─── 4. Anti-doublon (téléphone normalisé + nom)
            $telephoneNormalise = $this->normaliserTelephone($telephone);

            $existant = Client::where('telephone_normalise', $telephoneNormalise)
                ->where('nom_complet', $nomComplet)
                ->first();

            if ($existant) {
                // Idempotence : on met à jour uniquement est_pret
                $existant->est_pret = $estPret;
                $existant->save();

                return [
                    'status'    => 'ignore',
                    'row'       => $numeroLigne,
                    'message'   => "Client déjà existant (code {$existant->code_client}) — est_pret mis à jour à "
                                    . ($estPret ? '1 (avec prêt bancaire)' : '0 (sans prêt)') . '.',
                    'client_id' => $existant->id,
                ];
            }

            // ─── 5. Création via ClientDsaService (audit + campagne)
            $payload = [
                'nom_complet'  => $nomComplet,
                'telephone'    => $telephone,
                'type_client'  => $typeClient,
                'adresse'      => $adresse,
                'email'        => $data['email'] ?? null,
                'sexe'         => isset($data['sexe']) && $data['sexe'] !== ''
                                    ? strtoupper(trim((string) $data['sexe']))
                                    : null,
                'agent_dsa_id' => $agentId,
                'local_uuid'   => null,
            ];

            $client = $this->clientService->creer($payload, $auteur);

            // ─── 6. Marquage est_pret (segment prêt bancaire)
            $client->est_pret = $estPret;
            $client->save();

            return [
                'status'    => 'success',
                'row'       => $numeroLigne,
                'message'   => "Client créé (code {$client->code_client}) — "
                                . ($estPret ? 'avec prêt bancaire' : 'sans prêt') . '.',
                'client_id' => $client->id,
            ];
        } catch (ValidationException $e) {
            $messages = collect($e->errors())->flatten()->implode(' | ');
            return $this->ligneErreur($numeroLigne, $messages);
        } catch (\Throwable $e) {
            Log::error('[IMPORT_CLIENT_DSA] Ligne en échec', [
                'row'   => $numeroLigne,
                'error' => $e->getMessage(),
            ]);
            return $this->ligneErreur($numeroLigne, $e->getMessage());
        }
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                            */
    /* ------------------------------------------------------------------ */

    private function ligneErreur(int $row, string $message): array
    {
        return ['status' => 'error', 'row' => $row, 'message' => $message];
    }

    private function parseBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $v = strtolower(trim((string) $value));

        return in_array($v, ['1', 'true', 'oui', 'yes', 'vrai', 'x'], true);
    }

    private function normaliserTelephone(string $tel): string
    {
        $digits = preg_replace('/\D/', '', $tel);
        $digits = ltrim($digits, '0');

        if (str_starts_with($digits, '243')) {
            return '+' . $digits;
        }

        return '+243' . $digits;
    }
}