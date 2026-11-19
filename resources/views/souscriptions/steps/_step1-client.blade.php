<div>
    <div class="mb-6">
        <h2 class="text-xl font-bold text-gray-900">Créer le client</h2>
        <p class="text-sm text-gray-500 mt-1">
            Renseignez l'identité du client avant toute souscription.
        </p>
    </div>

    <template x-if="error">
        <div class="mb-4 p-3 rounded-lg bg-red-50 border border-red-200 text-sm text-red-700"
             x-text="error"></div>
    </template>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">

        {{-- Nom complet --}}
        <div class="md:col-span-2">
            <label class="block text-sm font-medium text-gray-700 mb-1">
                Nom complet <span class="text-red-500">*</span>
            </label>
            <input type="text" x-model="client.nom_complet"
                   class="w-full rounded-lg border-gray-300 focus:ring-indigo-500 focus:border-indigo-500">
            <template x-if="errors.nom_complet">
                <p class="text-xs text-red-600 mt-1" x-text="errors.nom_complet"></p>
            </template>
        </div>

        {{-- Téléphone --}}
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">
                Téléphone <span class="text-red-500">*</span>
            </label>
            <input type="tel" x-model="client.telephone" placeholder="+243..."
                   class="w-full rounded-lg border-gray-300 focus:ring-indigo-500 focus:border-indigo-500">
            <template x-if="errors.telephone">
                <p class="text-xs text-red-600 mt-1" x-text="errors.telephone"></p>
            </template>
        </div>

        {{-- Email --}}
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Email</label>
            <input type="email" x-model="client.email"
                   class="w-full rounded-lg border-gray-300 focus:ring-indigo-500 focus:border-indigo-500">
        </div>

        {{-- Sexe --}}
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Sexe</label>
            <select x-model="client.sexe"
                    class="w-full rounded-lg border-gray-300 focus:ring-indigo-500 focus:border-indigo-500">
                <option value="">—</option>
                <option value="M">Masculin</option>
                <option value="F">Féminin</option>
            </select>
        </div>

        {{-- Date de naissance --}}
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Date de naissance</label>
            <input type="date" x-model="client.date_naissance"
                   class="w-full rounded-lg border-gray-300 focus:ring-indigo-500 focus:border-indigo-500">
        </div>

        {{-- Adresse --}}
        <div class="md:col-span-2">
            <label class="block text-sm font-medium text-gray-700 mb-1">
                Adresse <span class="text-red-500">*</span>
            </label>
            <input type="text" x-model="client.adresse"
                   class="w-full rounded-lg border-gray-300 focus:ring-indigo-500 focus:border-indigo-500">
            <template x-if="errors.adresse">
                <p class="text-xs text-red-600 mt-1" x-text="errors.adresse"></p>
            </template>
        </div>

        {{-- Profession --}}
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Profession</label>
            <input type="text" x-model="client.profession"
                   class="w-full rounded-lg border-gray-300 focus:ring-indigo-500 focus:border-indigo-500">
        </div>

        {{-- Activité économique --}}
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Activité économique</label>
            <input type="text" x-model="client.activite_economique"
                   class="w-full rounded-lg border-gray-300 focus:ring-indigo-500 focus:border-indigo-500">
        </div>

        {{-- Pièce d'identité --}}
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Type de pièce</label>
            <select x-model="client.piece_identite_type"
                    class="w-full rounded-lg border-gray-300 focus:ring-indigo-500 focus:border-indigo-500">
                <option value="">—</option>
                <option value="CNI">Carte nationale d'identité</option>
                <option value="PASSEPORT">Passeport</option>
                <option value="CARTE_ELECTEUR">Carte d'électeur</option>
                <option value="PERMIS">Permis de conduire</option>
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">N° de pièce</label>
            <input type="text" x-model="client.piece_identite_numero"
                   class="w-full rounded-lg border-gray-300 focus:ring-indigo-500 focus:border-indigo-500">
        </div>
    </div>

    <div class="mt-6 flex justify-end">
        <button type="button" @click="submitClient()" :disabled="loading"
                class="inline-flex items-center gap-2 px-6 py-2.5 rounded-lg bg-indigo-600 text-white font-medium
                       hover:bg-indigo-700 disabled:opacity-50 disabled:cursor-not-allowed transition">
            <svg x-show="loading" class="animate-spin h-4 w-4" viewBox="0 0 24 24" fill="none" x-cloak>
                <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" class="opacity-25"/>
                <path d="M4 12a8 8 0 018-8" stroke="currentColor" stroke-width="4"/>
            </svg>
            <span x-text="loading ? 'Enregistrement…' : 'Suivant →'"></span>
        </button>
    </div>
</div>