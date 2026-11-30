<?php

namespace App\Services;

use App\Models\EcritureComptable;
use App\Models\Facture;
use App\Models\Livraison;
use App\Models\MouvementStock;
use App\Models\Produit;
use App\Models\ProduitImei;
use App\Models\StockSuccursale;
use App\Models\Utilisateur;
use App\Services\Campagne\CampagneOperationTracker;
use App\Services\ImeiService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class LivraisonDsaService
{
    public function __construct(
        private ImeiService $imeiService,
        private \App\Services\EcritureService $ecritureService,
    ) {}

    public function preparerApresPaiement(Facture $facture, Utilisateur $agent): ?Livraison
    {
        $mode = strtoupper($facture->metadata['mode_livraison'] ?? 'RETRAIT_MAGASIN');

        if (! in_array($mode, ['DOMICILE', 'POINT_RELAIS', 'LIVRAISON'], true)) {
            $facture->update(['statut_logistique' => 'NON_CONCERNE']);
            return null;
        }

        return DB::transaction(function () use ($facture, $agent) {
            $livraison = Livraison::creerDepuisFacture($facture, $agent);

            $facture->update([
                'statut_logistique' => 'EN_ATTENTE_LIVRAISON',
                'livraison_id' => $livraison->id,
            ]);

            return $livraison;
        });
    }

    /**
     * Marque une livraison comme LIVREE.
     *
     * Reproduit EXACTEMENT la logique de SouscriptionService::executerVente() :
     * - Produits partenaires     → sortie de stock, PAS d'écriture comptable
     * - Produits non partenaires → sortie de stock + ÉCRITURE comptable
     *
     * La sortie passe par le système centralisé :
     *   StockSuccursale::expedier() → LotStockService::consommerLots()
     *
     * @param  UploadedFile[]  $fichiers
     */
    public function livrer(Livraison $livraison, array $fichiers, ?string $notes, Utilisateur $auteur): Livraison
    {
        if ($livraison->statut === 'LIVREE') {
            throw ValidationException::withMessages([
                'statut' => 'Cette livraison est déjà marquée comme livrée.',
            ]);
        }

        if (empty($fichiers)) {
            throw ValidationException::withMessages([
                'fichiers' => 'Au moins une preuve (photo / PDF) est obligatoire.',
            ]);
        }

        return DB::transaction(function () use ($livraison, $fichiers, $notes, $auteur) {
            $livraison = Livraison::lockForUpdate()->findOrFail($livraison->id);

            $facture = Facture::where('livraison_id', $livraison->id)
                ->lockForUpdate()
                ->first();

            if (! $facture) {
                throw ValidationException::withMessages([
                    'facture' => 'Aucune facture liée à cette livraison.',
                ]);
            }

            // ═══════════════════════════════════════════════════════════
            // 1. SORTIE DE STOCK — MÊME LOGIQUE QUE LA VENTE
            // ═══════════════════════════════════════════════════════════
            $this->executerSortieStock($facture, $auteur);

            // ═══════════════════════════════════════════════════════════
            // 2. ÉCRITURES COMPTABLES — UNIQUEMENT PRODUITS NON PARTENAIRES
            // ═══════════════════════════════════════════════════════════
            $this->creerEcrituresNonPartenaires($facture, $auteur);

            // ═══════════════════════════════════════════════════════════
            // 3. STOCKAGE DES PREUVES
            // ═══════════════════════════════════════════════════════════
            $preuves = [];
            foreach ($fichiers as $fichier) {
                $chemin = $fichier->store("dsa/livraisons/{$livraison->id}", 'local');

                $preuves[] = [
                    'fichier_ref' => $chemin,
                    'mime_type' => $fichier->getMimeType(),
                    'taille_octets' => $fichier->getSize(),
                    'nom_original' => $fichier->getClientOriginalName(),
                    'uploaded_at' => now()->toDateTimeString(),
                    'uploaded_by' => $auteur->id,
                ];
            }

            // ═══════════════════════════════════════════════════════════
            // 4. MARQUAGE LIVREE
            // ═══════════════════════════════════════════════════════════
            $livraison->marquerLivreeDsa([
                'fichiers' => $preuves,
                'notes' => $notes,
                'agent_id' => $auteur->id,
                'agent_nom' => $auteur->nom_complet,
                'sortie_stock_effectuee' => true,
                'ecritures_creees' => true,
            ], $notes);

            $facture->update([
                'statut_logistique' => 'LIVREE',
                'metadata' => array_merge($facture->metadata ?? [], [
                    'sortie_differee' => false,
                    'sortie_effectuee_at' => now()->toDateTimeString(),
                ]),
            ]);

            // Suivi campagne
            try {
                app(CampagneOperationTracker::class)->trackerVenteFacture($facture->refresh(), $auteur);
            } catch (\Throwable $e) {
                Log::warning('[LivraisonDsa] tracking campagne échoué', [
                    'facture_id' => $facture->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $auteur->logAudit('LIVRAISON_DSA_EFFECTUEE', null, [
                'livraison_id' => $livraison->id,
                'reference' => $livraison->reference,
                'facture_id' => $facture->id,
                'fichiers' => count($preuves),
            ]);

            return $livraison->fresh();
        });
    }

    /**
     * Sortie de stock — même logique que SouscriptionService::sortirStockHorsCaisse()
     * mais appliquée à TOUTES les lignes de la facture (partenaires et non partenaires).
     *
     * Passe par :
     *   StockSuccursale::expedier()  →  LotStockService::consommerLots()
     */
    private function executerSortieStock(Facture $facture, Utilisateur $auteur): void
    {
        // Éviter double sortie si déjà faite
        if ($facture->metadata['sortie_effectuee'] ?? false) {
            return;
        }

        $facture->load('lignes.produit');

        foreach ($facture->lignes as $ligne) {
            $produit = $ligne->produit;

            if (! $produit) {
                throw ValidationException::withMessages([
                    'stock' => "Produit introuvable pour la ligne #{$ligne->id}.",
                ]);
            }

            // Récupérer le stock de la succursale
            $stock = StockSuccursale::where('succursale_id', $facture->succursale_id)
                ->where('produit_id', $produit->id)
                ->lockForUpdate()
                ->first();

            if (! $stock) {
                throw ValidationException::withMessages([
                    'stock' => "Aucun stock enregistré pour '{$produit->nom}' dans la succursale.",
                ]);
            }

            // Vérifier la réservation
            if ($stock->quantite_reserve < $ligne->quantite) {
                throw ValidationException::withMessages([
                    'stock' => "Réservation insuffisante pour '{$produit->nom}' " .
                              "(réservé : {$stock->quantite_reserve}, demandé : {$ligne->quantite}).",
                ]);
            }

            $imeiIds = $ligne->imeis_utilises ?? [];
            if (is_string($imeiIds)) {
                $imeiIds = json_decode($imeiIds, true) ?? [];
            }
            $imeiIds = collect((array) $imeiIds)->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();

            $options = [
                'demande_parent_id' => $facture->id,
                'reference_document' => $facture->reference,
                'raison' => "Livraison DSA — {$facture->reference}",
                'type_expedition' => $facture->metadata['hors_caisse'] ?? false
                    ? 'DSA_LIVRAISON_HORS_CAISSE'
                    : 'DSA_LIVRAISON_CAISSE',
                'responsable_id' => $auteur->id,
                'metadata' => [
                    'source' => 'DSA_LIVRAISON',
                    'facture_id' => $facture->id,
                    'ligne_facture_id' => $ligne->id,
                ],
            ];

            // ── Produit à IMEI : grouper les lots FIFO ─────────────
            if (! $imeiIds) {
                $this->executerExpedition($stock, (int) $ligne->quantite, $options);
                continue;
            }

            if (count($imeiIds) !== (int) $ligne->quantite) {
                throw ValidationException::withMessages([
                    'stock' => "« {$produit->nom} » : " . count($imeiIds) .
                              " IMEI pour {$ligne->quantite} unité(s) vendue(s).",
                ]);
            }

            $imeis = ProduitImei::whereIn('id', $imeiIds)
                ->where('produit_id', $produit->id)
                ->where('succursale_id', $facture->succursale_id)
                ->where('statut', ProduitImei::STATUT_RESERVE)
                ->where('facture_id', $facture->id)
                ->lockForUpdate()
                ->get();

            if ($imeis->count() !== count($imeiIds)) {
                throw ValidationException::withMessages([
                    'stock' => "« {$produit->nom} » : certains IMEI ne sont plus réservés pour cette facture.",
                ]);
            }

            foreach ($imeis as $imei) {
                if (! $imei->lot_stock_id) {
                    throw ValidationException::withMessages([
                        'stock' => "L'IMEI {$imei->numero_imei} n'est associé à aucun lot.",
                    ]);
                }
            }

            $options['lots_fifo'] = $imeis
                ->groupBy('lot_stock_id')
                ->map(fn ($groupe, $lotId) => [
                    'lot_stock_id' => (int) $lotId,
                    'quantite' => $groupe->count(),
                ])
                ->values()
                ->all();
            $options['metadata']['imei_ids'] = $imeiIds;

            $mouvement = $this->executerExpedition($stock, (int) $ligne->quantite, $options);

            // Marquer les IMEI comme vendus (circuit centralisé)
            $this->imeiService->verifierImeisApresSortie($imeiIds, $mouvement);
            $this->imeiService->marquerImeisVendus(
                $imeiIds,
                $mouvement,
                $facture->id,
                (float) $ligne->prix_unitaire_ttc
            );
        }

        // Marquer la sortie comme effectuée (idempotence)
        $facture->update([
            'metadata' => array_merge($facture->metadata ?? [], [
                'sortie_effectuee' => true,
                'sortie_effectuee_at' => now()->toDateTimeString(),
            ]),
        ]);
    }

    /**
     * Wrapper pour appeler StockSuccursale::expedier() en convertissant
     * les exceptions "nues" en ValidationException 422.
     */
    private function executerExpedition(StockSuccursale $stock, int $quantite, array $options): MouvementStock
    {
        try {
            return $stock->expedier($quantite, $options);
        } catch (\Exception $e) {
            if ($e::class === \Exception::class) {
                throw ValidationException::withMessages(['stock' => $e->getMessage()]);
            }
            throw $e;
        }
    }
    public function exigerAcces(Livraison $livraison, ?Utilisateur $user): void
    {
        if (! $user) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Utilisateur non authentifié.');
        }

        if ($user->hasRole(['SUPER_ADMIN'])) {
            return;
        }

        $autorise = $this->visiblesPour($user)
            ->whereKey($livraison->id)
            ->exists();

        if (! $autorise) {
            throw new \Illuminate\Auth\Access\AuthorizationException(
                "Vous n'êtes pas autorisé à accéder à cette livraison."
            );
        }
    }

    /**
     * Écritures comptables — UNIQUEMENT pour les produits NON partenaires.
     * Reproduit exactement la logique de CommandeService::validerPaiement()
     * (écritures FIT avec coût FIFO réel).
     */
    private function creerEcrituresNonPartenaires(Facture $facture, Utilisateur $auteur): void
    {
        // Idempotence
        if ($facture->metadata['ecritures_creees'] ?? false) {
            return;
        }

        $facture->load('lignes.produit');

        $entite = $facture->succursale?->entite;
        if (! $entite) {
            // Pas d'entité comptable : on ne peut pas créer d'écriture
            Log::warning('[LivraisonDsa] Pas d\'entité comptable pour la facture', [
                'facture_id' => $facture->id,
            ]);
            return;
        }

        $ecrituresCreees = 0;

        foreach ($facture->lignes as $ligne) {
            $produit = $ligne->produit;
            if (! $produit) continue;

            // ✅ FILTRE : on ne crée des écritures QUE pour les non-partenaires
            $estPartenaire = (bool) ($ligne->metadata['est_partenaire'] ?? false);
            if ($estPartenaire) {
                continue;
            }

            $montantProduit = ($produit->prix_vente ?? 0) * $ligne->quantite;
            if ($montantProduit <= 0) continue;

            // Coût FIFO réel (mouvement de sortie)
            $mouvementSortie = MouvementStock::where('produit_id', $produit->id)
                ->where('reference_document', $facture->reference)
                ->whereIn('type_mouvement', ['SORTIE', 'TRANSFERT'])
                ->latest('date_mouvement')
                ->first();

            if ($mouvementSortie && $mouvementSortie->cout_unitaire > 0) {
                $coutUnitaire = (float) $mouvementSortie->cout_unitaire;
            } else {
                $coutUnitaire = (float) ($produit->prix_achat ?? 0);
            }

            $montantDestockage = $coutUnitaire * $ligne->quantite;

            $result = $this->ecritureService->creerEcritureSimple([
                'montant' => $montantProduit,
                'entite_id' => $entite->id,
                'succursale_id' => $facture->succursale_id,
                'code' => 'FIT',
                'operation_libelle' => 'Livraison DSA — facture ' . $facture->reference,
                'libelle' => 'Vente de ' . $produit->nom,
                'date_ecriture' => now()->format('Y-m-d'),
                'reference' => 'LIV-' . $facture->reference . '-' . $produit->id,
                'auto_overrides' => [
                    [
                        'id_auto' => null,
                        'libelle' => 'Déstockage de ' . $produit->nom,
                        'use_default' => false,
                        'valeur' => $montantDestockage,
                    ],
                ],
            ]);

            if (isset($result['success']) && $result['success'] === false) {
                throw ValidationException::withMessages([
                    'ecriture' => $result['message'] ?? 'Erreur création écriture comptable.',
                ]);
            }

            $ecrituresCreees++;
        }

        // Marquer les écritures comme créées (idempotence)
        $facture->update([
            'metadata' => array_merge($facture->metadata ?? [], [
                'ecritures_creees' => true,
                'ecritures_creees_at' => now()->toDateTimeString(),
                'nb_ecritures' => $ecrituresCreees,
            ]),
        ]);
    }

    public function telechargerPreuve(Livraison $livraison, int $index): array
    {
        $preuves = $livraison->preuve_livraison ?? [];
        $preuve = $preuves['fichiers'][$index] ?? null;

        if (! $preuve) {
            throw ValidationException::withMessages(['preuve' => 'Preuve introuvable.']);
        }

        $path = Storage::disk('local')->path($preuve['fichier_ref']);
        if (! file_exists($path)) {
            throw ValidationException::withMessages(['preuve' => 'Fichier introuvable sur le disque.']);
        }

        return [
            'path' => $path,
            'mime_type' => $preuve['mime_type'] ?? 'application/octet-stream',
            'nom_original' => $preuve['nom_original'] ?? ('preuve_livraison_' . $livraison->reference),
        ];
    }

    public function enAttentePour(Utilisateur $user)
    {
        $query = Livraison::where('statut', 'EN_ATTENTE')
            ->with(['client:id,nom_complet,code_client,telephone']);

        if ($user->agentDsa && $user->agentDsa->succursale_id) {
            $query->where('succursale_id', $user->agentDsa->succursale_id);
        }

        return $query->latest('id');
    }
    
    public function visiblesPour(Utilisateur $user)
    {
        $query = Livraison::query();

        // Si le modèle Livraison utilise le trait HasVisibilityScope :
        if (method_exists(Livraison::class, 'scopeVisiblePour')) {
            return $query->visiblePour($user);
        }

        // Fallback si Livraison n'utilise pas HasVisibilityScope
        if ($user->hasRole(['SUPER_ADMIN'])) {
            return $query;
        }

        if ($user->hasRole(['SUPERVISEUR', 'CHEF_AGENCE'])) {
            return $query->where(function ($q) use ($user) {
                $q->where('superviseur_id', $user->id);
                if ($user->succursale_id) {
                    $q->orWhere('succursale_id', $user->succursale_id);
                }
            });
        }

        if ($user->hasRole(['AGENT_DSA'])) {
            return $query->where('utilisateur_id', $user->id);
        }

        return $query->whereRaw('1 = 0');
    }
}