<div>
    <div class="mb-6">
        <h2 class="text-xl font-bold text-gray-900">Consentements</h2>
        <p class="text-sm text-gray-500 mt-1">
            Le consentement du client est obligatoire avant toute souscription.
        </p>
    </div>

    <template x-if="error">
        <div class="mb-4 p-3 rounded-lg bg-red-50 border border-red-200 text-sm text-red-700"
             x-text="error"></div>
    </template>

    <div class="space-y-3">
        {{-- Consentement KYC_DATA --}}
        <label class="flex items-start gap-3 p-4 rounded-lg border border-gray-200 hover:bg-gray-50 cursor-pointer">
            <input type="checkbox" x-model="consents.kyc_data"
                   class="mt-1 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
            <div class="text-sm">
                <p class="font-medium text-gray-900">
                    Traitement des données KYC <span class="text-red-500">*</span>
                </p>
                <p class="text-gray-500 mt-1">
                    J'accepte que mes données personnelles soient traitées dans le cadre de
                    la vérification d'identité (KYC) conformément à la politique de confidentialité.
                </p>
            </div>
        </label>

        {{-- Consentement PARTAGE_PARTENAIRE --}}
        <label class="flex items-start gap-3 p-4 rounded-lg border border-gray-200 hover:bg-gray-50 cursor-pointer">
            <input type="checkbox" x-model="consents.partage"
                   class="mt-1 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
            <div class="text-sm">
                <p class="font-medium text-gray-900">Partage avec le partenaire</p>
                <p class="text-gray-500 mt-1">
                    J'accepte que mes données soient partagées avec le partenaire commercial
                    pour la souscription de produits partenaires.
                    <span class="text-gray-400">(Obligatoire pour les produits partenaires)</span>
                </p>
            </div>
        </label>
    </div>

    <div class="mt-6 flex justify-between">
        <button type="button" @click="step = 1"
                class="px-4 py-2.5 rounded-lg border border-gray-300 text-gray-700 hover:bg-gray-50 transition">
            ← Retour
        </button>
        <button type="button" @click="submitConsent()" :disabled="loading || !consents.kyc_data"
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