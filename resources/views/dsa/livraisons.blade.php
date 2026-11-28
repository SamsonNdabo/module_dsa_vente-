@extends('layouts.app')

@section('title', 'Livraisons DSA')

@section('content')
<div x-data="dsaLivraisons()" x-init="charger()" class="p-6 max-w-7xl mx-auto">

    <div class="flex items-center justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Livraisons DSA</h1>
            <p class="text-sm text-gray-500 mt-1">Preuves de remise (photo / PDF) obligatoires.</p>
        </div>
    </div>

    {{-- Filtres --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 mb-4 flex flex-wrap gap-3">
        <input type="text" x-model.debounce.400ms="filtres.q" @input="charger()"
               placeholder="Référence ou destinataire…"
               class="border-gray-300 rounded-lg text-sm flex-1 min-w-[200px]">

        <select x-model="filtres.statut" @change="charger()" class="border-gray-300 rounded-lg text-sm">
            <option value="EN_ATTENTE">En attente</option>
            <option value="LIVREE">Livrées</option>
            <option value="TOUS">Toutes</option>
        </select>
    </div>

    {{-- Table --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                <tr>
                    <th class="px-4 py-3 text-left font-medium text-gray-500">Référence</th>
                    <th class="px-4 py-3 text-left font-medium text-gray-500">Destinataire</th>
                    <th class="px-4 py-3 text-left font-medium text-gray-500">Commande</th>
                    <th class="px-4 py-3 text-left font-medium text-gray-500">Mode</th>
                    <th class="px-4 py-3 text-left font-medium text-gray-500">Statut</th>
                    <th class="px-4 py-3 text-left font-medium text-gray-500">Date estimée</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                <template x-if="chargement">
                    <tr><td colspan="7" class="px-4 py-10 text-center text-gray-400">Chargement…</td></tr>
                </template>
                <template x-if="!chargement && livraisons.length === 0">
                    <tr><td colspan="7" class="px-4 py-10 text-center text-gray-400">Aucune livraison.</td></tr>
                </template>
                <template x-for="l in livraisons" :key="l.id">
                    <tr class="hover:bg-gray-50">
                        <td class="px-4 py-3 font-mono text-xs" x-text="l.reference"></td>
                        <td class="px-4 py-3">
                            <div class="font-medium" x-text="l.nom_destinataire || l.client?.nom_complet"></div>
                            <div class="text-xs text-gray-500" x-text="l.telephone_destinataire || l.client?.telephone"></div>
                        </td>
                        <td class="px-4 py-3 text-xs text-gray-600">
                            <span x-text="l.occurrence_id ? 'Occurrence #' + l.occurrence_id : '—'"></span>
                        </td>
                        <td class="px-4 py-3 text-xs" x-text="l.mode_livraison || '—'"></td>
                        <td class="px-4 py-3">
                            <span class="inline-flex px-2 py-1 rounded-full text-xs font-medium"
                                  :class="l.statut === 'LIVREE' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'"
                                  x-text="l.statut"></span>
                        </td>
                        <td class="px-4 py-3 text-gray-500 text-xs" x-text="formaterDate(l.date_livraison_estimee)"></td>
                        <td class="px-4 py-3 text-right space-x-2">
                            <button @click="voir(l)" class="text-indigo-600 text-xs hover:underline">Détails</button>
                            <template x-if="l.statut !== 'LIVREE'">
                                <button @click="ouvrirLivraison(l)"
                                        class="px-3 py-1 bg-emerald-600 text-white text-xs rounded">
                                    Livrer
                                </button>
                            </template>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>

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

    {{-- ═══════════ DRAWER DÉTAIL LIVRAISON ═══════════ --}}
    <div x-show="drawer" x-transition.opacity class="fixed inset-0 bg-black/40 z-40" @click="fermer()" x-cloak></div>
    <div x-show="drawer" x-transition:enter="transition transform duration-300"
         x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
         class="fixed top-0 right-0 bottom-0 w-full max-w-lg bg-white shadow-2xl z-50 overflow-y-auto" x-cloak>

        <template x-if="detail">
            <div>
                <div class="sticky top-0 bg-white border-b px-6 py-4 flex items-center justify-between z-10">
                    <div>
                        <h2 class="text-lg font-bold" x-text="detail.reference"></h2>
                        <p class="text-xs text-gray-500" x-text="detail.nom_destinataire"></p>
                    </div>
                    <button @click="fermer()" class="text-gray-400 hover:text-gray-600">✕</button>
                </div>

                <div class="p-6 space-y-4 text-sm">
                    <div class="grid grid-cols-2 gap-3">
                        <div class="bg-gray-50 rounded-lg p-3">
                            <div class="text-xs text-gray-500">Mode</div>
                            <div class="font-medium" x-text="detail.mode_livraison || '—'"></div>
                        </div>
                        <div class="bg-gray-50 rounded-lg p-3">
                            <div class="text-xs text-gray-500">Statut</div>
                            <div class="font-medium" x-text="detail.statut"></div>
                        </div>
                        <div class="bg-gray-50 rounded-lg p-3 col-span-2">
                            <div class="text-xs text-gray-500">Adresse</div>
                            <div class="font-medium" x-text="detail.adresse_livraison?.adresse || 'Non spécifiée'"></div>
                        </div>
                    </div>

                    {{-- Preuves existantes --}}
                    <template x-if="detail.preuves && detail.preuves.length > 0">
                        <div>
                            <h3 class="font-semibold text-sm mb-2">Preuves de livraison</h3>
                            <div class="space-y-2">
                                <template x-for="(p, idx) in detail.preuves" :key="idx">
                                    <div class="flex items-center justify-between border rounded-lg p-2">
                                        <span class="text-xs" x-text="p.nom_original"></span>
                                        <a :href="`/dsa/livraisons/${detail.id}/preuves/${idx}`"
                                           class="text-indigo-600 text-xs hover:underline"
                                           target="_blank">Télécharger</a>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>

                    {{-- Historique --}}
                    <template x-if="detail.historique && detail.historique.length > 0">
                        <div>
                            <h3 class="font-semibold text-sm mb-2">Historique</h3>
                            <div class="space-y-1 text-xs">
                                <template x-for="(h, i) in detail.historique" :key="i">
                                    <div class="flex gap-2 text-gray-600">
                                        <span class="font-mono" x-text="h.date || h.at"></span>
                                        <span x-text="h.statut || h.vers"></span>
                                        <span class="text-gray-400" x-text="h.message || h.motif"></span>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </template>
    </div>

    {{-- ═══════════ MODAL LIVRAISON ═══════════ --}}
    <div x-show="modalLivraison" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50">
        <div class="bg-white rounded-xl shadow-xl w-full max-w-md p-6" @click.outside="fermerLivraison()">
            <h3 class="text-lg font-bold mb-4">Confirmer la livraison</h3>
            <p class="text-sm text-gray-500 mb-3">Au moins une preuve (photo / PDF) est obligatoire.</p>

            <input type="file" multiple accept="image/*,application/pdf"
                   @change="fichiers = Array.from($event.target.files)"
                   class="block w-full text-sm border rounded-lg p-2">

            <textarea x-model="notes" rows="2" placeholder="Notes…"
                      class="w-full border-gray-300 rounded-lg text-sm mt-3"></textarea>

            <div class="flex gap-2 mt-6">
                <button @click="fermerLivraison()" class="flex-1 px-4 py-2 border rounded-lg text-sm">Annuler</button>
                <button @click="livrer()" :disabled="envoi || fichiers.length === 0"
                        class="flex-1 px-4 py-2 bg-emerald-600 text-white rounded-lg text-sm disabled:opacity-50">
                    <span x-show="!envoi">Confirmer</span>
                    <span x-show="envoi">Envoi…</span>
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
function dsaLivraisons() {
    return {
        livraisons: [],
        chargement: false,
        pagination: { current_page: 1, last_page: 1 },
        filtres: { q: '', statut: 'EN_ATTENTE' },

        drawer: false,
        detail: null,

        modalLivraison: false,
        livraisonCourante: null,
        fichiers: [],
        notes: '',

        envoi: false,
        toasts: [],

        async charger() {
            this.chargement = true;
            const params = new URLSearchParams();
            Object.entries(this.filtres).forEach(([k, v]) => v && params.append(k, v));
            params.append('page', this.pagination.current_page);

            try {
                const r = await fetch(`/dsa/livraisons?${params}`, { headers: { 'Accept': 'application/json' } });
                const j = await r.json();
                this.livraisons = j.data ?? [];
                this.pagination = { current_page: j.current_page, last_page: j.last_page };
            } finally { this.chargement = false; }
        },

        page(n) {
            if (n < 1 || n > this.pagination.last_page) return;
            this.pagination.current_page = n;
            this.charger();
        },

        async voir(l) {
            this.drawer = true;
            this.detail = null;
            const r = await fetch(`/dsa/livraisons/${l.id}`, { headers: { 'Accept': 'application/json' } });
            this.detail = await r.json();
        },
        fermer() { this.drawer = false; this.detail = null; },

        ouvrirLivraison(l) {
            this.livraisonCourante = l;
            this.fichiers = [];
            this.notes = '';
            this.modalLivraison = true;
        },
        fermerLivraison() { this.modalLivraison = false; },

        async livrer() {
            this.envoi = true;
            try {
                const fd = new FormData();
                this.fichiers.forEach(f => fd.append('fichiers[]', f));
                fd.append('notes', this.notes);

                const r = await fetch(`/dsa/livraisons/${this.livraisonCourante.id}/livrer`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': window.csrf },
                    body: fd,
                });
                const j = await r.json();
                if (!r.ok) throw new Error(j.message || 'Erreur');
                this.toast('Livraison confirmée ✓');
                this.fermerLivraison();
                await this.charger();
            } catch (e) {
                this.toast(e.message, 'error');
            } finally { this.envoi = false; }
        },

        formaterDate(d) { return d ? new Date(d).toLocaleDateString('fr-FR') : '—'; },
        toast(message, type = 'success') {
            const id = Date.now() + Math.random();
            this.toasts.push({ id, message, type });
            setTimeout(() => { this.toasts = this.toasts.filter(t => t.id !== id); }, 4000);
        },
    };
}
</script>
@endpush