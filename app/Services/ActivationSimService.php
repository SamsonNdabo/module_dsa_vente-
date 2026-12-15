<?php

namespace App\Services;

use App\Models\ActivationSim;
use App\Models\Client;
use App\Models\CommandeClient;
use App\Models\Facture;
use App\Models\Produit;
use App\Models\Utilisateur;
use App\Services\Sequence\SequenceService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ActivationSimService
{
    public function __construct(private SequenceService $sequences) {}

    /* ═══════════════════════════════════════════════════════════
       VALIDATION (sans accès base)
       ═══════════════════════════════════════════════════════════ */

    public static function normaliserNumero(?string $numero, string $indicatif = '+243'): ?string
    {
        if ($numero === null || trim($numero) === '') {
            return null;
        }

        $n = preg_replace('/[^\d+]/', '', $numero);

        if (str_starts_with($n, '00')) {
            return '+'.substr($n, 2);
        }
        if (str_starts_with($n, '0')) {
            return $indicatif.substr($n, 1);
        }
        if (! str_starts_with($n, '+')) {
            return '+'.$n;
        }

        return $n;
    }

    public static function normaliserCarte(array $carte): array
    {
        $numero = self::normaliserNumero($carte['numero_telephone'] ?? null);

        if (! $numero || ! preg_match('/^\+\d{8,15}$/', $numero)) {
            throw ValidationException::withMessages([
                'numero_telephone' => 'Numéro de téléphone de la carte SIM invalide.',
            ]);
        }

        $statut = strtoupper(trim((string) ($carte['statut'] ?? '')));

        if (! in_array($statut, ActivationSim::STATUTS, true)) {
            throw ValidationException::withMessages([
                'statut' => 'Statut de la carte SIM invalide (ACTIVE ou DESACTIVE).',
            ]);
        }

        if (blank($carte['date'] ?? null)) {
            throw ValidationException::withMessages(['date' => 'La date est obligatoire.']);
        }

        try {
            $date = Carbon::parse($carte['date'])->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['date' => 'Date invalide.']);
        }

        if ($date->isFuture()) {
            throw ValidationException::withMessages(['date' => 'La date ne peut pas être dans le futur.']);
        }

        return [
            'numero_telephone' => $numero,
            'date'             => $date->toDateString(),
            'statut'           => $statut,
        ];
    }

    /* ═══════════════════════════════════════════════════════════
       ACTIVATION AVEC PREUVE
       ═══════════════════════════════════════════════════════════ */

    public function activer(array $data, UploadedFile $preuve, Utilisateur $auteur): ActivationSim
    {
        return DB::transaction(function () use ($data, $preuve, $auteur) {
            $clientId   = $data['client_id'] ?? null;
            $factureId  = $data['facture_id'] ?? null;
            $commandeId = $data['commande_id'] ?? null;
            $ligneCommandeId = $data['ligne_commande_id'] ?? null;

            if (! $clientId && $factureId) {
                $clientId = Facture::find($factureId)?->client_id;
            }
            if (! $clientId && $commandeId) {
                $clientId = CommandeClient::find($commandeId)?->client_id;
            }

            if (! $clientId) {
                throw ValidationException::withMessages([
                    'client_id' => 'Client obligatoire (ou facture/commande liée).',
                ]);
            }

            $client = Client::findOrFail($clientId);

            $carte = self::normaliserCarte([
                'numero_telephone' => $data['numero_telephone'] ?? null,
                'date'             => $data['date'] ?? now()->toDateString(),
                'statut'           => ActivationSim::STATUT_ACTIVE,
            ]);

            $existante = ActivationSim::where('numero_telephone', $carte['numero_telephone'])
                ->lockForUpdate()
                ->first();
            $etaitActive = false;

            if ($existante) {
                if ((int) $existante->client_id !== (int) $client->id) {
                    throw ValidationException::withMessages([
                        'numero_telephone' => 'Ce numéro est déjà enregistré pour un autre client.',
                    ]);
                }

                $etaitActive = $existante->estActive();

                if ($etaitActive && $existante->aPreuve()) {
                    throw ValidationException::withMessages([
                        'numero_telephone' => 'Cette carte est déjà active et possède une preuve (utiliser « joindre la preuve » pour la remplacer).',
                    ]);
                }

                $existante->update([
                    'statut'            => ActivationSim::STATUT_ACTIVE,
                    'date_statut'       => $carte['date'],
                    'facture_id'        => $existante->facture_id ?? $factureId,
                    'commande_id'       => $existante->commande_id ?? $commandeId,
                    'ligne_commande_id' => $existante->ligne_commande_id ?? $ligneCommandeId,
                    'notes'             => $data['notes'] ?? $existante->notes,
                ]);

                $activation = $existante;
            } else {
                $produit = $this->produitCarteSim($data['produit_id'] ?? null);

                $activation = ActivationSim::create([
                    'reference'         => $this->sequences->suivant('ACTIVATION_SIM', 'SIM'),
                    'client_id'         => $client->id,
                    'agent_dsa_id'      => $auteur->agentDsa?->id ?? $client->agent_dsa_id,
                    'produit_id'        => $produit->id,
                    'facture_id'        => $factureId,
                    'commande_id'       => $commandeId,
                    'ligne_commande_id' => $ligneCommandeId,
                    'numero_telephone'  => $carte['numero_telephone'],
                    'statut'            => ActivationSim::STATUT_ACTIVE,
                    'date_statut'       => $carte['date'],
                    'notes'             => $data['notes'] ?? null,
                ]);
            }

            $this->stockerPreuve($activation, $preuve, $auteur);

            $auteur->logAudit('SIM_ACTIVEE', null, [
                'activation_id'    => $activation->id,
                'reference'        => $activation->reference,
                'numero_telephone' => $activation->numero_telephone,
            ]);

            return $activation->fresh();
        });
    }

    /* ═══════════════════════════════════════════════════════════
       PREUVE
       ═══════════════════════════════════════════════════════════ */

    public function joindrePreuve(ActivationSim $activation, UploadedFile $preuve, Utilisateur $auteur): ActivationSim
    {
        return DB::transaction(function () use ($activation, $preuve, $auteur) {
            $activation = ActivationSim::lockForUpdate()->findOrFail($activation->id);

            $this->stockerPreuve($activation, $preuve, $auteur);

            $auteur->logAudit('SIM_PREUVE_AJOUTEE', null, [
                'activation_id' => $activation->id,
                'reference'     => $activation->reference,
            ]);

            return $activation->fresh();
        });
    }

    public function telechargerPreuve(ActivationSim $activation): array
    {
        if (! $activation->preuve_fichier_ref) {
            throw ValidationException::withMessages([
                'preuve' => 'Aucune preuve uploadée pour cette activation.',
            ]);
        }

        $path = Storage::disk('local')->path($activation->preuve_fichier_ref);

        if (! file_exists($path)) {
            throw ValidationException::withMessages([
                'preuve' => 'Fichier de preuve introuvable sur le disque.',
            ]);
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);

        return [
            'path'         => $path,
            'mime_type'    => $activation->preuve_mime_type ?? 'application/octet-stream',
            'nom_original' => 'preuve_sim_'.$activation->reference.'.'.$extension,
        ];
    }

    private function stockerPreuve(ActivationSim $activation, UploadedFile $preuve, Utilisateur $auteur): void
    {
        $ancien = $activation->preuve_fichier_ref;

        $chemin = $preuve->store("dsa/activations_sim/{$activation->id}", 'local');

        $activation->update([
            'preuve_fichier_ref'   => $chemin,
            'preuve_mime_type'     => $preuve->getMimeType(),
            'preuve_taille_octets' => $preuve->getSize(),
            'preuve_uploaded_by'   => $auteur->id,
        ]);

        if ($ancien && $ancien !== $chemin) {
            Storage::disk('local')->delete($ancien);
        }
    }

    /* ═══════════════════════════════════════════════════════════
       ENREGISTREMENT (sans preuve)
       ═══════════════════════════════════════════════════════════ */

    public function enregistrer(Client $client, array $carte, Utilisateur $auteur, array $liens = []): ActivationSim
    {
        $carte = self::normaliserCarte($carte);

        return DB::transaction(function () use ($client, $carte, $auteur, $liens) {
            $this->exigerNumerosLibres([$carte['numero_telephone']]);

            $agentId = $liens['agent_dsa_id'] ?? $auteur->agentDsa?->id ?? $client->agent_dsa_id;

            $activation = ActivationSim::create([
                'reference'          => $this->sequences->suivant('ACTIVATION_SIM', 'SIM'),
                'client_id'          => $client->id,
                'agent_dsa_id'       => $agentId,
                'produit_id'         => $liens['produit_id'] ?? null,
                'facture_id'         => $liens['facture_id'] ?? null,
                'ligne_facture_id'   => $liens['ligne_facture_id'] ?? null,
                'commande_id'        => $liens['commande_id'] ?? null,
                'ligne_commande_id'  => $liens['ligne_commande_id'] ?? null,
                'numero_telephone'   => $carte['numero_telephone'],
                'statut'             => $carte['statut'],
                'date_statut'        => $carte['date'],
            ]);

            $auteur->logAudit('SIM_ENREGISTREE', null, [
                'activation_id'    => $activation->id,
                'reference'        => $activation->reference,
                'numero_telephone' => $activation->numero_telephone,
                'statut'           => $activation->statut,
            ]);

            return $activation;
        });
    }

    /* ═══════════════════════════════════════════════════════════
       STATUT / SUPPRESSION
       ═══════════════════════════════════════════════════════════ */

    public function changerStatut(ActivationSim $activation, string $statut, ?string $date, Utilisateur $auteur): ActivationSim
    {
        $statut = strtoupper(trim($statut));

        if (! in_array($statut, ActivationSim::STATUTS, true)) {
            throw ValidationException::withMessages(['statut' => 'Statut invalide (ACTIVE ou DESACTIVE).']);
        }

        return DB::transaction(function () use ($activation, $statut, $date, $auteur) {
            $activation = ActivationSim::lockForUpdate()->findOrFail($activation->id);

            if ($activation->statut === $statut) {
                throw ValidationException::withMessages(['statut' => "La carte est déjà {$statut}."]);
            }

            if ($statut === ActivationSim::STATUT_ACTIVE && ! $activation->aPreuve()) {
                throw ValidationException::withMessages([
                    'preuve' => "Une preuve est obligatoire pour activer une carte : utiliser l'activation avec preuve.",
                ]);
            }

            $carte = self::normaliserCarte([
                'numero_telephone' => $activation->numero_telephone,
                'statut'           => $statut,
                'date'             => $date ?: now()->toDateString(),
            ]);

            $avant = [
                'statut'      => $activation->statut,
                'date_statut' => $activation->date_statut?->toDateString(),
            ];

            $activation->update(['statut' => $statut, 'date_statut' => $carte['date']]);

            $auteur->logAudit('SIM_STATUT_MODIFIE', $avant, [
                'activation_id' => $activation->id,
                'statut'        => $statut,
                'date_statut'   => $carte['date'],
            ]);

            return $activation;
        });
    }

    public function desactiverPourFacture(int $factureId, string $motif, Utilisateur $auteur): int
    {
        $cartes = ActivationSim::where('facture_id', $factureId)
            ->where('statut', ActivationSim::STATUT_ACTIVE)
            ->lockForUpdate()
            ->get();

        foreach ($cartes as $carte) {
            $carte->update([
                'statut'      => ActivationSim::STATUT_DESACTIVE,
                'date_statut' => now()->toDateString(),
            ]);
        }

        if ($cartes->isNotEmpty()) {
            $auteur->logAudit('SIM_DESACTIVEE_ANNULATION_VENTE', null, [
                'facture_id' => $factureId,
                'motif'      => $motif,
                'cartes'     => $cartes->pluck('numero_telephone')->all(),
            ]);
        }

        return $cartes->count();
    }

    public function supprimer(ActivationSim $activation, Utilisateur $auteur): void
    {
        DB::transaction(function () use ($activation, $auteur) {
            if ($activation->preuve_fichier_ref) {
                Storage::disk('local')->delete($activation->preuve_fichier_ref);
            }

            $auteur->logAudit('SIM_ACTIVATION_SUPPRIMEE', null, [
                'activation_id'    => $activation->id,
                'reference'        => $activation->reference,
                'numero_telephone' => $activation->numero_telephone,
            ]);

            $activation->delete();
        });
    }

    public function exigerNumerosLibres(array $numeros): void
    {
        $existants = ActivationSim::whereIn('numero_telephone', $numeros)->pluck('numero_telephone')->all();

        if ($existants) {
            throw ValidationException::withMessages([
                'numero_telephone' => 'Numéro(s) de carte SIM déjà enregistré(s) : '.implode(', ', $existants),
            ]);
        }
    }

    /* ═══════════════════════════════════════════════════════════
       FACTURE (existant)
       ═══════════════════════════════════════════════════════════ */

    public function cartesAttenduesPourFacture(Facture $facture): array
    {
        $facture->load(['client', 'lignes.produit', 'utilisateur.agentDsa']);

        $lignes = [];

        foreach ($facture->lignes as $ligne) {
            $produit = $ligne->produit;
            if (! $produit) continue;

            $type = is_array($produit->type) ? ($produit->type[0] ?? null) : $produit->type;
            if ($type !== 'CARTE_SIM') continue;

            $existantes = ActivationSim::where('facture_id', $facture->id)
                ->where('ligne_facture_id', $ligne->id)
                ->orderBy('id')
                ->get();

            $cartes = [];
            for ($i = 0; $i < (int) $ligne->quantite; $i++) {
                $existante = $existantes->get($i);
                $cartes[] = [
                    'id'                 => $existante?->id,
                    'numero_telephone'   => $existante?->numero_telephone,
                    'date'               => $existante?->date_statut?->toDateString(),
                    'statut'             => $existante?->statut,
                    'preuve_fichier_ref' => $existante?->preuve_fichier_ref,
                ];
            }

            $lignes[] = [
                'ligne_facture_id' => $ligne->id,
                'produit' => [
                    'id'   => $produit->id,
                    'nom'  => $produit->nom,
                    'code' => $produit->code_barre,
                ],
                'quantite' => (int) $ligne->quantite,
                'cartes'   => $cartes,
            ];
        }

        return [
            'facture' => [
                'id'           => $facture->id,
                'reference'    => $facture->reference,
                'statut'       => $facture->statut,
                'total_ttc'    => $facture->total_ttc,
                'date_facture' => $facture->date_facture?->toDateString(),
            ],
            'client' => [
                'id'          => $facture->client?->id,
                'nom_complet' => $facture->client?->nom_complet,
                'code_client' => $facture->client?->code_client,
                'telephone'   => $facture->client?->telephone,
            ],
            'agent' => [
                'id'          => $facture->utilisateur?->id,
                'nom_complet' => $facture->utilisateur?->nom_complet,
                'agent_dsa_id'=> $facture->utilisateur?->agentDsa?->id,
            ],
            'lignes' => $lignes,
        ];
    }

    public function renseignerCartesPourFacture(Facture $facture, array $data, Utilisateur $auteur): array
    {
        return DB::transaction(function () use ($facture, $data, $auteur) {
            $facture->load(['client', 'lignes.produit']);

            $resultats = [];

            foreach ($data['lignes'] as $ligneData) {
                $ligne = $facture->lignes->firstWhere('id', (int) $ligneData['ligne_facture_id']);
                if (! $ligne) {
                    throw ValidationException::withMessages([
                        'lignes' => "Ligne de facture introuvable : {$ligneData['ligne_facture_id']}.",
                    ]);
                }

                $produit = $ligne->produit;
                $type = is_array($produit->type) ? ($produit->type[0] ?? null) : $produit->type;
                if ($type !== 'CARTE_SIM') {
                    throw ValidationException::withMessages([
                        'lignes' => "Le produit '{$produit->nom}' n'est pas une carte SIM.",
                    ]);
                }

                $cartes = $ligneData['cartes'] ?? [];
                if (count($cartes) !== (int) $ligne->quantite) {
                    throw ValidationException::withMessages([
                        'lignes' => "« {$produit->nom} » : {$ligne->quantite} carte(s) attendue(s), " . count($cartes) . ' fournie(s).',
                    ]);
                }

                $normalisees = array_map(fn ($c) => self::normaliserCarte((array) $c), $cartes);

                $numeros = array_column($normalisees, 'numero_telephone');
                if (count($numeros) !== count(array_unique($numeros))) {
                    throw ValidationException::withMessages([
                        'lignes' => "« {$produit->nom} » : un même numéro est renseigné plusieurs fois.",
                    ]);
                }

                $idsExistants = ActivationSim::where('facture_id', $facture->id)
                    ->where('ligne_facture_id', $ligne->id)
                    ->pluck('id')
                    ->all();

                $conflits = ActivationSim::whereIn('numero_telephone', $numeros)
                    ->when($idsExistants, fn ($q) => $q->whereNotIn('id', $idsExistants))
                    ->pluck('numero_telephone')
                    ->all();

                if ($conflits) {
                    throw ValidationException::withMessages([
                        'lignes' => "Numéro(s) déjà enregistré(s) ailleurs : " . implode(', ', $conflits),
                    ]);
                }

                ActivationSim::where('facture_id', $facture->id)
                    ->where('ligne_facture_id', $ligne->id)
                    ->delete();

                $creees = [];
                foreach ($normalisees as $carte) {
                    $activation = $this->enregistrer(
                        $facture->client,
                        $carte,
                        $auteur,
                        [
                            'produit_id'        => $produit->id,
                            'facture_id'        => $facture->id,
                            'ligne_facture_id'  => $ligne->id,
                            'agent_dsa_id'      => $facture->utilisateur?->agentDsa?->id,
                        ]
                    );

                    $creees[] = [
                        'id'               => $activation->id,
                        'reference'        => $activation->reference,
                        'numero_telephone' => $activation->numero_telephone,
                        'statut'           => $activation->statut,
                        'date'             => $activation->date_statut?->toDateString(),
                    ];
                }

                $resultats[] = [
                    'ligne_facture_id' => $ligne->id,
                    'produit_nom'      => $produit->nom,
                    'cartes'           => $creees,
                ];
            }

            $auteur->logAudit('SIM_RENSEIGNEES_FACTURE', null, [
                'facture_id' => $facture->id,
                'reference'  => $facture->reference,
                'lignes'     => count($resultats),
            ]);

            return [
                'facture_id'  => $facture->id,
                'facture_ref' => $facture->reference,
                'lignes'      => $resultats,
            ];
        });
    }

    /* ═══════════════════════════════════════════════════════════
       COMMANDE (nouveau)
       ═══════════════════════════════════════════════════════════ */

    public function cartesAttenduesPourCommande(CommandeClient $commande): array
    {
        $commande->load(['client', 'lignes.produit']);

        $lignes = [];

        foreach ($commande->lignes as $ligne) {
            $produit = $ligne->produit;
            if (! $produit) continue;

            $type = is_array($produit->type) ? ($produit->type[0] ?? null) : $produit->type;
            if ($type !== 'CARTE_SIM') continue;

            $existantes = ActivationSim::where('commande_id', $commande->id)
                ->where('ligne_commande_id', $ligne->id)
                ->orderBy('id')
                ->get();

            $cartes = [];
            for ($i = 0; $i < (int) $ligne->quantite; $i++) {
                $existante = $existantes->get($i);
                $cartes[] = [
                    'id'                 => $existante?->id,
                    'numero_telephone'   => $existante?->numero_telephone,
                    'date'               => $existante?->date_statut?->toDateString(),
                    'statut'             => $existante?->statut,
                    'preuve_fichier_ref' => $existante?->preuve_fichier_ref,
                ];
            }

            $lignes[] = [
                'ligne_commande_id' => $ligne->id,
                'produit' => [
                    'id'   => $produit->id,
                    'nom'  => $produit->nom,
                    'code' => $produit->code_barre,
                ],
                'quantite' => (int) $ligne->quantite,
                'cartes'   => $cartes,
            ];
        }

        return [
            'commande' => [
                'id'        => $commande->id,
                'reference' => $commande->reference,
                'statut'    => $commande->statut,
                'total'     => $commande->total,
            ],
            'client' => [
                'id'          => $commande->client?->id,
                'nom_complet' => $commande->client?->nom_complet,
                'code_client' => $commande->client?->code_client,
                'telephone'   => $commande->client?->telephone,
            ],
            'lignes' => $lignes,
        ];
    }

    public function renseignerCartesPourCommande(CommandeClient $commande, array $data, Utilisateur $auteur): array
    {
        return DB::transaction(function () use ($commande, $data, $auteur) {
            $commande->load(['client', 'lignes.produit']);

            $resultats = [];

            foreach ($data['lignes'] as $ligneData) {
                $ligne = $commande->lignes->firstWhere('id', (int) $ligneData['ligne_commande_id']);
                if (! $ligne) {
                    throw ValidationException::withMessages([
                        'lignes' => "Ligne de commande introuvable : {$ligneData['ligne_commande_id']}.",
                    ]);
                }

                $produit = $ligne->produit;
                $type = is_array($produit->type) ? ($produit->type[0] ?? null) : $produit->type;
                if ($type !== 'CARTE_SIM') {
                    throw ValidationException::withMessages([
                        'lignes' => "Le produit '{$produit->nom}' n'est pas une carte SIM.",
                    ]);
                }

                $cartes = $ligneData['cartes'] ?? [];
                if (count($cartes) !== (int) $ligne->quantite) {
                    throw ValidationException::withMessages([
                        'lignes' => "« {$produit->nom} » : {$ligne->quantite} carte(s) attendue(s), " . count($cartes) . ' fournie(s).',
                    ]);
                }

                $normalisees = array_map(fn ($c) => self::normaliserCarte((array) $c), $cartes);

                $numeros = array_column($normalisees, 'numero_telephone');
                if (count($numeros) !== count(array_unique($numeros))) {
                    throw ValidationException::withMessages([
                        'lignes' => "« {$produit->nom} » : un même numéro est renseigné plusieurs fois.",
                    ]);
                }

                $idsExistants = ActivationSim::where('commande_id', $commande->id)
                    ->where('ligne_commande_id', $ligne->id)
                    ->pluck('id')
                    ->all();

                $conflits = ActivationSim::whereIn('numero_telephone', $numeros)
                    ->when($idsExistants, fn ($q) => $q->whereNotIn('id', $idsExistants))
                    ->pluck('numero_telephone')
                    ->all();

                if ($conflits) {
                    throw ValidationException::withMessages([
                        'lignes' => "Numéro(s) déjà enregistré(s) ailleurs : " . implode(', ', $conflits),
                    ]);
                }

                ActivationSim::where('commande_id', $commande->id)
                    ->where('ligne_commande_id', $ligne->id)
                    ->delete();

                $creees = [];
                foreach ($normalisees as $carte) {
                    $activation = $this->enregistrer(
                        $commande->client,
                        $carte,
                        $auteur,
                        [
                            'produit_id'        => $produit->id,
                            'commande_id'       => $commande->id,
                            'ligne_commande_id' => $ligne->id,
                            'agent_dsa_id'      => $auteur->agentDsa?->id ?? $commande->agent_dsa_id,
                        ]
                    );

                    $creees[] = [
                        'id'               => $activation->id,
                        'reference'        => $activation->reference,
                        'numero_telephone' => $activation->numero_telephone,
                        'statut'           => $activation->statut,
                        'date'             => $activation->date_statut?->toDateString(),
                    ];
                }

                $resultats[] = [
                    'ligne_commande_id' => $ligne->id,
                    'produit_nom'       => $produit->nom,
                    'cartes'            => $creees,
                ];
            }

            $auteur->logAudit('SIM_RENSEIGNEES_COMMANDE', null, [
                'commande_id' => $commande->id,
                'reference'   => $commande->reference,
                'lignes'      => count($resultats),
            ]);

            return [
                'commande_id'  => $commande->id,
                'commande_ref' => $commande->reference,
                'lignes'       => $resultats,
            ];
        });
    }

    /**
     * État global des SIM pour une commande (utilisé par LivraisonDsaController).
     *
     * @return array{
     *   necessite_activation: bool,
     *   cartes_sim: array<int, array{
     *     ligne_id: int, produit_id: int, produit_nom: string, quantite: int,
     *     enregistrees: int, activees: int, avec_preuve: int, toutes_traitees: bool
     *   }>
     * }
     */
    public function etatSimPourCommande(CommandeClient $commande): array
    {
        $commande->loadMissing(['lignes.produit']);

        $cartesSim = collect($commande->lignes ?? [])
            ->filter(fn ($l) => $l->produit?->estCarteSim())
            ->map(function ($l) use ($commande) {
                $activations = ActivationSim::where('commande_id', $commande->id)
                    ->where('ligne_commande_id', $l->id)
                    ->get();

                $qte      = (int) $l->quantite;
                $nb       = $activations->count();
                $nbActive = $activations->where('statut', ActivationSim::STATUT_ACTIVE)->count();
                $nbPreuve = $activations->filter(fn ($a) => (bool) $a->preuve_fichier_ref)->count();

                return [
                    'ligne_id'         => $l->id,
                    'produit_id'       => $l->produit_id,
                    'produit_nom'      => $l->produit->nom,
                    'quantite'         => $qte,
                    'enregistrees'     => $nb,
                    'activees'         => $nbActive,
                    'avec_preuve'      => $nbPreuve,
                    'toutes_traitees'  => $nb === $qte && $nbActive === $qte && $nbPreuve === $qte,
                ];
            })
            ->values()
            ->all();

        return [
            'necessite_activation' => collect($cartesSim)->contains(fn ($c) => ! $c['toutes_traitees']),
            'cartes_sim'           => $cartesSim,
        ];
    }

    /* ═══════════════════════════════════════════════════════════
       INTERNE
       ═══════════════════════════════════════════════════════════ */

    private function produitCarteSim(?int $produitId): Produit
    {
        if (! $produitId) {
            throw ValidationException::withMessages([
                'produit_id' => 'Produit obligatoire pour une nouvelle carte.',
            ]);
        }

        $produit = Produit::findOrFail($produitId);

        if (! $produit->actif) {
            throw ValidationException::withMessages([
                'produit_id' => "Le produit '{$produit->nom}' est inactif.",
            ]);
        }

        if (! $produit->estCarteSim()) {
            throw ValidationException::withMessages([
                'produit_id' => "Le produit '{$produit->nom}' n'est pas une carte SIM (type CARTE_SIM).",
            ]);
        }

        return $produit;
    }
}