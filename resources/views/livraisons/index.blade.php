@extends('layouts.app')
@section('title', 'Livraisons DSA')
@section('page_title', 'Livraisons DSA')

@section('content')
<div class="space-y-5">

    {{-- Stats --}}
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white rounded-xl shadow-sm border-l-4 border-amber-500 p-4">
            <div class="text-xs text-gray-500 uppercase font-semibold">En attente</div>
            <div id="stat-attente" class="text-2xl font-bold text-gray-900">—</div>
        </div>
        <div class="bg-white rounded-xl shadow-sm border-l-4 border-emerald-500 p-4">
            <div class="text-xs text-gray-500 uppercase font-semibold">Livrées</div>
            <div id="stat-livrees" class="text-2xl font-bold text-gray-900">—</div>
        </div>
        <div class="bg-white rounded-xl shadow-sm border-l-4 border-red-500 p-4">
            <div class="text-xs text-gray-500 uppercase font-semibold">Échecs</div>
            <div id="stat-echecs" class="text-2xl font-bold text-gray-900">—</div>
        </div>
    </div>

    {{-- Filtres --}}
    <div class="bg-white rounded-xl shadow-sm p-4">
        <div class="flex flex-wrap items-center gap-3">
            <div class="relative flex-1 min-w-[200px]">
                <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm"></i>
                <input type="text" id="search-input" placeholder="Rechercher (référence, destinataire)..."
                       class="w-full pl-10 pr-4 py-2 text-sm border border-gray-200 rounded-lg focus:outline-none focus:border-indigo-500">
            </div>
            <select id="filtre-statut" class="px-3 py-2 text-sm border border-gray-200 rounded-lg">
                <option value="EN_ATTENTE">En attente</option>
                <option value="LIVREE">Livrées</option>
                <option value="ECHEC">Échecs</option>
                <option value="">Toutes</option>
            </select>
            <button id="btn-refresh" class="px-3 py-2 text-sm bg-gray-100 rounded-lg hover:bg-gray-200">
                <i class="fas fa-sync-alt"></i>
            </button>
        </div>
    </div>

    {{-- Table --}}
    <div class="bg-white rounded-xl shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 border-b border-gray-200">
                    <tr class="text-left text-xs uppercase tracking-wider text-gray-600 font-bold">
                        <th class="px-4 py-3">Référence</th>
                        <th class="px-4 py-3">Client</th>
                        <th class="px-4 py-3">Téléphone</th>
                        <th class="px-4 py-3">Adresse</th>
                        <th class="px-4 py-3">Statut</th>
                        <th class="px-4 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="table-body" class="divide-y divide-gray-100">
                    <tr><td colspan="6" class="p-10 text-center text-gray-400">
                        <i class="fas fa-spinner fa-spin text-2xl"></i>
                    </td></tr>
                </tbody>
            </table>
        </div>
        <div id="pagination" class="p-4 border-t border-gray-100"></div>
    </div>
</div>

{{-- MODAL Livrer --}}
<div id="livrer-modal" class="hidden fixed inset-0 z-[9999] bg-black/50 flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-xl shadow-2xl max-w-lg w-full my-8">

        <div class="flex items-center justify-between p-5 border-b border-gray-100">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-lg bg-emerald-100 text-emerald-600 flex items-center justify-center">
                    <i class="fas fa-truck"></i>
                </div>
                <div>
                    <h3 class="text-lg font-bold text-gray-900">Marquer comme livrée</h3>
                    <p id="livrer-ref" class="text-xs text-gray-500 font-mono"></p>
                </div>
            </div>
            <button type="button" data-close="livrer-modal"
                    class="text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-lg w-9 h-9 flex items-center justify-center">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <form id="livrer-form" class="p-5 space-y-4" enctype="multipart/form-data">
            <input type="hidden" id="livrer-id">

            <div class="p-3 bg-gray-50 rounded-lg text-sm">
                <div class="text-xs text-gray-500 uppercase font-semibold">Destinataire</div>
                <div id="livrer-client" class="font-medium text-gray-900 mt-1">—</div>
                <div id="livrer-tel" class="text-xs text-gray-500"></div>
            </div>

            <div>
                <label class="block text-sm font-semibold text-gray-700 mb-1">
                    📷 Preuve(s) de livraison *
                </label>
                <input type="file" id="livrer-fichiers" required multiple
                       accept="image/*,application/pdf"
                       class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg">
                <p class="text-xs text-gray-500 mt-1">Une ou plusieurs photos / PDF. Max 10 Mo chacun.</p>
            </div>

            <div>
                <label class="block text-sm font-semibold text-gray-700 mb-1">Notes</label>
                <textarea id="livrer-notes" rows="2" maxlength="1000"
                          class="w-full px-3 py-2 text-sm border border-gray-200 rounded-lg"></textarea>
            </div>

            <div class="p-3 bg-amber-50 border border-amber-200 rounded-lg text-xs text-amber-800">
                <i class="fas fa-info-circle mr-1"></i>
                La confirmation va <b>sortir le stock</b> et créer les <b>écritures comptables</b> nécessaires
                (uniquement pour les produits non partenaires).
            </div>
        </form>

        <div class="flex justify-end gap-2 p-5 border-t border-gray-100">
            <button type="button" data-close="livrer-modal"
                    class="px-4 py-2 text-sm text-gray-700 bg-gray-100 rounded-lg hover:bg-gray-200">
                Annuler
            </button>
            <button type="submit" form="livrer-form" id="btn-livrer"
                    class="px-4 py-2 text-sm font-semibold text-white bg-emerald-600 rounded-lg hover:bg-emerald-700">
                <span class="spinner hidden inline-block w-4 h-4 border-2 border-white/40 border-t-white rounded-full animate-spin mr-1"></span>
                Confirmer la livraison
            </button>
        </div>
    </div>
</div>

{{-- MODAL Voir (preuves) --}}
<div id="voir-modal" class="hidden fixed inset-0 z-[9999] bg-black/50 flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-xl shadow-2xl max-w-2xl w-full my-8">
        <div class="flex items-center justify-between p-5 border-b border-gray-100">
            <div>
                <h3 class="text-lg font-bold text-gray-900">Preuves de livraison</h3>
                <p id="voir-ref" class="text-xs text-gray-500 font-mono"></p>
            </div>
            <button type="button" data-close="voir-modal"
                    class="text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-lg w-9 h-9 flex items-center justify-center">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div id="voir-body" class="p-5 space-y-3"></div>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('js/livraisons_dsa.js') }}?v={{ time() }}"></script>
@endpush