@extends('layouts.app')

@section('title', 'Souscription Client')
@section('page_title', 'Souscription Client')

@section('content')
<div class="max-w-5xl mx-auto space-y-5" x-data="wizard()" x-cloak>

    {{-- Barre de progression --}}
    <div class="bg-white rounded-xl shadow-sm p-4">
        <ol class="flex items-center justify-between">
            <template x-for="(s, i) in steps" :key="i">
                <li class="flex-1 flex items-center"
                    :class="i < steps.length - 1 ? 'after:content-[\'\'] after:flex-1 after:h-0.5 after:mx-2' : ''">
                    <span class="flex items-center justify-center w-9 h-9 rounded-full text-sm font-bold shrink-0 transition"
                          :class="{
                              'bg-emerald-500 text-white': currentStep > (i + 1),
                              'bg-indigo-600 text-white ring-4 ring-indigo-100': currentStep === (i + 1),
                              'bg-gray-200 text-gray-500': currentStep < (i + 1),
                          }">
                        <template x-if="currentStep > (i + 1)"><i class="fas fa-check"></i></template>
                        <template x-if="currentStep <= (i + 1)"><span x-text="i + 1"></span></template>
                    </span>
                    <span class="ml-2 hidden md:block">
                        <p class="text-xs uppercase tracking-wide"
                           :class="currentStep === (i + 1) ? 'text-indigo-600 font-semibold' :
                                  (currentStep > (i + 1) ? 'text-emerald-600 font-semibold' : 'text-gray-400')"
                           x-text="`Étape ${i + 1}`"></p>
                        <p class="text-sm font-medium"
                           :class="currentStep === (i + 1) ? 'text-gray-900' :
                                  (currentStep > (i + 1) ? 'text-emerald-700' : 'text-gray-500')"
                           x-text="s"></p>
                    </span>
                </li>
            </template>
        </ol>
    </div>

    {{-- ══════════════ ÉTAPE 1 : CLIENT ══════════════ --}}
    <div x-show="currentStep === 1" x-cloak class="bg-white rounded-xl shadow-sm p-4">
        <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide mb-3">
            <span class="inline-flex items-center justify-center w-6 h-6 rounded-full bg-indigo-600 text-white text-xs mr-2">1</span>
            Sélectionner un client
        </h3>
        <div class="relative">
            <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm"></i>
            <input type="text" id="search-client" placeholder="Rechercher un client (nom, code, téléphone)..."
                   class="w-full pl-10 pr-4 py-2 text-sm border border-gray-200 rounded-lg focus:outline-none focus:border-indigo-500">
        </div>
        <div id="search-client-results" class="mt-2 max-h-56 overflow-y-auto hidden bg-white border border-indigo-200 rounded-lg shadow-lg"></div>

        <div id="client-selectionne" class="hidden mt-3 p-4 bg-emerald-50 border border-emerald-200 rounded-lg">
            <div class="flex items-center justify-between">
                <div>
                    <div class="text-xs text-emerald-600 font-semibold uppercase">Client sélectionné</div>
                    <div id="client-nom" class="font-bold text-gray-900 mt-1"></div>
                    <div id="client-code" class="text-xs text-gray-500"></div>
                    <div id="client-kyc" class="text-xs mt-1"></div>
                </div>
                <button type="button" id="btn-clear-client" class="text-red-500 hover:text-red-700 text-sm">
                    <i class="fas fa-times-circle"></i> Retirer
                </button>
            </div>
        </div>

        <div class="flex justify-end pt-4">
            <button type="button" @click="goNext()" :disabled="!clientSelectionne"
                    class="px-6 py-2.5 text-sm font-semibold text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50">
                Suivant →
            </button>
        </div>
    </div>

    {{-- ══════════════ ÉTAPE 2 : SOUSCRIPTION ══════════════ --}}
    <div x-show="currentStep === 2" x-cloak class="space-y-5">

        <div class="bg-white rounded-xl shadow-sm p-4">
            <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide mb-3">
                <span class="inline-flex items-center justify-center w-6 h-6 rounded-full bg-indigo-600 text-white text-xs mr-2">2</span>
                Type de souscription
            </h3>
            <div class="flex gap-2">
                <button type="button" data-type="STOCK" id="tab-stock"
                        class="souscription-type-tab px-4 py-2 text-sm font-semibold rounded-lg border-b-2 border-indigo-600 text-indigo-600">
                    <i class="fas fa-box mr-1"></i> Produits en stock
                </button>
                <button type="button" data-type="EPARGNE" id="tab-epargne"
                        class="souscription-type-tab px-4 py-2 text-sm font-semibold rounded-lg border-b-2 border-transparent text-gray-500">
                    <i class="fas fa-piggy-bank mr-1"></i> Épargne
                </button>
            </div>
        </div>

        {{-- BLOC STOCK --}}
        <div id="bloc-stock" class="space-y-5">

            <div class="bg-white rounded-xl shadow-sm p-4">
                <label class="block text-sm font-semibold text-gray-700 mb-1">Filtrer par partenaire</label>
                <select id="partenaire_id" class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                    <option value="">— Tous —</option>
                </select>
            </div>

            <div class="bg-white rounded-xl shadow-sm p-4">
                <div id="produits-liste" class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div class="col-span-2 text-sm text-gray-400 italic text-center py-4">Chargement...</div>
                </div>
            </div>

            <div id="panier-bloc" class="hidden bg-white rounded-xl shadow-sm p-4">
                <h3 class="text-sm font-bold text-gray-800 uppercase tracking-wide mb-3">
                    <span class="inline-flex items-center justify-center w-6 h-6 rounded-full bg-indigo-600 text-white text-xs mr-2">3</span>
                    Panier
                </h3>

                <div id="panier-liste" class="space-y-3 mb-4"></div>

                <div class="border-t pt-4 space-y-3">
                    <div class="flex justify-between text-sm">
                        <span class="font-semibold text-gray-700">Total panier :</span>
                        <span id="panier-total" class="font-bold text-indigo-600 text-lg">0</span>
                    </div>

                    {{-- Mode d'exécution --}}
                    <div id="mode-execution-bloc" class="p-3 bg-gray-50 rounded-lg">
                        <div class="text-sm font-semibold text-gray-700 mb-2">Mode d'exécution</div>
                        <div class="flex gap-4 flex-wrap">
                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="radio" name="mode_execution" value="AUTO" checked class="text-indigo-600">
                                <span class="text-sm">Auto (vente si stock OK)</span>
                            </label>
                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="radio" name="mode_execution" value="VENTE" class="text-indigo-600">
                                <span class="text-sm">Vente immédiate</span>
                            </label>
                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="radio" name="mode_execution" value="COMMANDE" class="text-indigo-600">
                                <span class="text-sm">Commande</span>
                            </label>
                        </div>
                        <p id="mode-execution-hint" class="text-xs text-gray-500 mt-2 hidden"></p>
                    </div>

                    {{-- Livraison / récurrence — visible quand COMMANDE --}}
                    <div id="livraison-wrapper" class="hidden space-y-4">
                        <div class="p-3 bg-amber-50 border border-amber-200 rounded-lg text-sm text-amber-800">
                            <i class="fas fa-info-circle mr-1"></i>
                            Mode <b>Commande DSA</b> :
                            <ul class="list-disc list-inside mt-1 space-y-0.5">
                                <li>Une <b>occurrence</b> (ou plusieurs si récurrente) sera créée.</li>
                                <li>Une <b>livraison</b> est créée dès la souscription, liée à chaque occurrence.</li>
                                <li>Le paiement se fait <b>occurrence par occurrence</b> depuis la page Commande.</li>
                                <li>Le <b>stock est réservé au moment du paiement</b>, pas à la création.</li>
                            </ul>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-sm font-semibold text-gray-700 mb-1">Mode de livraison *</label>
                                <select id="mode_livraison" class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                                    <option value="RETRAIT_MAGASIN">Retrait magasin</option>
                                    <option value="DOMICILE" selected>Domicile</option>
                                    <option value="POINT_RELAIS">Point relais</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-gray-700 mb-1">Téléphone livraison</label>
                                <input type="text" id="telephone_livraison" class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-gray-700 mb-1">
                                    📅 Date de livraison souhaitée *
                                </label>
                                <input type="date" id="date_livraison_souhaitee" required
                                       class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                                <p class="text-xs text-gray-500 mt-1">
                                    Date de la 1ʳᵉ occurrence. Obligatoire pour une commande.
                                </p>
                            </div>
                            <div class="md:col-span-2">
                                <label class="block text-sm font-semibold text-gray-700 mb-1">Adresse livraison *</label>
                                <input type="text" id="adresse_livraison" class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                            </div>
                        </div>

                        <div class="border-t pt-4">
                            <label class="inline-flex items-center gap-2 cursor-pointer">
                                <input type="checkbox" id="est_recurrente" class="w-4 h-4 rounded accent-indigo-600">
                                <span class="text-sm font-semibold text-gray-700">🔄 Commande récurrente</span>
                            </label>

                            <div id="recurrence-wrapper" class="hidden mt-3 p-4 bg-indigo-50 border border-indigo-200 rounded-lg space-y-3">
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div>
                                        <label class="block text-sm font-semibold text-gray-700 mb-1">Type *</label>
                                        <select id="recurrence_type" class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                                            <option value="AUCUNE">— Aucune —</option>
                                            <option value="HEBDOMADAIRE">Hebdomadaire</option>
                                            <option value="MENSUEL">Mensuel</option>
                                            <option value="TRIMESTRIEL">Trimestriel</option>
                                            <option value="ANNUEL">Annuel</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block text-sm font-semibold text-gray-700 mb-1">Intervalle</label>
                                        <input type="number" id="recurrence_intervalle" min="1" max="12" value="1"
                                               class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                                    </div>
                                    <div>
                                        <label class="block text-sm font-semibold text-gray-700 mb-1">Nb occurrences</label>
                                        <input type="number" id="recurrence_nb_occurrences" min="1" max="100"
                                               class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                                    </div>
                                    <div>
                                        <label class="block text-sm font-semibold text-gray-700 mb-1">Date de fin</label>
                                        <input type="date" id="recurrence_date_fin"
                                               class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                                    </div>
                                </div>
                                <p class="text-xs text-indigo-700">
                                    <i class="fas fa-info-circle mr-1"></i>
                                    Si « Nb occurrences » et « Date de fin » sont vides, une seule occurrence sera créée.
                                </p>
                            </div>
                        </div>
                    </div>

                    <div>
                        <label class="block text-sm font-semibold text-gray-700 mb-1">Notes</label>
                        <textarea id="notes" rows="2" class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg"></textarea>
                    </div>
                </div>
            </div>
        </div>

        {{-- BLOC ÉPARGNE --}}
        <div id="bloc-epargne" class="hidden space-y-5">
            <div class="bg-white rounded-xl shadow-sm p-4">
                <label class="block text-sm font-semibold text-gray-700 mb-1">Produit d'épargne *</label>
                <select id="epargne-produit" class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                    <option value="">— Choisir —</option>
                </select>
            </div>

            <div class="bg-white rounded-xl shadow-sm p-4 space-y-4">
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Montant initial</label>
                    <input type="number" id="montant_initial" min="0" step="0.01" value="0"
                           class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                </div>
            </div>
        </div>

        {{-- Navigation --}}
        <div class="flex justify-between">
            <button type="button" @click="goPrev()"
                    class="px-4 py-2.5 text-sm text-gray-700 bg-gray-100 rounded-lg hover:bg-gray-200">
                ← Retour
            </button>
            <button type="button" id="btn-soumettre"
                    class="px-6 py-2.5 text-sm font-semibold text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50">
                <span class="spinner hidden inline-block w-4 h-4 border-2 border-white/40 border-t-white rounded-full animate-spin mr-1"></span>
                Valider la souscription →
            </button>
        </div>
    </div>

    {{-- ══════════════ ÉTAPE 3 : RÉSULTAT ══════════════ --}}
    <div x-show="currentStep === 3" x-cloak class="space-y-5">
        <div id="resultat-bloc" class="bg-white rounded-xl shadow-sm p-4"></div>

        <div class="flex justify-end gap-2 flex-wrap">
            <a href="{{ route('commandes.index') }}"
               class="px-6 py-2.5 text-sm font-semibold text-white bg-amber-600 rounded-lg hover:bg-amber-700">
                <i class="fas fa-shopping-cart mr-1"></i> Voir les commandes
            </a>
            <a href="{{ route('livraisons.index') }}"
               class="px-6 py-2.5 text-sm font-semibold text-white bg-emerald-600 rounded-lg hover:bg-emerald-700">
                <i class="fas fa-truck mr-1"></i> Voir les livraisons
            </a>
            <button type="button" @click="resetWizard()"
                    class="px-6 py-2.5 text-sm font-semibold text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">
                <i class="fas fa-plus mr-1"></i> Nouvelle souscription
            </button>
        </div>
    </div>
</div>

{{-- MODAL SIM (inchangé) --}}
<div id="sim-modal" class="hidden fixed inset-0 z-[9999] bg-black/50 flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-xl shadow-2xl max-w-lg w-full my-8">
        <div class="flex items-center justify-between p-5 border-b border-gray-100">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-lg bg-blue-100 text-blue-600 flex items-center justify-center">
                    <i class="fas fa-sim-card"></i>
                </div>
                <div>
                    <h3 class="text-lg font-bold text-gray-900">Cartes SIM</h3>
                    <p id="sim-modal-produit" class="text-xs text-gray-500"></p>
                </div>
            </div>
            <button type="button" data-close-sim class="text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-lg w-9 h-9 flex items-center justify-center">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <form id="sim-form" class="p-5 space-y-4">
            <p class="text-xs text-gray-600">Renseignez les informations pour chaque carte SIM achetée.</p>
            <div id="sim-form-liste" class="space-y-4"></div>
        </form>
        <div class="flex justify-end gap-2 p-5 border-t border-gray-100">
            <button type="button" data-close-sim class="px-4 py-2 text-sm text-gray-700 bg-gray-100 rounded-lg hover:bg-gray-200">Annuler</button>
            <button type="submit" form="sim-form" id="btn-sim-valider" class="px-4 py-2 text-sm font-semibold text-white bg-blue-600 rounded-lg hover:bg-blue-700">
                <span class="spinner hidden inline-block w-4 h-4 border-2 border-white/40 border-t-white rounded-full animate-spin mr-1"></span>
                Ajouter au panier
            </button>
        </div>
    </div>
</div>

{{-- MODAL FINALISER (conservé pour les VENTES uniquement) --}}
<div id="finaliser-modal" class="hidden fixed inset-0 z-[9999] bg-black/50 flex items-center justify-center p-4 overflow-y-auto">
    <div class="modal-content bg-white rounded-xl shadow-2xl max-w-lg w-full my-8">
        <div class="flex items-center justify-between p-5 border-b border-gray-100">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-lg bg-emerald-100 text-emerald-600 flex items-center justify-center">
                    <i class="fas fa-cash-register"></i>
                </div>
                <div>
                    <h3 class="text-lg font-bold text-gray-900">Finaliser la vente</h3>
                    <p id="finaliser-facture-ref" class="text-xs text-gray-500 font-mono"></p>
                </div>
            </div>
            <button type="button" data-close-finaliser class="text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-lg w-9 h-9 flex items-center justify-center">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <form id="finaliser-form" class="p-5 space-y-4">
            <input type="hidden" id="finaliser-facture-id">
            <div class="p-3 bg-gray-50 rounded-lg">
                <div class="text-xs text-gray-500 uppercase font-semibold">Circuit</div>
                <div id="finaliser-circ" class="text-sm text-gray-900 font-medium mt-1">Caisse</div>
            </div>
            <div>
                <label class="block text-sm font-semibold text-gray-700 mb-1">Mode de paiement *</label>
                <select id="finaliser-mode" required class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                    <option value="ESPECES">Espèces</option>
                    <option value="MOBILE_MONEY">Mobile Money</option>
                    <option value="VIREMENT">Virement</option>
                </select>
            </div>
            <div>
                <label class="block text-sm font-semibold text-gray-700 mb-1">Montant reçu</label>
                <input type="number" id="finaliser-montant" min="0" step="0.01" class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                <p class="text-xs text-gray-500 mt-1">Laisser vide = montant total</p>
            </div>
            <div>
                <label class="block text-sm font-semibold text-gray-700 mb-1">Notes</label>
                <textarea id="finaliser-notes" rows="2" class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg"></textarea>
            </div>
        </form>
        <div class="flex justify-end gap-2 p-5 border-t border-gray-100">
            <button type="button" data-close-finaliser class="px-4 py-2 text-sm text-gray-700 bg-gray-100 rounded-lg hover:bg-gray-200">Annuler</button>
            <button type="submit" form="finaliser-form" id="btn-finaliser" class="px-4 py-2 text-sm font-semibold text-white bg-emerald-600 rounded-lg hover:bg-emerald-700">
                <span class="spinner hidden inline-block w-4 h-4 border-2 border-white/40 border-t-white rounded-full animate-spin mr-1"></span>
                Payer et finaliser
            </button>
        </div>
    </div>
</div>

{{-- MODAL SIM FACTURE (inchangé) --}}
<div id="sim-facture-modal" class="hidden fixed inset-0 z-[9999] bg-black/50 flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-xl shadow-2xl max-w-2xl w-full my-8">
        <div class="flex items-center justify-between p-5 border-b border-gray-100">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-lg bg-blue-100 text-blue-600 flex items-center justify-center">
                    <i class="fas fa-sim-card"></i>
                </div>
                <div>
                    <h3 class="text-lg font-bold text-gray-900">Renseigner les cartes SIM</h3>
                    <p id="sim-facture-ref" class="text-xs text-gray-500 font-mono"></p>
                </div>
            </div>
            <button type="button" data-close-sim-facture class="text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-lg w-9 h-9 flex items-center justify-center">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <div class="px-5 py-4 bg-gray-50 border-b border-gray-100 grid grid-cols-1 md:grid-cols-3 gap-3 text-sm">
            <div>
                <div class="text-xs text-gray-500 uppercase font-semibold">Client</div>
                <div id="sim-facture-client" class="font-medium text-gray-900">—</div>
            </div>
            <div>
                <div class="text-xs text-gray-500 uppercase font-semibold">Agent connecté</div>
                <div id="sim-facture-agent" class="font-medium text-gray-900">—</div>
            </div>
            <div>
                <div class="text-xs text-gray-500 uppercase font-semibold">Total facture</div>
                <div id="sim-facture-total" class="font-medium text-gray-900">—</div>
            </div>
        </div>

        <form id="sim-facture-form" class="p-5 space-y-4" enctype="multipart/form-data">
            <div id="sim-facture-lignes" class="space-y-4">
                <div class="text-sm text-gray-400 text-center py-4">Chargement…</div>
            </div>
        </form>

        <div class="flex justify-end gap-2 p-5 border-t border-gray-100">
            <button type="button" data-close-sim-facture class="px-4 py-2 text-sm text-gray-700 bg-gray-100 rounded-lg hover:bg-gray-200">Annuler</button>
            <button type="submit" form="sim-facture-form" id="btn-sim-facture-valider" class="px-4 py-2 text-sm font-semibold text-white bg-blue-600 rounded-lg hover:bg-blue-700">
                <span class="spinner hidden inline-block w-4 h-4 border-2 border-white/40 border-t-white rounded-full animate-spin mr-1"></span>
                Enregistrer les SIM
            </button>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    function wizard() {
        return {
            currentStep: 1,
            steps: ['Client', 'Souscription', 'Résultat'],
            clientSelectionne: null,

            init() {
                const observer = new MutationObserver(() => {
                    const nomEl = document.getElementById('client-nom');
                    if (nomEl && nomEl.textContent.trim()) {
                        this.clientSelectionne = {
                            nom: nomEl.textContent.trim(),
                            code: document.getElementById('client-code')?.textContent?.trim() || '',
                        };
                    } else {
                        this.clientSelectionne = null;
                    }
                });
                const bloc = document.getElementById('client-selectionne');
                if (bloc) {
                    observer.observe(bloc, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
                }
            },

            goNext() {
                if (this.currentStep === 1 && !this.clientSelectionne) return;
                if (this.currentStep < this.steps.length) this.currentStep++;
            },
            goPrev() {
                if (this.currentStep > 1) this.currentStep--;
            },
            resetWizard() {
                this.currentStep = 1;
                this.clientSelectionne = null;
                setTimeout(() => location.reload(), 100);
            },
        };
    }
</script>
<script src="{{ asset('js/souscriptions.js') }}?v={{ time() }}"></script>
@endpush