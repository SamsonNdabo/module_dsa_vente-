<div>
    <div class="mb-6">
        <h2 class="text-xl font-bold text-gray-900">Dossier KYC</h2>
        <p class="text-sm text-gray-500 mt-1">
            Uploadez les pièces justificatives et signez le dossier.
        </p>
    </div>

    <template x-if="error">
        <div class="mb-4 p-3 rounded-lg bg-red-50 border border-red-200 text-sm text-red-700"
             x-text="error"></div>
    </template>

    {{-- Pièces uploadées --}}
    <ul class="space-y-2 mb-6">
        <template x-for="(p, i) in pieces" :key="i">
            <li class="flex items-center justify-between p-3 rounded-lg bg-gray-50 border border-gray-200 text-sm">
                <div>
                    <p class="font-medium text-gray-900" x-text="p.type_document"></p>
                    <p class="text-xs text-gray-500" x-text="p.numero ? 'N° ' + p.numero : ''"></p>
                </div>
                <span class="px-2 py-0.5 rounded-full text-xs font-medium"
                      :class="p.statut === 'VALIDE' ? 'bg-emerald-100 text-emerald-700' :
                              p.statut === 'REJETE' ? 'bg-red-100 text-red-700' :
                              'bg-amber-100 text-amber-700'"
                      x-text="p.statut"></span>
            </li>
        </template>
    </ul>

    {{-- Ajouter une pièce --}}
    <div class="p-4 rounded-lg border-2 border-dashed border-gray-300 mb-6">
        <h3 class="text-sm font-semibold text-gray-700 mb-3">Ajouter une pièce</h3>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3 mb-3">
            <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Type de document</label>
                <select x-model="nouvellePiece.type_document"
                        class="w-full rounded-lg border-gray-300 text-sm">
                    <option value="">—</option>
                    <option value="CARTE_IDENTITE">Carte d'identité</option>
                    <option value="PASSEPORT">Passeport</option>
                    <option value="CARTE_ELECTEUR">Carte d'électeur</option>
                    <option value="PERMIS">Permis</option>
                    <option value="JUSTIFICATIF_DOMICILE">Justificatif de domicile</option>
                    <option value="JUSTIFICATIF_REVENUS">Justificatif de revenus</option>
                    <option value="PHOTO_CLIENT">Photo du client</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Numéro (optionnel)</label>
                <input type="text" x-model="nouvellePiece.numero"
                       class="w-full rounded-lg border-gray-300 text-sm">
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Expiration</label>
                <input type="date" x-model="nouvellePiece.date_expiration"
                       class="w-full rounded-lg border-gray-300 text-sm">
            </div>
        </div>
        <input type="file" @change="onFileSelected($event)" accept=".jpg,.jpeg,.png,.pdf,.doc,.docx"
               class="block w-full text-sm text-gray-500
                      file:mr-4 file:py-2 file:px-4 file:rounded-lg file:border-0
                      file:text-sm file:font-medium file:bg-indigo-50 file:text-indigo-700
                      hover:file:bg-indigo-100">
        <button type="button" @click="ajouterPiece()"
                :disabled="!fichier || !nouvellePiece.type_document || uploadingPiece"
                class="mt-3 inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-gray-800 text-white text-sm
                       hover:bg-gray-900 disabled:opacity-50 transition">
            <svg x-show="uploadingPiece" class="animate-spin h-4 w-4" viewBox="0 0 24 24" fill="none" x-cloak>
                <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" class="opacity-25"/>
                <path d="M4 12a8 8 0 018-8" stroke="currentColor" stroke-width="4"/>
            </svg>
            <span x-text="uploadingPiece ? 'Upload…' : 'Ajouter la pièce'"></span>
        </button>
    </div>

    {{-- Signature --}}
    <div class="mb-6">
        <h3 class="text-sm font-semibold text-gray-700 mb-2">Signature du client</h3>
        <template x-if="signatureOk">
            <p class="text-sm text-emerald-700 font-medium">
                <i class="fas fa-check-circle"></i> Signature enregistrée
            </p>
        </template>
        <template x-if="!signatureOk">
            <div>
                <input type="file" @change="onSignatureSelected($event)" accept=".png,.jpg,.jpeg"
                       class="block w-full text-sm text-gray-500
                              file:mr-4 file:py-2 file:px-4 file:rounded-lg file:border-0
                              file:text-sm file:font-medium file:bg-indigo-50 file:text-indigo-700
                              hover:file:bg-indigo-100">
                <button type="button" @click="envoyerSignature()"
                        :disabled="!signatureFile || uploadingSig"
                        class="mt-2 inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-gray-800 text-white text-sm
                               hover:bg-gray-900 disabled:opacity-50 transition">
                    <span x-text="uploadingSig ? 'Envoi…' : 'Envoyer la signature'"></span>
                </button>
            </div>
        </template>
    </div>

    <div class="mt-6 flex justify-between">
        <button type="button" @click="step = 3"
                class="px-4 py-2.5 rounded-lg border border-gray-300 text-gray-700 hover:bg-gray-50 transition">
            ← Retour
        </button>
        <button type="button" @click="soumettreKyc()"
                :disabled="loading || pieces.length === 0 || !signatureOk"
                class="inline-flex items-center gap-2 px-6 py-2.5 rounded-lg bg-emerald-600 text-white font-medium
                       hover:bg-emerald-700 disabled:opacity-50 disabled:cursor-not-allowed transition">
            <svg x-show="loading" class="animate-spin h-4 w-4" viewBox="0 0 24 24" fill="none" x-cloak>
                <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" class="opacity-25"/>
                <path d="M4 12a8 8 0 018-8" stroke="currentColor" stroke-width="4"/>
            </svg>
            <span x-text="loading ? 'Soumission…' : 'Soumettre le dossier'"></span>
        </button>
    </div>
</div>