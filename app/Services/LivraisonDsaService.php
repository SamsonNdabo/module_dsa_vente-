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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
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

    /* ═══════════════════════════════════════════════════════════
       1. PÉRIMÈTRE ET ACCÈS
       ═══════════════════════════════════════════════════════════ */

    /**
     * Livraisons visibles pour l'utilisateur (périmètre DSA).
     */
    public function visiblesPour(Utilisateur $user): Builder
    {
        $requete = Livraison::query()->whereNotNull('commande_id');

        // 1. SUPER_ADMIN / permission globale : tout
        if ($user->hasRole(['SUPER_ADMIN']) || $user->hasPermission('dsa.livraisons.superviser')) {
            return $requete;
        }

        // 2. Agent DSA : livraisons de la succursale de son agent (zone)
        $agent = $user->agentDsa;

        if ($agent) {
            $succursaleId = $agent->loadMissing('zone')->zone?->succursale_id;

            return $succursaleId
                ? $requete->where('succursale_id', $succursaleId)
                : $requete->whereRaw('1 = 0');
        }

        // 3. Superviseur / chef d'agence : livraisons de sa succursale
        if ($user->hasRole(['SUPERVISEUR', 'CHEF_AGENCE']) && $user->succursale_id) {
            return $requete->where('succursale_id', $user->succursale_id);
        }

        // 4. Sinon : rien
        return $requete->whereRaw('1 = 0');
    }

    /**
     * Récupère une livraison visible pour l'utilisateur (ou 404).
     */
    public function livraisonVisible(Utilisateur $user, int $id): Livraison
    {
        return $this->visiblesPour($user)->findOrFail($id);
    }

    /**
     * Contrôle d'accès à UNE livraison (lecture comme écriture).
     */
    public function exigerAcces(Livraison $livraison, Utilisateur $user): void
    {
        if ($user->hasRole(['SUPER_ADMIN']) || $user->hasPermission('dsa.livraisons.superviser')) {
            return;
        }

        $agent = $user->agentDsa;

        if ($agent) {
            if (! $agent->estActif()) {
                throw new AuthorizationException("Votre profil agent n'est pas actif.");
            }

            $succursaleId = $agent->loadMissing('zone')->zone?->succursale_id;

            if (! $succursaleId || (int) $livraison->succursale_id !== (int) $succursaleId) {
                throw new AuthorizationException('Cette livraison appartient à une autre succursale.');
            }

            return;
        }

        if ($user->hasRole(['SUPERVISEUR', 'CHEF_AGENCE']) && $user->succursale_id) {
            if ((int) $livraison->succursale_id !== (int) $user->succursale_id) {
                throw new AuthorizationException('Cette livraison est hors de votre périmètre.');
            }

            return;
        }

        throw new AuthorizationException('Cette livraison est hors de votre périmètre.');
    }

    /* ═══════════════════════════════════════════════════════════
       2. PRÉPARATION APRÈS PAIEMENT
       ═══════════════════════════════════════════════════════════ */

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

    /* ═══════════════════════════════════════════════════════════
       3. LIVRAISON (clôture)
       ═══════════════════════════════════════════════════════════ */

    public function livrer(Livraison $livraison, array $fichiers, ?string $notes, Utilisateur $auteur): Livraison
    {
        if ($livraison->statut === 'LIVREE') {
            throw ValidationException::withMessages(['statut' => 'Livraison déjà clôturée.']);
        }
    
        if (empty($fichiers)) {
            throw ValidationException::withMessages(['fichiers' => 'Au moins une preuve de livraison est obligatoire.']);
        }
    
        $cheminsUploades = [];
    
        try {
            return DB::transaction(function () use ($livraison, $fichiers, $notes, $auteur, &$cheminsUploades) {
                $livraison = Livraison::lockForUpdate()->findOrFail($livraison->id);
    
                if ($livraison->statut === 'LIVREE') {
                    throw ValidationException::withMessages(['statut' => 'Livraison déjà clôturée.']);
                }
    
                $commande = $livraison->commande()
                    ->with(['lignes.produit', 'succursaleAssignee.entite'])
                    ->first();
    
                if (! $commande) {
                    throw ValidationException::withMessages(['commande' => 'Commande introuvable pour cette livraison.']);
                }
    
                $succursaleId = $livraison->succursale_id ?? $commande->succursale_assignee_id;
    
                if (! $succursaleId) {
                    throw ValidationException::withMessages(['succursale' => 'Succursale introuvable pour la livraison.']);
                }
    
                $produitsPartenaires = ($commande->metadata['circuit'] ?? null) === 'HORS_CAISSE';
                $entite = $commande->succursaleAssignee?->entite;
    
                // ═══════════════════════════════════════════════════════════
                // 1) Stock + IMEI + écritures comptables (code existant inchangé)
                // ═══════════════════════════════════════════════════════════
                foreach ($commande->lignes as $ligne) {
                    $produit = $ligne->produit;
                    if (! $produit) {
                        continue;
                    }
    
                    $stock = StockSuccursale::where('succursale_id', $succursaleId)
                        ->where('produit_id', $ligne->produit_id)
                        ->lockForUpdate()
                        ->first();
    
                    if (! $stock) {
                        throw ValidationException::withMessages([
                            'stock' => "Aucun stock enregistré pour « {$produit->nom} ».",
                        ]);
                    }
    
                    if ($stock->quantite_reserve < $ligne->quantite) {
                        throw ValidationException::withMessages([
                            'stock' => "Réservation insuffisante pour « {$produit->nom} » ".
                                "(réservé : {$stock->quantite_reserve}, demandé : {$ligne->quantite}).",
                        ]);
                    }
    
                    $imeiIds = [];
                    if ($produit->gere_imei) {
                        $imeiIds = $commande->occurrences()
                            ->get()
                            ->flatMap(fn ($o) => $o->details['imeis'][$ligne->id] ?? [])
                            ->map(fn ($i) => (int) $i)
                            ->filter()
                            ->unique()
                            ->values()
                            ->all();
                    }
    
                    $options = [
                        'demande_parent_id' => $commande->id,
                        'reference_document' => $commande->reference,
                        'raison' => "Livraison {$livraison->reference} — commande {$commande->reference}",
                        'type_expedition' => 'COMMANDE_DSA_LIVRAISON',
                        'responsable_id' => $auteur->id,
                        'metadata' => [
                            'source' => 'DSA_LIVRAISON',
                            'commande_id' => $commande->id,
                            'livraison_id' => $livraison->id,
                            'ligne_commande_id' => $ligne->id,
                        ],
                    ];
    
                    if ($produit->gere_imei && $imeiIds) {
                        $imeis = ProduitImei::whereIn('id', $imeiIds)
                            ->where('commande_id', $commande->id)
                            ->whereIn('statut', [
                                ProduitImei::STATUT_EN_PREPARATION,
                                ProduitImei::STATUT_RESERVE,
                                ProduitImei::STATUT_EXPEDIE,
                            ])
                            ->lockForUpdate()
                            ->get();
    
                        if ($imeis->count() !== count($imeiIds)) {
                            throw ValidationException::withMessages([
                                'imeis' => "« {$produit->nom} » : IMEI introuvables pour la livraison.",
                            ]);
                        }
                    }
    
                    $mouvement = $stock->expedier((int) $ligne->quantite, $options);
    
                    if ($produit->gere_imei && $imeiIds) {
                        $this->imeiService->verifierImeisApresSortie($imeiIds, $mouvement);
                        $this->imeiService->marquerImeisLivres($imeiIds, $commande->id);
                    }
    
                    if (! $produitsPartenaires) {
                        if (! $entite) {
                            throw ValidationException::withMessages([
                                'ecriture' => 'Aucune entité comptable pour la succursale de la commande.',
                            ]);
                        }
    
                        $montantVente = (float) ($ligne->total ?: (($produit->prix_vente ?? 0) * $ligne->quantite));
    
                        if ($montantVente > 0) {
                            if ($mouvement && (float) $mouvement->cout_total > 0) {
                                $cout = (float) $mouvement->cout_total;
                            } elseif ($mouvement && (float) $mouvement->cout_unitaire > 0) {
                                $cout = (float) $mouvement->cout_unitaire * $ligne->quantite;
                            } else {
                                $cout = (float) ($produit->prix_achat ?? 0) * $ligne->quantite;
                                Log::warning('[DSA] Coût FIFO absent, repli sur le prix d\'achat', [
                                    'livraison' => $livraison->reference,
                                    'produit' => $produit->nom,
                                ]);
                            }
    
                            $resultat = $this->ecritureService->creerEcritureSimple([
                                'montant' => $montantVente,
                                'entite_id' => $entite->id,
                                'succursale_id' => $succursaleId,
                                'code' => 'FIT',
                                'operation_libelle' => 'Vente au comptant',
                                'libelle' => 'Vente de '.$produit->nom,
                                'date_ecriture' => now()->format('Y-m-d'),
                                'reference' => 'LIV-'.$livraison->reference.'-'.$produit->id,
                                'auto_overrides' => [[
                                    'id_auto' => null,
                                    'libelle' => 'Déstockage de '.$produit->nom,
                                    'use_default' => false,
                                    'valeur' => $cout,
                                ]],
                            ]);
    
                            if (isset($resultat['success']) && $resultat['success'] === false) {
                                throw ValidationException::withMessages([
                                    'ecriture' => $resultat['message'] ?? 'Erreur création écriture comptable.',
                                ]);
                            }
                        }
                    }
                }
    
                // ═══════════════════════════════════════════════════════════
                // 2) Upload des preuves (rollback disque si échec)
                // ═══════════════════════════════════════════════════════════
                $chemins = [];
                foreach ($fichiers as $fichier) {
                    if (! $fichier instanceof UploadedFile) {
                        throw ValidationException::withMessages(['fichiers' => 'Fichier invalide.']);
                    }
    
                    $chemin = $fichier->store('livraisons/preuves', 'public');
                    if (! $chemin) {
                        throw new \RuntimeException('Impossible de stocker la preuve de livraison.');
                    }
    
                    $chemins[] = $chemin;
                }
                $cheminsUploades = $chemins;
    
                $preuvesExistantes = $livraison->preuve_livraison ?? [];
                if (! is_array($preuvesExistantes)) {
                    $preuvesExistantes = [];
                }
    
                $livraison->forceFill([
                    'statut' => 'LIVREE',
                    'preuve_livraison' => array_merge($preuvesExistantes, $chemins),
                    'date_livraison_reelle' => now(),
                    'instructions_livraison' => $notes ?? $livraison->instructions_livraison,
                ])->save();
    
                $livraison->ajouterHistorique('LIVREE', 'Livraison clôturée avec preuves');
    
                // ═══════════════════════════════════════════════════════════
                // 3) ✅ COHÉRENCE COMMANDE / OCCURRENCE
                // ═══════════════════════════════════════════════════════════
                $commandeService = app(\App\Services\CommandeDsaService::class);
    
                if ($livraison->occurrence_id) {
                    // Cas nominal : livraison d'une occurrence → transition LIVREE + synchronisation
                    $occurrence = \App\Models\CommandeOccurrence::find($livraison->occurrence_id);
    
                    if ($occurrence && $occurrence->statut !== 'LIVREE') {
                        $commandeService->clôturerOccurrence($occurrence, $auteur);
                    }
                } else {
                    // Cas hérité / e-commerce : commande sans occurrence → clôture directe
                    $commandeService->cloturerCommandeSansOccurrence($commande);
                }
    
                return $livraison->fresh();
            });
        } catch (\Throwable $e) {
            foreach ($cheminsUploades as $chemin) {
                try {
                    Storage::disk('public')->delete($chemin);
                } catch (\Throwable $cleanupError) {
                    Log::warning('[DSA] Impossible de supprimer une preuve après rollback', [
                        'chemin' => $chemin,
                        'error' => $cleanupError->getMessage(),
                    ]);
                }
            }
    
            Log::error('[DSA] Échec livraison — rollback complet', [
                'livraison_id' => $livraison->id,
                'error' => $e->getMessage(),
            ]);
    
            throw $e;
        }
    }
}