<div class="text-center py-8">
    <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-emerald-100 mb-4">
        <i class="fas fa-check-circle text-3xl text-emerald-600"></i>
    </div>

    <h2 class="text-2xl font-bold text-gray-900 mb-2">Dossier enregistré</h2>

    <p class="text-gray-500 mb-6" x-show="!resultat?.kyc_requis">
        Le client et la souscription ont été créés avec succès.
    </p>
    <p class="text-gray-500 mb-6" x-show="resultat?.kyc_requis">
        Le dossier KYC a été soumis. Il sera examiné par un superviseur.
        Vous recevrez une notification une fois validé.
    </p>

    <template x-if="resultat">
        <div class="max-w-md mx-auto text-left p-4 rounded-lg bg-gray-50 border border-gray-200 space-y-2 text-sm mb-6">
            <template x-if="resultat?.facture_ref">
                <div class="flex justify-between">
                    <span class="text-gray-500">Facture</span>
                    <span class="font-medium" x-text="resultat.facture_ref"></span>
                </div>
            </template>
            <template x-if="resultat?.numero_compte">
                <div class="flex justify-between">
                    <span class="text-gray-500">N° compte</span>
                    <span class="font-medium" x-text="resultat.numero_compte"></span>
                </div>
            </template>
            <template x-if="resultat?.demande_ref">
                <div class="flex justify-between">
                    <span class="text-gray-500">Dossier KYC</span>
                    <span class="font-medium" x-text="resultat.demande_ref"></span>
                </div>
            </template>
        </div>
    </template>

    <div class="flex justify-center gap-3">
        <button type="button" @click="resetWizard()"
                class="px-5 py-2.5 rounded-lg border border-gray-300 text-gray-700 hover:bg-gray-50 transition">
            <i class="fas fa-plus"></i> Nouveau client
        </button>
        <a href="{{ url('/souscriptions/suivi') }}"
           class="px-5 py-2.5 rounded-lg bg-indigo-600 text-white hover:bg-indigo-700 transition">
            Voir le suivi
        </a>
    </div>
</div>