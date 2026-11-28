@extends('layouts.app')

@section('title', 'Commandes DSA')

@section('content')
<div x-data="dsaCommandes()" x-init="charger()" class="p-6 max-w-7xl mx-auto">

    {{-- ═══════════ EN-TÊTE ═══════════ --}}
    <div class="flex items-center justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Commandes DSA</h1>
            <p class="text-sm text-gray-500 mt-1">
                Suivi par occurrence : paiement → préparation → expédition → livraison
            </p>
        </div>
        <a href="{{ route('dsa.souscription') }}"
           class="inline-flex items-center gap-2 px-4 py-2 bg-indigo-600 text-white text-sm font-medium rounded-lg hover:bg-indigo-700">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
            </svg>
            Nouvelle commande
        </a>
    </div>

    {{-- ═══════════ FILTRES ═══════════ --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 mb-4">
        <div class="grid grid-cols-1 md:grid-cols-5 gap-3">
            <input type="text" x-model.debounce.400ms="filtres.q" @input="charger()"
                   placeholder="Référence…"
                   class="border-gray-300 rounded-lg text-sm focus:ring-indigo-500 focus:border-indigo-500">

            <select x-model="filtres.statut" @change="charger()"
                    class="border-gray-300 rounded-lg text-sm">
                <option value="">Tous statuts</option>
                <template x-for="s in statuts" :key="s">
                    <option :value="s" x-text="libelleStatut(s)"></option>
                </template>
            </select>

            <select x-model="filtres.recurrente" @change="charger()" class="border-gray-300 rounded-lg text-sm">
                <option value="">Toutes</option>
                <option value="1">Récurrentes</option>
                <option value="0">Simples</option>
            </select>

            <input type="date" x-model="filtres.du" @change="charger()" class="border-gray-300 rounded-lg text-sm">
            <input type="date" x-model="filtres.au" @change="charger()" class="border-gray-300 rounded-lg text-sm">
        </div>
    </div>

    {{-- ═══════════ TABLE ═══════════ --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead class="bg-gray-50">
                <tr>
                    <th class="px-4 py-3 text-left font-medium text-gray-500">Référence</th>
                    <th class="px-4 py-3 text-left font-medium text-gray-500">Client</th>
                    <th class="px-4 py-3 text-left font-medium text-gray-500">Statut</th>
                    <th class="px-4 py-3 text-left font-medium text-gray-500">Occurrences</th>
                    <th class="px-4 py-3 text-left font-medium text-gray-500">Total</th>
                    <th class="px-4 py-3 text-left font-medium text-gray-500">Date</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                <template x-if="chargement">
                    <tr><td colspan="7" class="px-4 py-10 text-center text-gray-400">Chargement…</td></tr>
                </template>
                <template x-if="!chargement && commandes.length === 0">
                    <tr><td colspan="7" class="px-4 py-10 text-center text-gray-400">Aucune commande.</td></tr>
                </template>
                <template x-for="c in commandes" :key="c.id">
                    <tr class="hover:bg-gray-50 cursor-pointer" @click="ouvrir(c.id)">
                        <td class="px-4 py-3 font-mono text-xs" x-text="c.reference"></td>
                        <td class="px-4 py-3">
                            <div class="font-medium text-gray-900" x-text="c.client?.nom_complet"></div>
                            <div class="text-xs text-gray-500" x-text="c.client?.telephone"></div>
                        </td>
                        <td class="px-4 py-3">
                            <span class="inline-flex px-2 py-1 rounded-full text-xs font-medium"
                                  :class="couleurStatut(c.statut)" x-text="libelleStatut(c.statut)"></span>
                        </td>
                        <td class="px-4 py-3 text-gray-700">
                            <span x-text="c.occurrences_count ?? 0"></span>
                            <span x-show="c.est_recurrente" class="ml-1 text-xs text-indigo-600">(récurrente)</span>
                        </td>
                        <td class="px-4 py-3 font-medium" x-text="formaterMontant(c.total)"></td>
                        <td class="px-4 py-3 text-gray-500" x-text="formaterDate(c.date_commande ?? c.created_at)"></td>
                        <td class="px-4 py-3 text-right">
                            <button class="text-indigo-600 text-xs hover:underline">Détails →</button>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>

        {{-- Pagination --}}
        <div class="px-4 py-3 border-t border-gray-100 flex items-center justify-between text-sm">
            <span class="text-gray-500">
                Page <span x-text="pagination.current_page"></span> / <span x-text="pagination.last_page"></span>
            </span>
            <div class="flex gap-2">
                <button @click="page(pagination.current_page - 1)" :disabled="pagination.current_page <= 1"
                        class="px-3 py-1 border rounded disabled:opacity-40">←</button>
                <button @click="page(pagination.current_page + 1)" :disabled="pagination.current_page >= pagination.last_page"
                        class="px-3 py-1 border rounded disabled:opacity-40">→</button>
            </div>
        </div>
    </div>

    {{-- ═══════════ DRAWER DÉTAIL ═══════════ --}}
    <div x-show="drawer" x-transition.opacity class="fixed inset-0 bg-black/40 z-40" @click="fermer()" x-cloak></div>

    <div x-show="drawer" x-transition:enter="transition transform duration-300"
         x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
         class="fixed top-0 right-0 bottom-0 w-full max-w-2xl bg-white shadow-2xl z-50 overflow-y-auto" x-cloak>

        <template x-if="detail">
            <div>
                {{-- Header --}}
                <div class="sticky top-0 bg-white border-b px-6 py-4 flex items-center justify-between z-10">
                    <div>
                        <h2 class="text-lg font-bold" x-text="detail.reference"></h2>
                        <p class="text-xs text-gray-500" x-text="detail.client?.nom_complet"></p>
                    </div>
                    <button @click="fermer()" class="text-gray-400 hover:text-gray-600">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                        </svg>
                    </button>
                </div>

                <div class="p-6 space-y-6">
                    {{-- Résumé --}}
                    <div class="grid grid-cols-3 gap-3 text-sm">
                        <div class="bg-gray-50 rounded-lg p-3">
                            <div class="text-xs text-gray-500">Total</div>
                            <div class="font-bold" x-text="formaterMontant(detail.total)"></div>
                        </div>
                        <div class="bg-gray-50 rounded-lg p-3">
                            <div class="text-xs text-gray-500">Mode</div>
                            <div class="font-medium" x-text="detail.mode_livraison"></div>
                        </div>
                        <div class="bg-gray-50 rounded-lg p-3">
                            <div class="text-xs text-gray-500">Succursale</div>
                            <div class="font-medium" x-text="detail.succursale_assignee?.nom ?? '—'"></div>
                        </div>
                    </div>

                    {{-- Lignes --}}
                    <div>
                        <h3 class="font-semibold text-sm mb-2">Produits</h3>
                        <div class="border rounded-lg divide-y">
                            <template x-for="l in detail.lignes" :key="l.id">
                                <div class="px-3 py-2 flex items-center justify-between text-sm">
                                    <div>
                                        <div class="font-medium" x-text="l.produit?.nom"></div>
                                        <div class="text-xs text-gray-500" x-text="l.produit?.code_barre"></div>
                                    </div>
                                    <div class="text-right">
                                        <div x-text="l.quantite + ' × ' + formaterMontant(l.prix_unitaire)"></div>
                                        <div class="font-medium" x-text="formaterMontant(l.total)"></div>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>

                    {{-- Occurrences --}}
                    <div>
                        <h3 class="font-semibold text-sm mb-2">Occurrences</h3>
                        <div class="space-y-2">
                            <template x-for="o in detail.occurrences" :key="o.id">
                                <div class="border rounded-lg p-3">
                                    <div class="flex items-center justify-between mb-2">
                                        <div class="flex items-center gap-2">
                                            <span class="text-xs font-mono text-gray-500"
                                                  x-text="'#' + o.numero"></span>
                                            <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-medium"
                                                  :class="couleurStatut(o.statut)"
                                                  x-text="libelleStatut(o.statut)"></span>
                                        </div>
                                        <span class="text-xs text-gray-500"
                                              x-text="formaterDate(o.date_prevue)"></span>
                                    </div>

                                    {{-- Actions selon statut --}}
                                    <div class="flex flex-wrap gap-2 mt-2">
                                        {{-- Paiement --}}
                                        <template x-if="o.statut === 'EN_ATTENTE_PAIEMENT'">
                                            <div class="flex gap-2">
                                                <button @click="ouvrirPaiement(o)"
                                                        class="px-3 py-1 bg-emerald-600 text-white text-xs rounded">
                                                    Encaisser
                                                </button>
                                            </div>
                                        </template>

                                        {{-- Préparation --}}
                                        <template x-if="o.statut === 'ASSIGNEE'">
                                            <button @click="ouvrirPreparation(o)"
                                                    class="px-3 py-1 bg-indigo-600 text-white text-xs rounded">
                                                Préparer (IMEI)
                                            </button>
                                        </template>

                                        {{-- PRETE → expédier ou livrer --}}
                                        <template x-if="o.statut === 'PRETE'">
                                            <div class="flex gap-2">
                                                <button @click="expedier(o)"
                                                        class="px-3 py-1 bg-blue-600 text-white text-xs rounded">
                                                    Expédier
                                                </button>
                                                <button @click="ouvrirLivraison(o)"
                                                        class="px-3 py-1 bg-emerald-600 text-white text-xs rounded">
                                                    Remettre au client
                                                </button>
                                            </div>
                                        </template>

                                        {{-- EN_LIVRAISON → livrer --}}
                                        <template x-if="o.statut === 'EN_LIVRAISON'">
                                            <button @click="ouvrirLivraison(o)"
                                                    class="px-3 py-1 bg-emerald-600 text-white text-xs rounded">
                                                Confirmer livraison
                                            </button>
                                        </template>

                                        {{-- Annulation --}}
                                        <template x-if="!['LIVREE','ANNULEE','EN_LIVRAISON'].includes(o.statut)">
                                            <button @click="ouvrirAnnulation(o)"
                                                    class="px-3 py-1 bg-white border border-red-300 text-red-600 text-xs rounded">
                                                Annuler
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>
            </div>
        </template>
    </div>

    {{-- ═══════════ MODAL PAIEMENT ═══════════ --}}
    <div x-show="modalPaiement" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50">
        <div class="bg-white rounded-xl shadow-xl w-full max-w-md p-6" @click.outside="fermerPaiement()">
            <h3 class="text-lg font-bold mb-4">Encaisser l'occurrence</h3>

            <div class="space-y-3">
                <div>
                    <label class="text-xs text-gray-500">Mode de paiement</label>
                    <select x-model="paiement.mode_paiement" class="w-full border-gray-300 rounded-lg text-sm">
                        <option value="ESPECES">Espèces</option>
                        <option value="MOBILE_MONEY">Mobile Money</option>
                    </select>
                </div>

                <template x-if="paiement.mode_paiement === 'ESPECES'">
                    <div>
                        <label class="text-xs text-gray-500">Montant reçu</label>
                        <input type="number" step="0.01" x-model.number="paiement.montant"
                               class="w-full border-gray-300 rounded-lg text-sm">
                    </div>
                </template>

                <template x-if="paiement.mode_paiement === 'MOBILE_MONEY'">
                    <div>
                        <label class="text-xs text-gray-500">Numéro mobile</label>
                        <input type="text" x-model="paiement.numero_mobile"
                               class="w-full border-gray-300 rounded-lg text-sm">
                    </div>
                </template>

                <p x-show="erreur" class="text-sm text-red-600" x-text="erreur"></p>
            </div>

            <div class="flex gap-2 mt-6">
                <button @click="fermerPaiement()" class="flex-1 px-4 py-2 border rounded-lg text-sm">Annuler</button>
                <button @click="payer()" :disabled="envoi"
                        class="flex-1 px-4 py-2 bg-emerald-600 text-white rounded-lg text-sm disabled:opacity-50">
                    <span x-show="!envoi">Confirmer</span>
                    <span x-show="envoi">Traitement…</span>
                </button>
            </div>
        </div>
    </div>

    {{-- ═══════════ MODAL PRÉPARATION (IMEI) ═══════════ --}}
    <div x-show="modalPreparation" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50">
        <div class="bg-white rounded-xl shadow-xl w-full max-w-xl p-6 max-h-[90vh] overflow-y-auto"
             @click.outside="fermerPreparation()">
            <h3 class="text-lg font-bold mb-4">Sélection des IMEI</h3>

            <template x-for="l in detail?.lignes ?? []" :key="l.id">
                <div class="mb-4">
                    <div class="flex justify-between text-sm mb-1">
                        <span class="font-medium" x-text="l.produit?.nom"></span>
                        <span class="text-gray-500" x-text="'Besoin : ' + l.quantite"></span>
                    </div>
                    <template x-if="l.produit?.gere_imei">
                        <div class="border rounded-lg max-h-40 overflow-y-auto p-2 space-y-1">
                            <template x-for="i in imeisDisponibles[l.id] ?? []" :key="i.id">
                                <label class="flex items-center gap-2 text-sm">
                                    <input type="checkbox" :value="i.id"
                                           x-model.number="selectionImeis[l.id]"
                                           @change="limiterSelection(l.id, l.quantite)"
                                           class="rounded">
                                    <span x-text="i.numero_imei"></span>
                                </label>
                            </template>
                        </div>
                    </template>
                </div>
            </template>

            <div class="flex gap-2 mt-6">
                <button @click="fermerPreparation()" class="flex-1 px-4 py-2 border rounded-lg text-sm">Annuler</button>
                <button @click="preparer()" :disabled="envoi"
                        class="flex-1 px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm disabled:opacity-50">
                    Valider la préparation
                </button>
            </div>
        </div>
    </div>

    {{-- ═══════════ MODAL LIVRAISON ═══════════ --}}
    <div x-show="modalLivraison" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50">
        <div class="bg-white rounded-xl shadow-xl w-full max-w-md p-6" @click.outside="fermerLivraison()">
            <h3 class="text-lg font-bold mb-4">Confirmer la livraison</h3>
            <p class="text-sm text-gray-500 mb-3">
                Au moins une preuve (photo / PDF) est obligatoire.
            </p>

            <input type="file" multiple accept="image/*,application/pdf"
                   @change="fichiersLivraison = Array.from($event.target.files)"
                   class="block w-full text-sm border rounded-lg p-2">

            <textarea x-model="notesLivraison" placeholder="Notes…" rows="2"
                      class="w-full border-gray-300 rounded-lg text-sm mt-3"></textarea>

            <div class="flex gap-2 mt-6">
                <button @click="fermerLivraison()" class="flex-1 px-4 py-2 border rounded-lg text-sm">Annuler</button>
                <button @click="livrer()" :disabled="envoi || fichiersLivraison.length === 0"
                        class="flex-1 px-4 py-2 bg-emerald-600 text-white rounded-lg text-sm disabled:opacity-50">
                    Confirmer la livraison
                </button>
            </div>
        </div>
    </div>

    {{-- ═══════════ MODAL ANNULATION ═══════════ --}}
    <div x-show="modalAnnulation" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50">
        <div class="bg-white rounded-xl shadow-xl w-full max-w-md p-6" @click.outside="fermerAnnulation()">
            <h3 class="text-lg font-bold mb-4">Annuler l'occurrence</h3>
            <textarea x-model="motifAnnulation" rows="3" placeholder="Motif obligatoire…"
                      class="w-full border-gray-300 rounded-lg text-sm"></textarea>

            <div class="flex gap-2 mt-4">
                <button @click="fermerAnnulation()" class="flex-1 px-4 py-2 border rounded-lg text-sm">Retour</button>
                <button @click="annuler()" :disabled="envoi || !motifAnnulation"
                        class="flex-1 px-4 py-2 bg-red-600 text-white rounded-lg text-sm disabled:opacity-50">
                    Confirmer l'annulation
                </button>
            </div>
        </div>
    </div>

    {{-- Toasts --}}
    <div class="fixed bottom-4 right-4 space-y-2 z-[60]">
        <template x-for="t in toasts" :key="t.id">
            <div class="px-4 py-2 rounded-lg shadow-lg text-sm text-white"
                 :class="t.type === 'error' ? 'bg-red-600' : 'bg-emerald-600'"
                 x-text="t.message"></div>
        </template>
    </div>
</div>
@endsection

@push('scripts')
<script>
function dsaCommandes() {
    return {
        // État liste
        commandes: [],
        chargement: false,
        pagination: { current_page: 1, last_page: 1 },
        filtres: { q: '', statut: '', recurrente: '', du: '', au: '' },
        statuts: ['PLANIFIEE', 'EN_ATTENTE_PAIEMENT', 'ASSIGNEE', 'EN_PREPARATION', 'PRETE', 'EN_LIVRAISON', 'LIVREE', 'ANNULEE'],

        // État détail
        drawer: false,
        detail: null,
        occurrenceCourante: null,

        // Modaux
        modalPaiement: false,
        paiement: { mode_paiement: 'ESPECES', montant: 0, numero_mobile: '' },
        modalPreparation: false,
        imeisDisponibles: {},
        selectionImeis: {},
        modalLivraison: false,
        fichiersLivraison: [],
        notesLivraison: '',
        modalAnnulation: false,
        motifAnnulation: '',

        envoi: false,
        erreur: '',
        toasts: [],

        // ═══════════ API ═══════════
        async charger() {
            this.chargement = true;
            const params = new URLSearchParams();
            Object.entries(this.filtres).forEach(([k, v]) => v && params.append(k, v));
            params.append('page', this.pagination.current_page);

            try {
                const r = await fetch(`/dsa/commandes?${params}`, { headers: { 'Accept': 'application/json' } });
                const j = await r.json();
                this.commandes = j.data ?? [];
                this.pagination = { current_page: j.current_page, last_page: j.last_page };
            } finally {
                this.chargement = false;
            }
        },

        page(n) {
            if (n < 1 || n > this.pagination.last_page) return;
            this.pagination.current_page = n;
            this.charger();
        },

        async ouvrir(id) {
            this.drawer = true;
            this.detail = null;
            const r = await fetch(`/dsa/commandes/${id}`, { headers: { 'Accept': 'application/json' } });
            this.detail = await r.json();
        },

        fermer() { this.drawer = false; this.detail = null; },

        // ═══════════ PAIEMENT ═══════════
        ouvrirPaiement(o) {
            this.occurrenceCourante = o;
            this.paiement = { mode_paiement: 'ESPECES', montant: this.detail.total, numero_mobile: '' };
            this.erreur = '';
            this.modalPaiement = true;
        },
        fermerPaiement() { this.modalPaiement = false; },

        async payer() {
            this.envoi = true; this.erreur = '';
            try {
                const r = await fetch(`/dsa/commandes/${this.detail.id}/paiement`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': window.csrf },
                    body: JSON.stringify({ occurrence_id: this.occurrenceCourante.id, ...this.paiement }),
                });
                const j = await r.json();
                if (!r.ok) throw new Error(j.message || 'Erreur');

                if (j.statut === 'EN_ATTENTE' && j.transaction_id) {
                    this.toast('Paiement Mobile Money en attente. Vérification…', 'info');
                    await this.verifierPaiementMobileMoney();
                } else {
                    this.toast('Paiement confirmé ✓');
                }
                this.fermerPaiement();
                await this.ouvrir(this.detail.id);
            } catch (e) {
                this.erreur = e.message;
            } finally { this.envoi = false; }
        },

        async verifierPaiementMobileMoney() {
            await fetch(`/dsa/commandes/${this.detail.id}/paiement/verifier`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': window.csrf },
                body: JSON.stringify({ occurrence_id: this.occurrenceCourante.id }),
            });
        },

        // ═══════════ PRÉPARATION ═══════════
        async ouvrirPreparation(o) {
            this.occurrenceCourante = o;
            this.imeisDisponibles = {};
            this.selectionImeis = {};
            this.modalPreparation = true;

            for (const ligne of this.detail.lignes) {
                if (!ligne.produit?.gere_imei) continue;
                const r = await fetch(`/dsa/commandes/${this.detail.id}/imeis-disponibles?ligne_id=${ligne.id}`,
                    { headers: { 'Accept': 'application/json' } });
                const j = await r.json();
                this.imeisDisponibles[ligne.id] = j.data?.imeis ?? [];
                this.selectionImeis[ligne.id] = [];
            }
        },
        fermerPreparation() { this.modalPreparation = false; },

        limiterSelection(ligneId, max) {
            if (this.selectionImeis[ligneId].length > max) {
                this.selectionImeis[ligneId] = this.selectionImeis[ligneId].slice(0, max);
                this.toast(`Maximum ${max} IMEI pour cette ligne`, 'error');
            }
        },

        async preparer() {
            this.envoi = true;
            try {
                const r = await fetch(`/dsa/commandes/${this.detail.id}/preparation`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': window.csrf },
                    body: JSON.stringify({
                        occurrence_id: this.occurrenceCourante.id,
                        imeis: this.selectionImeis,
                    }),
                });
                const j = await r.json();
                if (!r.ok) throw new Error(j.message || 'Erreur');
                this.toast('Préparation validée ✓');
                this.fermerPreparation();
                await this.ouvrir(this.detail.id);
            } catch (e) {
                this.toast(e.message, 'error');
            } finally { this.envoi = false; }
        },

        // ═══════════ PRETE / EXPÉDITION / LIVRAISON ═══════════
        async marquerPrete(o) {
            const r = await fetch(`/dsa/commandes/${this.detail.id}/prete`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': window.csrf },
                body: JSON.stringify({ occurrence_id: o.id }),
            });
            if (r.ok) { this.toast('Commande prête ✓'); await this.ouvrir(this.detail.id); }
        },

        async expedier(o) {
            const r = await fetch(`/dsa/commandes/${this.detail.id}/expedition`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': window.csrf },
                body: JSON.stringify({ occurrence_id: o.id }),
            });
            if (r.ok) { this.toast('Occurrence expédiée ✓'); await this.ouvrir(this.detail.id); }
        },

        ouvrirLivraison(o) {
            this.occurrenceCourante = o;
            this.fichiersLivraison = [];
            this.notesLivraison = '';
            this.modalLivraison = true;
        },
        fermerLivraison() { this.modalLivraison = false; },

        async livrer() {
            this.envoi = true;
            try {
                const fd = new FormData();
                fd.append('occurrence_id', this.occurrenceCourante.id);
                fd.append('notes', this.notesLivraison);
                this.fichiersLivraison.forEach(f => fd.append('fichiers[]', f));

                const r = await fetch(`/dsa/commandes/${this.detail.id}/livraison`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': window.csrf },
                    body: fd,
                });
                const j = await r.json();
                if (!r.ok) throw new Error(j.message || 'Erreur');
                this.toast('Livraison confirmée ✓');
                this.fermerLivraison();
                await this.ouvrir(this.detail.id);
            } catch (e) {
                this.toast(e.message, 'error');
            } finally { this.envoi = false; }
        },

        // ═══════════ ANNULATION ═══════════
        ouvrirAnnulation(o) { this.occurrenceCourante = o; this.motifAnnulation = ''; this.modalAnnulation = true; },
        fermerAnnulation() { this.modalAnnulation = false; },

        async annuler() {
            this.envoi = true;
            try {
                const r = await fetch(`/dsa/commandes/${this.detail.id}/annulation`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': window.csrf },
                    body: JSON.stringify({ occurrence_id: this.occurrenceCourante.id, motif: this.motifAnnulation }),
                });
                const j = await r.json();
                if (!r.ok) throw new Error(j.message || 'Erreur');
                this.toast('Occurrence annulée');
                this.fermerAnnulation();
                await this.ouvrir(this.detail.id);
            } catch (e) {
                this.toast(e.message, 'error');
            } finally { this.envoi = false; }
        },

        // ═══════════ UTILS ═══════════
        formaterMontant(v) {
            return new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'USD' }).format(v ?? 0);
        },
        formaterDate(d) {
            return d ? new Date(d).toLocaleDateString('fr-FR') : '—';
        },
        libelleStatut(s) {
            return {
                PLANIFIEE: 'Planifiée', EN_ATTENTE_PAIEMENT: 'En attente paiement',
                ASSIGNEE: 'Assignée', EN_PREPARATION: 'En préparation',
                PRETE: 'Prête', EN_LIVRAISON: 'En livraison',
                LIVREE: 'Livrée', ANNULEE: 'Annulée',
            }[s] ?? s;
        },
        couleurStatut(s) {
            return {
                PLANIFIEE: 'bg-gray-100 text-gray-700',
                EN_ATTENTE_PAIEMENT: 'bg-amber-100 text-amber-700',
                ASSIGNEE: 'bg-blue-100 text-blue-700',
                EN_PREPARATION: 'bg-indigo-100 text-indigo-700',
                PRETE: 'bg-purple-100 text-purple-700',
                EN_LIVRAISON: 'bg-cyan-100 text-cyan-700',
                LIVREE: 'bg-emerald-100 text-emerald-700',
                ANNULEE: 'bg-red-100 text-red-700',
            }[s] ?? 'bg-gray-100 text-gray-700';
        },
        toast(message, type = 'success') {
            const id = Date.now() + Math.random();
            this.toasts.push({ id, message, type });
            setTimeout(() => { this.toasts = this.toasts.filter(t => t.id !== id); }, 4000);
        },
    };
}
</script>
@endpush