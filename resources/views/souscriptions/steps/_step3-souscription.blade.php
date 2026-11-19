<div>
    <div class="mb-6">
        <h2 class="text-xl font-bold text-gray-900">Souscription</h2>
        <p class="text-sm text-gray-500 mt-1">Sélectionnez les produits (stock ou épargne).</p>
    </div>

    <template x-if="error">
        <div class="mb-4 p-3 rounded-lg bg-red-50 border border-red-200 text-sm text-red-700"
             x-text="error"></div>
    </template>

    {{-- Onglets Stock / Épargne --}}
    <div class="flex gap-2 mb-4 border-b border-gray-200">
        <button type="button" @click="setTab('STOCK')"
                class="px-4 py-2 text-sm font-medium border-b-2 -mb-px transition"
                :class="tab === 'STOCK'
                    ? 'border-indigo-600 text-indigo-600'
                    : 'border-transparent text-gray-500 hover:text-gray-700'">
            <i class="fas fa-box-open mr-1"></i> Produits stock
            <span class="ml-1 text-xs px-1.5 py-0.5 rounded-full bg-gray-100"
                  x-text="produitsStock.length"></span>
        </button>
        <button type="button" @click="setTab('EPARGNE')"
                class="px-4 py-2 text-sm font-medium border-b-2 -mb-px transition"
                :class="tab === 'EPARGNE'
                    ? 'border-indigo-600 text-indigo-600'
                    : 'border-transparent text-gray-500 hover:text-gray-700'">
            <i class="fas fa-piggy-bank mr-1"></i> Produits épargne
            <span class="ml-1 text-xs px-1.5 py-0.5 rounded-full bg-gray-100"
                  x-text="produitsEpargne.length"></span>
        </button>
    </div>

    {{-- Panier --}}
    <div class="space-y-3 min-h-[100px] mb-6">
        <template x-if="items.length === 0">
            <p class="text-center text-sm text-gray-400 py-8">
                Aucun produit sélectionné. Cliquez sur un produit ci-dessous.
            </p>
        </template>

        <template x-for="(item, i) in items" :key="i">
            <div class="flex items-center gap-3 p-3 rounded-lg border border-gray-200 bg-gray-50">
                <div class="w-10 h-10 rounded-lg bg-white border border-gray-200 flex items-center justify-center shrink-0">
                    <i class="fas"
                       :class="item.type_produit === 'STOCK'
                           ? 'fa-box-open text-indigo-600'
                           : 'fa-piggy-bank text-emerald-600'"></i>
                </div>

                <div class="flex-1 min-w-0">
                    <p class="text-sm font-medium text-gray-900 truncate"
                       x-text="getProduit(item).nom"></p>
                    <p class="text-xs text-gray-500" x-text="getProduit(item).code"></p>
                </div>

                <div class="text-right shrink-0">
                    <template x-if="item.type_produit === 'STOCK'">
                        <div>
                            <p class="text-sm font-semibold text-gray-900"
                               x-text="formatMoney(getProduit(item).prix_vente_ttc, getProduit(item).devise)"></p>
                            <p class="text-xs text-gray-500"
                               x-text="`Stock: ${getProduit(item).stock_disponible}`"></p>
                        </div>
                    </template>
                    <template x-if="item.type_produit === 'EPARGNE'">
                        <div>
                            <p class="text-sm font-semibold text-gray-900"
                               x-text="formatMoney(getProduit(item).solde_minimum, getProduit(item).devise)"></p>
                            <p class="text-xs text-gray-500">Solde min.</p>
                        </div>
                    </template>
                </div>

                <div class="w-24 shrink-0">
                    <template x-if="item.type_produit === 'STOCK'">
                        <input type="number" min="1" x-model.number="item.quantite"
                               class="w-full rounded-lg border-gray-300 text-sm text-center">
                    </template>
                    <template x-if="item.type_produit === 'EPARGNE'">
                        <input type="number" min="0" step="0.01" x-model.number="item.montant_initial"
                               placeholder="0.00"
                               class="w-full rounded-lg border-gray-300 text-sm text-center">
                    </template>
                </div>

                <button type="button" @click="items.splice(i, 1)"
                        class="p-2 text-red-600 hover:bg-red-50 rounded shrink-0">
                    <i class="fas fa-trash"></i>
                </button>
            </div>
        </template>
    </div>

    {{-- Catalogue --}}
    <p class="text-xs uppercase tracking-wide text-gray-500 font-semibold mb-2">
        Cliquez pour ajouter un produit
    </p>

    <template x-if="tab === 'STOCK'">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
            <template x-for="p in produitsStock" :key="p.id">
                <button type="button" @click="addStock(p)"
                        :disabled="p.stock_disponible <= 0"
                        class="text-left p-3 rounded-lg border transition
                               hover:border-indigo-400 hover:shadow-sm
                               disabled:opacity-50 disabled:cursor-not-allowed"
                        :class="isInCart('STOCK', p.id)
                            ? 'border-indigo-500 bg-indigo-50'
                            : 'border-gray-200 bg-white'">
                    <div class="flex items-start gap-2">
                        <div class="w-12 h-12 rounded-lg bg-gray-100 overflow-hidden shrink-0">
                            <template x-if="p.image_url">
                                <img :src="p.image_url" :alt="p.nom" class="w-full h-full object-cover">
                            </template>
                            <template x-if="!p.image_url">
                                <div class="w-full h-full flex items-center justify-center text-gray-400">
                                    <i class="fas fa-box"></i>
                                </div>
                            </template>
                        </div>
                        <div class="flex-1 min-w-0">
                            <p class="text-sm font-medium text-gray-900 truncate" x-text="p.nom"></p>
                            <p class="text-xs text-gray-500 truncate" x-text="p.code"></p>
                        </div>
                    </div>
                    <div class="mt-2 flex justify-between items-center">
                        <span class="text-sm font-bold text-gray-900"
                              x-text="formatMoney(p.prix_vente_ttc, p.devise)"></span>
                        <span class="text-xs px-2 py-0.5 rounded-full"
                              :class="p.stock_disponible > 0
                                  ? 'bg-emerald-100 text-emerald-700'
                                  : 'bg-red-100 text-red-700'"
                              x-text="p.stock_disponible > 0 ? `Stock: ${p.stock_disponible}` : 'Rupture'">
                        </span>
                    </div>
                </button>
            </template>
        </div>
    </template>

    <template x-if="tab === 'EPARGNE'">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
            <template x-for="p in produitsEpargne" :key="p.id">
                <button type="button" @click="addEpargne(p)"
                        class="text-left p-3 rounded-lg border transition
                               hover:border-emerald-400 hover:shadow-sm"
                        :class="isInCart('EPARGNE', p.id)
                            ? 'border-emerald-500 bg-emerald-50'
                            : 'border-gray-200 bg-white'">
                    <div class="flex items-start gap-2">
                        <div class="w-12 h-12 rounded-lg bg-emerald-100 shrink-0 flex items-center justify-center">
                            <i class="fas fa-piggy-bank text-emerald-600"></i>
                        </div>
                        <div class="flex-1 min-w-0">
                            <p class="text-sm font-medium text-gray-900 truncate" x-text="p.nom"></p>
                            <p class="text-xs text-gray-500 truncate" x-text="p.code"></p>
                        </div>
                    </div>
                    <div class="mt-2 flex justify-between items-center">
                        <span class="text-xs text-gray-600">
                            Min: <span class="font-bold"
                                       x-text="formatMoney(p.solde_minimum, p.devise)"></span>
                        </span>
                        <span class="text-xs px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700"
                              x-text="`Com. ${p.commission_dsa_pct}%`"></span>
                    </div>
                </button>
            </template>
        </div>
    </template>

    {{-- Total + actions --}}
    <div class="mt-6 pt-4 border-t border-gray-200">
        <div class="flex justify-between items-center mb-4">
            <div>
                <p class="text-sm text-gray-500">Total produits stock</p>
                <p class="text-xl font-bold text-gray-900"
                   x-text="formatMoney(totalStock(), 'USD')"></p>
            </div>
            <div class="text-right">
                <p class="text-sm text-gray-500">Épargne</p>
                <p class="text-xl font-bold text-emerald-600"
                   x-text="`${items.filter(i => i.type_produit === 'EPARGNE').length} produit(s)`"></p>
            </div>
        </div>

        <div class="flex justify-between">
            <button type="button" @click="step = 2"
                    class="px-4 py-2.5 rounded-lg border border-gray-300 text-gray-700 hover:bg-gray-50 transition">
                ← Retour
            </button>
            <button type="button" @click="submitSouscription()" :disabled="loading || items.length === 0"
                    class="inline-flex items-center gap-2 px-6 py-2.5 rounded-lg bg-indigo-600 text-white font-medium
                           hover:bg-indigo-700 disabled:opacity-50 disabled:cursor-not-allowed transition">
                <svg x-show="loading" class="animate-spin h-4 w-4" viewBox="0 0 24 24" fill="none" x-cloak>
                    <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" class="opacity-25"/>
                    <path d="M4 12a8 8 0 018-8" stroke="currentColor" stroke-width="4"/>
                </svg>
                <span x-text="loading ? 'Traitement…' : 'Souscrire →'"></span>
            </button>
        </div>
    </div>
</div>