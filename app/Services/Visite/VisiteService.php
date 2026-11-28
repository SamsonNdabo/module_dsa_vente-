<?php

namespace App\Services\Visite;

use App\Models\{
    Visite, 
    VisiteAction, 
    Tournee, 
    AgentDsa, 
    Client,
    Entreprise
};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VisiteService
{
    public function __construct(protected NumeroService $numeroService) {}


    /**
     * Enregistre une visite terrain.
     */
    public function enregistrer(array $data, int $userId): Visite
    {
        return DB::transaction(function () use ($data, $userId) {
            $agent = AgentDsa::findOrFail($data['agent_dsa_id']);

            // ----- 1. Tournée obligatoire ? -----
            $tournee = null;
            if (!empty($data['tournee_id'])) {
                $tournee = Tournee::findOrFail($data['tournee_id']);
                if ($tournee->statut !== 'EN_COURS') {
                    throw ValidationException::withMessages([
                        'tournee_id' => 'La tournée doit être EN_COURS.',
                    ]);
                }
                if ($tournee->agent_dsa_id !== $agent->id) {
                    throw ValidationException::withMessages([
                        'tournee_id' => 'Cette tournée n\'appartient pas à cet agent.',
                    ]);
                }
            }

            // ----- 2. Anti-doublon sync mobile -----
            if (!empty($data['id_local_mobile'])) {
                $existante = Visite::where('id_local_mobile', $data['id_local_mobile'])->first();
                if ($existante) return $existante; // idempotence
            }

            // ----- 3. Entreprise (prospect B2B) -----
            $entrepriseId = null;
            if (!empty($data['entreprise_nom_legal'])) {
                $entreprise = Entreprise::firstOrCreate(
                    [
                        'nom_legal' => $data['entreprise_nom_legal'],
                        'ville'     => $data['ville'] ?? null,
                    ],
                    [
                        'nom_commercial'  => $data['entreprise_nom_commercial'] ?? null,
                        'secteur'         => $data['entreprise_secteur'] ?? null,
                        'telephone'       => $data['contact_telephone'] ?? null,
                        'zone_id'         => $data['zone_id'] ?? null,
                        'cree_par_dsa_id' => $agent->id,
                    ]
                );
                $entrepriseId = $entreprise->id;
            }

            // ----- 4. Création visite (champs EXPLICITES) -----
            $visite = Visite::create([
                'reference'                  => $this->numeroService->generer('VISITE', 'Ymd'),
                'tournee_id'                 => $tournee?->id,
                'agent_dsa_id'               => $agent->id,
                'client_id'                  => $data['client_id'] ?? null,
                'entreprise_id'              => $entrepriseId,
                'entreprise_nom_legal'       => $data['entreprise_nom_legal'] ?? null,
                'entreprise_nom_commercial'  => $data['entreprise_nom_commercial'] ?? null,
                'entreprise_secteur'         => $data['entreprise_secteur'] ?? null,
                'contact_nom'                => $data['contact_nom'] ?? null,
                'contact_telephone'          => $data['contact_telephone'] ?? null,
                'date_visite'                => now()->toDateString(),
                'heure_debut'                => $data['heure_debut'] ?? now(),
                'latitude'                   => $data['latitude'],
                'longitude'                  => $data['longitude'],
                'adresse'                    => $data['adresse'] ?? null,
                'objet'                      => $data['objet'],
                'resultat'                   => $data['resultat'],
                'commentaire'                => $data['commentaire'] ?? null,
                'prochaine_action'           => $data['prochaine_action'] ?? null,
                'date_prochaine_action'      => $data['date_prochaine_action'] ?? null,
                'photo_visite'               => $data['photo_visite'] ?? null,
                'signature_client'           => $data['signature_client'] ?? null,
                'statut_sync'                => 'SYNCHRONISE',
                'id_local_mobile'            => $data['id_local_mobile'] ?? null,
            ]);

            // ----- 5. Historique -----
            VisiteAction::create([
                'visite_id'      => $visite->id,
                'utilisateur_id' => $userId,
                'action'         => 'CREATION',
                'details'        => "Visite {$visite->reference} créée",
            ]);

            // ----- 6. Compteur tournée -----
            if ($tournee) {
                $tournee->increment('nb_visites_realisees');
            }

            $visite->logAudit('CREATE', null, $visite->toArray(), 'Enregistrement visite');

            return $visite->load(['client','entreprise','agent.utilisateur']);
        });
    }

    protected function creerClientProspect(array $data, int $userId): Client
    {
        // Génération code client : CLI-{YYYYMMDD}-{NNNN}
        $codeClient = $this->numeroService->generer('CLIENT', 'Ymd');

        // Email de secours si absent (obligatoire / unique)
        $email = $data['contact_email']
            ?? 'prospect+' . strtolower(\Str::random(8)) . '@dsa.local';

        return Client::create([
            'code_client'       => $codeClient,
            'nom_complet'       => $data['entreprise_nom_legal']
                                    ?? $data['contact_nom']
                                    ?? 'Prospect sans nom',
            'email'             => $email,
            'telephone'         => $data['contact_telephone'] ?? null,
            'adresse'           => $data['adresse'] ?? null,
            'categorie_client'  => 'PROSPECT',
            'statut'            => 'EN_ATTENTE',
        ]);
    }
}