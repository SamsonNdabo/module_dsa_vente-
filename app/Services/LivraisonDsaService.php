<?php

namespace App\Services;

use App\Models\CommandeOccurrence;
use App\Models\Facture;
use App\Models\Livraison;
use App\Models\ProduitImei;
use App\Models\StockSuccursale;
use App\Models\Utilisateur;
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

    public function visiblesPour(Utilisateur $user): Builder
    {
        $requete = Livraison::query()->whereNotNull('commande_id');

        if ($user->hasRole(['SUPER_ADMIN']) || $user->hasPermission('dsa.livraisons.superviser')) {
            return $requete;
        }

        $agent = $user->agentDsa;

        if ($agent) {
            return $requete->whereHas('commande', function ($q) use ($agent) {
                $q->where('agent_dsa_id', $agent->id);
            });
        }

        if ($user->hasRole(['SUPERVISEUR', 'CHEF_AGENCE']) && $user->succursale_id) {
            return $requete->where('succursale_id', $user->succursale_id);
        }

        return $requete->whereRaw('1 = 0');
    }

    public function livraisonVisible(Utilisateur $user, int $id): Livraison
    {
        return $this->visiblesPour($user)->findOrFail($id);
    }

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

            $commande = $livraison->commande()->first();

            if (! $commande || (int) $commande->agent_dsa_id !== (int) $agent->id) {
                throw new AuthorizationException('Cette livraison ne vous appartient pas.');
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
                'livraison_id'      => $livraison->id,
            ]);

            return $livraison;
        });
    }

    /* ═══════════════════════════════════════════════════════════
       3. LIVRAISON (clôture)
       ═══════════════════════════════════════════════════════════ */

    /**
     * @return array{livraison: Livraison, necessite_activation: bool, cartes_sim_a_activer: array}
     */
    public function livrer(Livraison $livraison, array $fichiers, ?string $notes, Utilisateur $auteur): array
    {
        if ($livraison->statut === 'LIVREE') {
            throw ValidationException::withMessages(['statut' => 'Livraison déjà clôturée.']);
        }
    
        if (empty($fichiers)) {
            throw ValidationException::withMessages(['fichiers' => 'Au moins une preuve de livraison est obligatoire.']);
        }
    
        $cheminsUploades = [];
    
        try {
            $livraison = DB::transaction(function () use ($livraison, $fichiers, $notes, $auteur, &$cheminsUploades) {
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
    
                $occurrence = $livraison->occurrence_id
                    ? CommandeOccurrence::find($livraison->occurrence_id)
                    : null;
    
                $dejaLivree = $occurrence && $occurrence->statut === 'LIVREE';
    
                $produitsPartenaires = ($commande->metadata['circuit'] ?? null) === 'HORS_CAISSE';
                $entite = $commande->succursaleAssignee?->entite;
    
                // ═══════════════════════════════════════════════════════════
                // 1) Stock + IMEI + écritures comptables (si pas déjà fait)
                // ═══════════════════════════════════════════════════════════
                if (! $dejaLivree) {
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
                            'demande_parent_id'  => $commande->id,
                            'reference_document' => $commande->reference,
                            'raison'             => "Livraison {$livraison->reference} — commande {$commande->reference}",
                            'type_expedition'    => 'COMMANDE_DSA_LIVRAISON',
                            'responsable_id'     => $auteur->id,
                            'metadata' => [
                                'source'            => 'DSA_LIVRAISON',
                                'commande_id'       => $commande->id,
                                'livraison_id'      => $livraison->id,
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
    
                        // ═══════════════════════════════════════════════════
                        // ÉCRITURE COMPTABLE
                        // ═══════════════════════════════════════════════════
                        if (! $produitsPartenaires) {
                            if (! $entite) {
                                throw ValidationException::withMessages([
                                    'ecriture' => 'Aucune entité comptable pour la succursale de la commande.',
                                ]);
                            }
    
                            // 1) HT de vente = prix_vente (HT) × quantité
                            $prixVenteHT  = (float) ($produit->prix_vente ?? 0);
                            $montantVenteHT = round($prixVenteHT * (int) $ligne->quantite, 2);
    
                            if ($montantVenteHT <= 0 && (float) $ligne->total_ht > 0) {
                                $montantVenteHT = round((float) $ligne->total_ht, 2);
                            }
    
                            if ($montantVenteHT > 0) {
    
                                // 2) Coût HT d'achat du lot FIFO
                                if ($mouvement && (float) $mouvement->cout_total > 0) {
                                    $coutHT = (float) $mouvement->cout_total;
                                } elseif ($mouvement && (float) $mouvement->cout_unitaire > 0) {
                                    $coutHT = (float) $mouvement->cout_unitaire * (int) $ligne->quantite;
                                } else {
                                    $coutHT = (float) ($produit->prix_achat ?? 0) * (int) $ligne->quantite;
                                    Log::warning('[DSA] Coût FIFO HT absent, repli sur prix_achat produit', [
                                        'livraison' => $livraison->reference,
                                        'produit'   => $produit->nom,
                                    ]);
                                }
    
                                // ⚠️ Si vos cout_total/cout_unitaire sont TTC, décommentez :
                                // $tauxTVA = (float) ($produit->tva ?? 16);
                                // $coutHT  = $coutHT / (1 + $tauxTVA / 100);
    
                                $coutHT = round($coutHT, 2);
    
                                // 3) TTC de vente = prix_vente_TTC × quantité
                                $prixVenteTTC    = (float) ($produit->prix_vente_TTC ?? $produit->prix_vente ?? 0);
                                $montantVenteTTC = round($prixVenteTTC * (int) $ligne->quantite, 2);
    
                                if ($montantVenteTTC <= 0 && (float) $ligne->total_ttc > 0) {
                                    $montantVenteTTC = round((float) $ligne->total_ttc, 2);
                                }
    
                                $resultat = $this->ecritureService->creerEcritureSimple([
                                    'montant'           => $montantVenteHT,                 // ✅ HT
                                    'entite_id'         => $entite->id,
                                    'succursale_id'     => $succursaleId,
                                    'code'              => 'FIT',
                                    'operation_libelle' => 'Vente au comptant',
                                    'libelle'           => 'Vente de '.$produit->nom,
                                    'date_ecriture'     => now()->format('Y-m-d'),
                                    'reference'         => 'LIV-'.$livraison->reference.'-'.$produit->id,
                                    'auto_overrides'    => [
                                        [
                                            'id_auto'     => null,
                                            'libelle'     => 'Déstockage de '.$produit->nom,
                                            'use_default' => false,
                                            'valeur'      => $coutHT,                       // ✅ coût HT lot FIFO
                                        ],
                                        [
                                            'id_auto'     => null,
                                            'libelle'     => 'Vente au comptant',
                                            'use_default' => false,
                                            'valeur'      => $montantVenteTTC,              // ✅ prix_vente_TTC × qte
                                        ],
                                    ],
                                ]);
    
                                if (isset($resultat['success']) && $resultat['success'] === false) {
                                    throw ValidationException::withMessages([
                                        'ecriture' => $resultat['message'] ?? 'Erreur création écriture comptable.',
                                    ]);
                                }
                            }
                        }
                    }
                }
    
                // ═══════════════════════════════════════════════════════════
                // 2) Upload des preuves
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
                    'statut'                  => 'LIVREE',
                    'preuve_livraison'        => array_merge($preuvesExistantes, $chemins),
                    'date_livraison_reelle'   => now(),
                    'instructions_livraison'  => $notes ?? $livraison->instructions_livraison,
                ])->save();
    
                $livraison->ajouterHistorique('LIVREE', $dejaLivree
                    ? 'Preuves ajoutées (livraison déjà clôturée côté commande)'
                    : 'Livraison clôturée avec preuves');
    
                // ═══════════════════════════════════════════════════════════
                // 3) COHÉRENCE COMMANDE / OCCURRENCE
                // ═══════════════════════════════════════════════════════════
                $commandeService = app(\App\Services\CommandeDsaService::class);
    
                if ($livraison->occurrence_id) {
                    if ($occurrence && $occurrence->statut !== 'LIVREE') {
                        $commandeService->cloturerOccurrence($occurrence, $auteur);
                    }
                } else {
                    $commandeService->cloturerCommandeSansOccurrence($commande);
                }
    
                return $livraison->fresh();
            });
    
            // ═══════════════════════════════════════════════════════════
            // 4) Cartes SIM à activer (informatif)
            // ═══════════════════════════════════════════════════════════
            $commande = $livraison->commande()->with('lignes.produit')->first();
    
            $cartesSim = collect($commande?->lignes ?? [])
                ->filter(fn ($l) => $l->produit?->estCarteSim())
                ->map(fn ($l) => [
                    'ligne_id'     => $l->id,
                    'produit_id'   => $l->produit_id,
                    'produit_nom'  => $l->produit->nom,
                    'quantite'     => (int) $l->quantite,
                ])
                ->values()
                ->all();
    
            return [
                'livraison'            => $livraison,
                'necessite_activation' => ! empty($cartesSim),
                'cartes_sim_a_activer' => $cartesSim,
            ];
        } catch (\Throwable $e) {
            foreach ($cheminsUploades as $chemin) {
                try {
                    Storage::disk('public')->delete($chemin);
                } catch (\Throwable $cleanupError) {
                    Log::warning('[DSA] Impossible de supprimer une preuve après rollback', [
                        'chemin' => $chemin,
                        'error'  => $cleanupError->getMessage(),
                    ]);
                }
            }
    
            Log::error('[DSA] Échec livraison — rollback complet', [
                'livraison_id' => $livraison->id,
                'error'        => $e->getMessage(),
            ]);
    
            throw $e;
        }
    }

    /**
     * Retourne les informations de téléchargement d'une preuve de livraison.
     *
     * @return array{path: string, nom_original: string, mime_type: string}
     */
    public function telechargerPreuve(Livraison $livraison, int $index): array
    {
        $preuves = $livraison->preuve_livraison ?? [];
        if (! is_array($preuves)) {
            $preuves = [];
        }

        if ($index < 0 || ! array_key_exists($index, $preuves)) {
            throw ValidationException::withMessages([
                'preuve' => 'Preuve introuvable à cet index.',
            ]);
        }

        $chemin = $preuves[$index];

        if (! is_string($chemin) || $chemin === '') {
            throw ValidationException::withMessages([
                'preuve' => 'Le chemin de la preuve est invalide.',
            ]);
        }

        if (str_contains($chemin, '..')) {
            throw ValidationException::withMessages([
                'preuve' => 'Chemin de preuve invalide.',
            ]);
        }

        $disque = Storage::disk('public');

        if (! $disque->exists($chemin)) {
            throw ValidationException::withMessages([
                'preuve' => 'Fichier introuvable sur le disque.',
            ]);
        }

        return [
            'path'         => $disque->path($chemin),
            'nom_original' => basename($chemin),
            'mime_type'    => $disque->mimeType($chemin) ?: 'application/octet-stream',
        ];
    }
}