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

/**
 * Cartes SIM : numéro de téléphone + date + statut (ACTIVE / DESACTIVE), rattachées au client.
 *
 * Deux portes d'entrée :
 *  - activer()      : activation explicite AVEC PREUVE obligatoire (photo / fichier opérateur) ;
 *  - enregistrer()  : enregistrement à la souscription (numéro, date, statut choisis par l'agent), sans preuve ;
 *                     la preuve se joint ensuite avec activer() ou joindrePreuve().
 */
class ActivationSimService
{
    public function __construct(private SequenceService $sequences) {}

    /* ═══════════════════════════════════════════════════════════
       VALIDATION (sans accès base : utilisable seule)
       ═══════════════════════════════════════════════════════════ */

    /** Forme canonique d'un numéro (+243... par défaut — indicatif à confirmer avec STAREHE). */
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

    /**
     * Valide et normalise une carte : numéro de téléphone, date, statut — et rien de plus.
     *
     * @return array{numero_telephone: string, date: string, statut: string}
     *
     * @throws ValidationException
     */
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
            'date' => $date->toDateString(),
            'statut' => $statut,
        ];
    }

    /* ═══════════════════════════════════════════════════════════
       ACTIVATION AVEC PREUVE
       ═══════════════════════════════════════════════════════════ */

    /**
     * Activer une SIM en une seule action : activation + preuve.
     *
     * Le client et l'agent sont auto-remplis :
     *  - client_id    : passé explicitement OU déduit via facture / commande
     *  - agent_dsa_id : utilisateur connecté (si agent DSA) OU agent du client
     *  - date         : aujourd'hui par défaut ; statut forcé à ACTIVE
     *
     * La preuve (photo / fichier opérateur) est OBLIGATOIRE.
     *
     * Si la carte a déjà été enregistrée à la souscription (même numéro, même client), elle est activée et la
     * preuve lui est jointe ; sinon la carte est créée (produit_id obligatoire, produit de type CARTE_SIM).
     *
     * @param  array{client_id?: int, facture_id?: int, commande_id?: int, produit_id?: int, numero_telephone: string, date?: string, notes?: string}  $data
     */
    public function activer(array $data, UploadedFile $preuve, Utilisateur $auteur): ActivationSim
    {
        return DB::transaction(function () use ($data, $preuve, $auteur) {
            // 1. Résolution du client (obligatoire)
            $clientId = $data['client_id'] ?? null;
            $factureId = $data['facture_id'] ?? null;
            $commandeId = $data['commande_id'] ?? null;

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

            // 2. Numéro et date (le statut est toujours ACTIVE ici)
            $carte = self::normaliserCarte([
                'numero_telephone' => $data['numero_telephone'] ?? null,
                'date' => $data['date'] ?? now()->toDateString(),
                'statut' => ActivationSim::STATUT_ACTIVE,
            ]);

            // 3. Carte déjà enregistrée (souscription) ou nouvelle
            $existante = ActivationSim::where('numero_telephone', $carte['numero_telephone'])->lockForUpdate()->first();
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
                    'statut' => ActivationSim::STATUT_ACTIVE,
                    'date_statut' => $carte['date'],
                    'facture_id' => $existante->facture_id ?? $factureId,
                    'commande_id' => $existante->commande_id ?? $commandeId,
                    'notes' => $data['notes'] ?? $existante->notes,
                ]);

                $activation = $existante;
            } else {
                $produit = $this->produitCarteSim($data['produit_id'] ?? null);

                $activation = ActivationSim::create([
                    'reference' => $this->sequences->suivant('ACTIVATION_SIM', 'SIM'),
                    'client_id' => $client->id,
                    'agent_dsa_id' => $auteur->agentDsa?->id ?? $client->agent_dsa_id,
                    'produit_id' => $produit->id,
                    'facture_id' => $factureId,
                    'commande_id' => $commandeId,
                    'numero_telephone' => $carte['numero_telephone'],
                    'statut' => ActivationSim::STATUT_ACTIVE,
                    'date_statut' => $carte['date'],
                    'notes' => $data['notes'] ?? null,
                ]);
            }

            // 4. Preuve (obligatoire)
            $this->stockerPreuve($activation, $preuve, $auteur);

            // 5. Incrément objectif SIM (best effort, ne bloque pas) — une seule fois par carte
            // if (! $etaitActive && $activation->agent_dsa_id) {
            //     $this->incrementerObjectif($activation, (int) $activation->agent_dsa_id, $auteur);
            // }

            // 6. Audit
            $auteur->logAudit('SIM_ACTIVEE', null, [
                'activation_id' => $activation->id,
                'reference' => $activation->reference,
                'numero_telephone' => $activation->numero_telephone,
            ]);

            return $activation->fresh();
        });
    }

    /* ═══════════════════════════════════════════════════════════
       PREUVE
       ═══════════════════════════════════════════════════════════ */

    /** Joindre (ou remplacer) la preuve d'une carte déjà enregistrée. */
    public function joindrePreuve(ActivationSim $activation, UploadedFile $preuve, Utilisateur $auteur): ActivationSim
    {
        return DB::transaction(function () use ($activation, $preuve, $auteur) {
            $activation = ActivationSim::lockForUpdate()->findOrFail($activation->id);

            $this->stockerPreuve($activation, $preuve, $auteur);

            $auteur->logAudit('SIM_PREUVE_AJOUTEE', null, [
                'activation_id' => $activation->id,
                'reference' => $activation->reference,
            ]);

            return $activation->fresh();
        });
    }

    /**
     * Télécharger la preuve.
     *
     * @return array{path: string, mime_type: string, nom_original: string}
     */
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
            'path' => $path,
            'mime_type' => $activation->preuve_mime_type ?? 'application/octet-stream',
            'nom_original' => 'preuve_sim_'.$activation->reference.'.'.$extension,
        ];
    }

    /** Stocke le fichier (disque privé), enregistre ses métadonnées et supprime l'ancien fichier éventuel. */
    private function stockerPreuve(ActivationSim $activation, UploadedFile $preuve, Utilisateur $auteur): void
    {
        $ancien = $activation->preuve_fichier_ref;

        $chemin = $preuve->store("dsa/activations_sim/{$activation->id}", 'local');

        $activation->update([
            'preuve_fichier_ref' => $chemin,
            'preuve_mime_type' => $preuve->getMimeType(),
            'preuve_taille_octets' => $preuve->getSize(),
            'preuve_uploaded_by' => $auteur->id,
        ]);

        if ($ancien && $ancien !== $chemin) {
            Storage::disk('local')->delete($ancien);
        }
    }

    /* ═══════════════════════════════════════════════════════════
       ENREGISTREMENT À LA SOUSCRIPTION (sans preuve)
       ═══════════════════════════════════════════════════════════ */

    /**
     * Enregistre une carte pour un client.
     *
     * @param  array{numero_telephone: string, date: string, statut: string}  $carte
     * @param  array{produit_id?: int, facture_id?: int, ligne_facture_id?: int, agent_dsa_id?: int}  $liens  renseignés par le système, jamais saisis
     */
    public function enregistrer(Client $client, array $carte, Utilisateur $auteur, array $liens = []): ActivationSim
    {
        $carte = self::normaliserCarte($carte);

        return DB::transaction(function () use ($client, $carte, $auteur, $liens) {
            $this->exigerNumerosLibres([$carte['numero_telephone']]);

            $agentId = $liens['agent_dsa_id'] ?? $auteur->agentDsa?->id ?? $client->agent_dsa_id;

            $activation = ActivationSim::create([
                'reference' => $this->sequences->suivant('ACTIVATION_SIM', 'SIM'),
                'client_id' => $client->id,
                'agent_dsa_id' => $agentId,
                'produit_id' => $liens['produit_id'] ?? null,
                'facture_id' => $liens['facture_id'] ?? null,
                'ligne_facture_id' => $liens['ligne_facture_id'] ?? null,
                'numero_telephone' => $carte['numero_telephone'],
                'statut' => $carte['statut'],
                'date_statut' => $carte['date'],
            ]);

            // if ($activation->estActive() && $agentId) {
            //     $this->incrementerObjectif($activation, (int) $agentId, $auteur);
            // }

            $auteur->logAudit('SIM_ENREGISTREE', null, [
                'activation_id' => $activation->id,
                'reference' => $activation->reference,
                'numero_telephone' => $activation->numero_telephone,
                'statut' => $activation->statut,
            ]);

            return $activation;
        });
    }

    /* ═══════════════════════════════════════════════════════════
       CHANGEMENT DE STATUT / SUPPRESSION
       ═══════════════════════════════════════════════════════════ */

    /**
     * Active ou désactive une carte existante (le numéro et le client ne changent jamais).
     * Passer à ACTIVE exige une preuve : sinon utiliser activer() ou joindrePreuve().
     */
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
                'statut' => $statut,
                'date' => $date ?: now()->toDateString(),
            ]);

            $avant = [
                'statut' => $activation->statut,
                'date_statut' => $activation->date_statut?->toDateString(),
            ];

            $activation->update(['statut' => $statut, 'date_statut' => $carte['date']]);

            $auteur->logAudit('SIM_STATUT_MODIFIE', $avant, [
                'activation_id' => $activation->id,
                'statut' => $statut,
                'date_statut' => $carte['date'],
            ]);

            return $activation;
        });
    }

    /** Vente annulée ou remboursée : les cartes qui en dépendent passent à DESACTIVE. */
    public function desactiverPourFacture(int $factureId, string $motif, Utilisateur $auteur): int
    {
        $cartes = ActivationSim::where('facture_id', $factureId)
            ->where('statut', ActivationSim::STATUT_ACTIVE)
            ->lockForUpdate()
            ->get();

        foreach ($cartes as $carte) {
            $carte->update([
                'statut' => ActivationSim::STATUT_DESACTIVE,
                'date_statut' => now()->toDateString(),
            ]);
        }

        if ($cartes->isNotEmpty()) {
            $auteur->logAudit('SIM_DESACTIVEE_ANNULATION_VENTE', null, [
                'facture_id' => $factureId,
                'motif' => $motif,
                'cartes' => $cartes->pluck('numero_telephone')->all(),
            ]);
        }

        return $cartes->count();
    }

    /** Supprimer une activation (rare — réservé aux admin). Préférer la désactivation, qui garde la trace. */
    public function supprimer(ActivationSim $activation, Utilisateur $auteur): void
    {
        DB::transaction(function () use ($activation, $auteur) {
            if ($activation->preuve_fichier_ref) {
                Storage::disk('local')->delete($activation->preuve_fichier_ref);
            }

            $auteur->logAudit('SIM_ACTIVATION_SUPPRIMEE', null, [
                'activation_id' => $activation->id,
                'reference' => $activation->reference,
                'numero_telephone' => $activation->numero_telephone,
            ]);

            $activation->delete();
        });
    }

    /** Contrôle anticipé (avant de créer la facture) : aucun numéro ne doit déjà être enregistré. */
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
       INTERNE
       ═══════════════════════════════════════════════════════════ */

    /** Le produit d'une nouvelle carte : obligatoire, actif, de type CARTE_SIM. */
    /**
     * Le produit d'une nouvelle carte : obligatoire, actif, de type CARTE_SIM.
     *
     * @throws ValidationException
     */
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



    /**
     * Cartes SIM attendues pour une facture donnée.
     * Retourne, pour chaque ligne de la facture dont le produit est CARTE_SIM,
     * la quantité et les activations déjà existantes.
     *
     * @return array{
     *   facture: array,
     *   client: array,
     *   agent: array,
     *   lignes: array<int, array{
     *     ligne_facture_id: int,
     *     produit: array,
     *     quantite: int,
     *     cartes: array<int, array{
     *       id: ?int, numero_telephone: ?string, date: ?string,
     *       statut: ?string, preuve_fichier_ref: ?string
     *     }>
     *   }>
     * }
     */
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
                    'id' => $existante?->id,
                    'numero_telephone' => $existante?->numero_telephone,
                    'date' => $existante?->date_statut?->toDateString(),
                    'statut' => $existante?->statut,
                    'preuve_fichier_ref' => $existante?->preuve_fichier_ref,
                ];
            }

            $lignes[] = [
                'ligne_facture_id' => $ligne->id,
                'produit' => [
                    'id' => $produit->id,
                    'nom' => $produit->nom,
                    'code' => $produit->code_barre,
                ],
                'quantite' => (int) $ligne->quantite,
                'cartes' => $cartes,
            ];
        }

        return [
            'facture' => [
                'id' => $facture->id,
                'reference' => $facture->reference,
                'statut' => $facture->statut,
                'total_ttc' => $facture->total_ttc,
                'date_facture' => $facture->date_facture?->toDateString(),
            ],
            'client' => [
                'id' => $facture->client?->id,
                'nom_complet' => $facture->client?->nom_complet,
                'code_client' => $facture->client?->code_client,
                'telephone' => $facture->client?->telephone,
            ],
            'agent' => [
                'id' => $facture->utilisateur?->id,
                'nom_complet' => $facture->utilisateur?->nom_complet,
                'agent_dsa_id' => $facture->utilisateur?->agentDsa?->id,
            ],
            'lignes' => $lignes,
        ];
    }

    /**
     * Enregistre (ou remplace) les cartes SIM pour une facture.
     * Chaque ligne accepte un tableau de cartes (numéro, date, statut).
     *
     * @param  array{
     *   lignes: array<int, array{
     *     ligne_facture_id: int,
     *     cartes: array<int, array{numero_telephone: string, date: string, statut: string}>
     *   }>
     * } $data
     */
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

                // Normaliser / valider en lot
                $normalisees = array_map(fn ($c) => self::normaliserCarte((array) $c), $cartes);

                $numeros = array_column($normalisees, 'numero_telephone');
                if (count($numeros) !== count(array_unique($numeros))) {
                    throw ValidationException::withMessages([
                        'lignes' => "« {$produit->nom} » : un même numéro est renseigné plusieurs fois.",
                    ]);
                }

                // Libérer les numéros des activations déjà rattachées à cette même facture/ligne,
                // pour permettre la mise à jour sans faux conflit.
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

                // Supprimer les anciennes activations de cette ligne (sans preuve) puis recréer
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
                            'produit_id' => $produit->id,
                            'facture_id' => $facture->id,
                            'ligne_facture_id' => $ligne->id,
                            'agent_dsa_id' => $facture->utilisateur?->agentDsa?->id,
                        ]
                    );

                    $creees[] = [
                        'id' => $activation->id,
                        'reference' => $activation->reference,
                        'numero_telephone' => $activation->numero_telephone,
                        'statut' => $activation->statut,
                        'date' => $activation->date_statut?->toDateString(),
                    ];
                }

                $resultats[] = [
                    'ligne_facture_id' => $ligne->id,
                    'produit_nom' => $produit->nom,
                    'cartes' => $creees,
                ];
            }

            $auteur->logAudit('SIM_RENSEIGNEES_FACTURE', null, [
                'facture_id' => $facture->id,
                'reference' => $facture->reference,
                'lignes' => count($resultats),
            ]);

            return [
                'facture_id' => $facture->id,
                'facture_ref' => $facture->reference,
                'lignes' => $resultats,
            ];
        });
    }
}