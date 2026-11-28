/* public/js/souscriptions.js */
(function () {
    'use strict';
    if (!document.getElementById('produits-liste')) return;

    window.UI = window.UI || {};

    if (typeof UI.formatMoney !== 'function') {
        UI.formatMoney = function (montant, devise = 'CDF', options = {}) {
            const n = Number(montant);
            if (!Number.isFinite(n)) return '—';
            const { decimales = 0, symbole = true } = options;
            const f = n.toLocaleString('fr-FR', {
                minimumFractionDigits: decimales,
                maximumFractionDigits: decimales,
            });
            return symbole ? `${f} ${devise}` : f;
        };
    }
    if (typeof UI.escapeHtml !== 'function') {
        UI.escapeHtml = function (s) {
            if (s === null || s === undefined) return '';
            return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                            .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
        };
    }
    if (typeof UI.toast !== 'function') UI.toast = function (t, m) { console.log('[' + t + ']', m); };
    if (typeof UI.debounce !== 'function') {
        UI.debounce = function (fn, delay = 300) {
            let t; return function (...args) { clearTimeout(t); t = setTimeout(() => fn.apply(this, args), delay); };
        };
    }

    const state = { type: 'STOCK', client: null, panier: [], produits: [] };
    let simFactureContext = null;

    const $  = s => document.querySelector(s);
    const $$ = s => [...document.querySelectorAll(s)];

    function toast(type, msg) { UI.toast(type, msg); }
    function setLoading(btn, loading) {
        if (!btn) return;
        const s = btn.querySelector('.spinner');
        if (s) s.classList.toggle('hidden', !loading);
        btn.disabled = loading;
    }
    function syncAlpineClient() {
        const el = document.querySelector('[x-data]');
        if (!el || !window.Alpine) return;
        const d = window.Alpine.$data(el);
        if (d) d.clientSelectionne = state.client ? { nom: state.client.nom, code: state.client.code } : null;
    }

    /* ═══ CLIENT ═══ */
    function initRechercheClient() {
        const input = $('#search-client'), results = $('#search-client-results');
        if (!input || !results) return;
        let timer = null;

        input.addEventListener('input', () => {
            clearTimeout(timer);
            const q = input.value.trim();
            if (q.length < 2) { results.classList.add('hidden'); return; }
            timer = setTimeout(async () => {
                try {
                    const res = await API.get(`/dsa/clients?search=${encodeURIComponent(q)}&per_page=10`);
                    if (!res.ok) return;
                    renderClientResults(res.data?.data || [], results);
                } catch (e) { console.error(e); }
            }, 300);
        });

        document.addEventListener('click', (e) => {
            if (!results.contains(e.target) && e.target !== input) results.classList.add('hidden');
        });

        $('#btn-clear-client')?.addEventListener('click', () => {
            state.client = null;
            $('#client-selectionne')?.classList.add('hidden');
            input.value = '';
            syncAlpineClient();
        });
    }

    function renderClientResults(items, container) {
        if (!items.length) {
            container.innerHTML = '<div class="p-3 text-sm text-gray-500">Aucun client trouvé.</div>';
            container.classList.remove('hidden');
            return;
        }
        container.innerHTML = items.map(c => `
            <div class="p-3 hover:bg-indigo-50 cursor-pointer border-b border-gray-100 last:border-0"
                 data-client-id="${c.id}"
                 data-client-nom="${UI.escapeHtml(c.nom_complet || '')}"
                 data-client-code="${UI.escapeHtml(c.code_client || '')}"
                 data-client-kyc="${UI.escapeHtml(c.kyc_statut || '')}">
                <div class="font-semibold text-gray-900">${UI.escapeHtml(c.nom_complet || '')}</div>
                <div class="text-xs text-gray-500">${UI.escapeHtml(c.code_client || '')} · ${UI.escapeHtml(c.telephone || '')}</div>
            </div>
        `).join('');
        container.classList.remove('hidden');
        container.querySelectorAll('[data-client-id]').forEach(el => {
            el.addEventListener('click', () => selectionnerClient({
                id: el.dataset.clientId,
                nom: el.dataset.clientNom,
                code: el.dataset.clientCode,
                kyc: el.dataset.clientKyc,
            }));
        });
    }

    function selectionnerClient(client) {
        state.client = client;
        $('#client-nom').textContent = client.nom;
        $('#client-code').textContent = client.code;
        const kycEl = $('#client-kyc');
        if (kycEl) {
            const ok = client.kyc === 'VALIDE';
            kycEl.innerHTML = ok
                ? '<span class="text-emerald-600 font-semibold"><i class="fas fa-check-circle"></i> KYC validé</span>'
                : '<span class="text-amber-600 font-semibold"><i class="fas fa-exclamation-triangle"></i> KYC non validé</span>';
        }
        $('#client-selectionne')?.classList.remove('hidden');
        $('#search-client-results')?.classList.add('hidden');
        $('#search-client').value = '';
        syncAlpineClient();
    }

    /* ═══ ONGLETS ═══ */
    function initOnglets() {
        $$('.souscription-type-tab').forEach(b => {
            b.addEventListener('click', () => switchType(b.dataset.type));
        });
    }

    function switchType(type) {
        state.type = type;
        $$('.souscription-type-tab').forEach(b => {
            const actif = b.dataset.type === type;
            b.classList.toggle('border-indigo-600', actif);
            b.classList.toggle('text-indigo-600', actif);
            b.classList.toggle('border-transparent', !actif);
            b.classList.toggle('text-gray-500', !actif);
        });
        $('#bloc-stock')?.classList.toggle('hidden', type !== 'STOCK');
        $('#bloc-epargne')?.classList.toggle('hidden', type !== 'EPARGNE');
        if (type === 'EPARGNE') loadProduitsEpargne();
        else loadProduits('STOCK');
    }

    async function loadProduits(type) {
        const c = $('#produits-liste');
        if (!c) return;
        c.innerHTML = '<div class="col-span-2 text-center text-gray-400 py-4">Chargement…</div>';
        try {
            const res = await API.get(`/dsa/souscriptions/produits?type=${type}`);
            if (!res.ok) throw new Error('Erreur ' + res.status);
            state.produits = res.data?.data || [];
            renderProduits();
        } catch (e) {
            c.innerHTML = `<div class="col-span-2 text-center text-red-500 py-4">${UI.escapeHtml(e.message)}</div>`;
        }
    }

    function renderProduits() {
        const c = $('#produits-liste');
        if (!c) return;
        const partenaireId = $('#partenaire_id')?.value;
        let liste = state.produits;
        if (partenaireId) liste = liste.filter(p => p.partenaire_id === null || String(p.partenaire_id) === String(partenaireId));
        if (!liste.length) {
            c.innerHTML = '<div class="col-span-2 text-center text-gray-400 py-4">Aucun produit disponible.</div>';
            return;
        }
        c.innerHTML = liste.map(p => `
            <div class="border border-gray-200 rounded-lg p-3 hover:border-indigo-300 transition">
                <div class="flex justify-between items-start">
                    <div>
                        <div class="font-semibold text-gray-900">${UI.escapeHtml(p.nom)}</div>
                        <div class="text-xs text-gray-500 font-mono">${UI.escapeHtml(p.code || '')}</div>
                    </div>
                    <div class="text-right">
                        <div class="font-bold text-indigo-600">${UI.formatMoney(p.prix_vente_TTC ?? p.prix_vente)}</div>
                        <div class="text-xs text-gray-500">Stock : ${p.stock_agence}</div>
                    </div>
                </div>
                <div class="flex gap-2 mt-2 flex-wrap">
                    ${p.exigence === 'IMEI' ? '<span class="px-2 py-0.5 text-xs rounded bg-amber-100 text-amber-700">IMEI requis</span>' : ''}
                    ${p.exigence === 'CARTE_SIM' ? '<span class="px-2 py-0.5 text-xs rounded bg-blue-100 text-blue-700">Cartes SIM</span>' : ''}
                    ${p.est_partenaire ? '<span class="px-2 py-0.5 text-xs rounded bg-purple-100 text-purple-700">Partenaire</span>' : ''}
                </div>
                <button data-add="${p.id}"
                        class="mt-3 w-full px-3 py-1.5 text-sm bg-indigo-600 text-white rounded hover:bg-indigo-700 disabled:opacity-50"
                        ${p.stock_agence < 1 ? 'disabled' : ''}>
                    <i class="fas fa-plus mr-1"></i> Ajouter
                </button>
            </div>
        `).join('');
    }

    async function loadProduitsEpargne() {
        try {
            const res = await API.get('/dsa/souscriptions/produits?type=EPARGNE');
            if (!res.ok) return;
            const items = res.data?.data || [];
            const s = $('#epargne-produit');
            if (!s) return;
            s.innerHTML = '<option value="">— Choisir —</option>';
            items.forEach(p => {
                const o = document.createElement('option');
                o.value = p.id;
                o.textContent = `${p.nom}${p.solde_minimum ? ' (min ' + p.solde_minimum + ')' : ''}`;
                s.appendChild(o);
            });
        } catch (e) { console.error(e); }
    }

    /* ═══ PANIER ═══ */
    async function ajouterAuPanier(produitId) {
        const produit = state.produits.find(p => p.id === Number(produitId));
        if (!produit) return;

        const quantite = parseInt(prompt(`Quantité pour "${produit.nom}" ?`, '1') || '0', 10);
        if (quantite < 1) return;
        if (produit.stock_agence < quantite) { toast('danger', `Stock insuffisant (${produit.stock_agence} dispo).`); return; }

        const item = { id_produit: produit.id, quantite, id_partenaire: produit.partenaire_id, produit };

        if (produit.exigence === 'IMEI') {
            const res = await API.get(`/dsa/souscriptions/produits/${produit.id}/imeis-disponibles?limite=500`);
            if (!res.ok) { toast('danger', 'IMEI indisponibles.'); return; }
            const dispo = res.data?.data || [];
            if (dispo.length < quantite) { toast('danger', `Seulement ${dispo.length} IMEI disponibles.`); return; }
            item.imeis = [];
            for (let i = 0; i < quantite; i++) {
                const choix = prompt(`IMEI #${i + 1} :\n${dispo.map(x => x.numero_imei).join('\n')}`);
                if (!choix || !dispo.some(x => x.numero_imei === choix.trim())) { toast('danger', 'IMEI invalide.'); return; }
                item.imeis.push(choix.trim());
            }
        }

        // CARTE_SIM : renseignées après la vente via le modal dédié — pas de saisie ici
        state.panier.push(item);
        renderPanier();
    }

    function renderPanier() {
        const bloc = $('#panier-bloc'), liste = $('#panier-liste');
        if (!bloc || !liste) return;
        if (!state.panier.length) { bloc.classList.add('hidden'); return; }
        bloc.classList.remove('hidden');
        let total = 0;
        liste.innerHTML = state.panier.map((it, i) => {
            const p = it.produit;
            const prix = Number(p.prix_vente_TTC ?? p.prix_vente ?? 0) * it.quantite;
            total += prix;
            const info = it.imeis ? 'IMEI: ' + it.imeis.join(', ') : '';
            const simInfo = p.exigence === 'CARTE_SIM' ? '<span class="text-blue-600">SIM à renseigner après la vente</span>' : '';
            const badge = p.est_partenaire
                ? '<span class="px-1.5 py-0.5 text-[10px] rounded bg-purple-100 text-purple-700">Partenaire</span>'
                : '';
            return `
                <div class="flex items-center justify-between p-3 bg-gray-50 rounded-lg">
                    <div>
                        <div class="font-medium">${UI.escapeHtml(p.nom)} × ${it.quantite} ${badge}</div>
                        <div class="text-xs text-gray-500">${info} ${simInfo}</div>
                    </div>
                    <div class="flex items-center gap-3">
                        <div class="font-bold">${UI.formatMoney(prix)}</div>
                        <button data-remove="${i}" class="text-red-500 hover:text-red-700"><i class="fas fa-trash"></i></button>
                    </div>
                </div>
            `;
        }).join('');
        const totalEl = $('#panier-total');
        if (totalEl) totalEl.textContent = UI.formatMoney(total);
        afficherHintModeExecution();
    }

    /* ═══ MODE EXÉCUTION → afficher/masquer livraison + hint ═══ */
    function initModeExecution() {
        const radios = document.querySelectorAll('input[name="mode_execution"]');
        radios.forEach(r => r.addEventListener('change', () => { toggleLivraison(); afficherHintModeExecution(); }));
        toggleLivraison();
    }

    function toggleLivraison() {
        const mode = document.querySelector('input[name="mode_execution"]:checked')?.value;
        const wrapper = $('#livraison-wrapper');
        if (!wrapper) return;

        const estCommande = mode === 'COMMANDE';
        wrapper.classList.toggle('hidden', !estCommande);

        if (estCommande) {
            // Pré-remplir la date par défaut (demain) si vide.
            const d = $('#date_livraison_souhaitee');
            if (d && !d.value) {
                const tom = new Date(); tom.setDate(tom.getDate() + 1);
                d.value = tom.toISOString().slice(0, 10);
                d.min = new Date().toISOString().slice(0, 10);
            }
        }
    }

    function afficherHintModeExecution() {
        const hint = $('#mode-execution-hint');
        if (!hint) return;
        const mode = document.querySelector('input[name="mode_execution"]:checked')?.value;
        if (mode !== 'COMMANDE' || !state.panier.length) { hint.classList.add('hidden'); return; }

        // Comptage des partenaires distincts
        const partenaires = new Set(state.panier.filter(i => i.id_partenaire).map(i => String(i.id_partenaire)));
        const aStandard = state.panier.some(i => !i.id_partenaire);
        const nbCommandes = (aStandard ? 1 : 0) + partenaires.size;

        hint.classList.remove('hidden');
        if (nbCommandes > 1) {
            hint.innerHTML = `<i class="fas fa-info-circle text-indigo-600 mr-1"></i>
                Votre panier sera scindé en <b>${nbCommandes} commandes distinctes</b> :
                ${aStandard ? '1 commande standard (STAREHE)' : ''}
                ${partenaires.size ? ' + ' + partenaires.size + ' commande(s) partenaire(s)' : ''}.
                Une commande ne mélange jamais plusieurs partenaires ni STAREHE + partenaire.`;
        } else {
            hint.innerHTML = `<i class="fas fa-info-circle text-indigo-600 mr-1"></i>
                Une commande sera créée avec ses occurrences et sa livraison.`;
        }
    }

    /* ═══ SOUMISSION ═══ */
    async function soumettre() {
        if (!state.client) { toast('danger', 'Sélectionner un client.'); return; }
        const btn = $('#btn-soumettre');
        setLoading(btn, true);

        try {
            let payload;
            if (state.type === 'STOCK') {
                if (!state.panier.length) { toast('danger', 'Panier vide.'); setLoading(btn, false); return; }

                const modeExecution = document.querySelector('input[name="mode_execution"]:checked')?.value || 'AUTO';

                payload = {
                    type_produit: 'STOCK',
                    client_id: Number(state.client.id),
                    mode_execution: modeExecution,
                    items: state.panier.map(it => ({
                        id_produit: it.id_produit,
                        quantite: it.quantite,
                        id_partenaire: it.id_partenaire,
                        imeis: it.imeis || [],
                        cartes_sim: [],
                    })),
                    notes: $('#notes')?.value || undefined,
                };

                // Si COMMANDE → envoyer les champs livraison / récurrence
                if (modeExecution === 'COMMANDE') {
                    const modeLivraison = $('#mode_livraison')?.value || 'DOMICILE';
                    const adresse = $('#adresse_livraison')?.value?.trim();
                    const dateSouhaitee = $('#date_livraison_souhaitee')?.value;

                    if (['DOMICILE', 'POINT_RELAIS'].includes(modeLivraison) && !adresse) {
                        toast('danger', 'Adresse de livraison obligatoire pour ce mode.');
                        setLoading(btn, false);
                        return;
                    }
                    if (!dateSouhaitee) {
                        toast('danger', 'La date de livraison souhaitée est obligatoire pour une commande.');
                        setLoading(btn, false);
                        return;
                    }

                    payload.mode_livraison = modeLivraison;
                    payload.adresse_livraison = adresse || undefined;
                    payload.telephone_livraison = $('#telephone_livraison')?.value?.trim() || undefined;
                    payload.date_livraison_souhaitee = dateSouhaitee;
                    payload.est_recurrente = $('#est_recurrente')?.checked || false;

                    if (payload.est_recurrente) {
                        const typeRec = $('#recurrence_type')?.value;
                        if (!typeRec || typeRec === 'AUCUNE') {
                            toast('danger', 'Choisir un type de récurrence.');
                            setLoading(btn, false);
                            return;
                        }
                        payload.recurrence_type = typeRec;
                        payload.recurrence_intervalle = parseInt($('#recurrence_intervalle')?.value || 1, 10);
                        payload.recurrence_date_fin = $('#recurrence_date_fin')?.value || undefined;
                        payload.recurrence_nb_occurrences = parseInt($('#recurrence_nb_occurrences')?.value || 0, 10) || undefined;
                    }
                }
            } else {
                const sel = $('#epargne-produit');
                if (!sel?.value) { toast('danger', 'Choisir un produit d\'épargne.'); setLoading(btn, false); return; }
                payload = {
                    type_produit: 'EPARGNE',
                    client_id: Number(state.client.id),
                    id_produit: Number(sel.value),
                    montant_initial: parseFloat($('#montant_initial')?.value || 0),
                };
            }

            const res = await API.post('/dsa/souscriptions', payload);
            setLoading(btn, false);

            if (!res.ok) {
                const err = res.data || {};
                const msg = err.errors ? Object.values(err.errors).flat().join(' · ') : (err.message || 'Erreur');
                toast('danger', msg);
                return;
            }

            renderResultat(res.data?.data || {});
            const w = document.querySelector('[x-data]');
            if (w && window.Alpine) window.Alpine.$data(w).currentStep = 3;
        } catch (e) {
            setLoading(btn, false);
            console.error(e);
            toast('danger', 'Erreur réseau : ' + e.message);
        }
    }

    /* ═══ RÉSULTAT ═══ */
    function renderResultat(data) {
        const bloc = $('#resultat-bloc');
        if (!bloc) return;

        let html = '<h3 class="text-lg font-bold text-gray-900 mb-3"><i class="fas fa-check-circle text-emerald-500 mr-2"></i>Souscription enregistrée</h3>';

        if (data.type === 'VENTE') {
            // ─── Ventes : boutons Finaliser + SIM (circuit inchangé) ───
            if (data.facture_id) {
                html += `<div class="p-3 bg-indigo-50 rounded-lg mb-3">
                    <div class="text-sm font-semibold text-indigo-700">Facture caisse</div>
                    <div class="font-mono text-sm mt-1">${UI.escapeHtml(data.facture_ref)}</div>
                    <div class="text-sm mt-1">Total : <b>${UI.formatMoney(data.total_ventes)}</b></div>
                    <div class="flex gap-2 mt-2 flex-wrap">
                        <button data-finaliser="${data.facture_id}" data-ref="${UI.escapeHtml(data.facture_ref)}" data-circ="CAISSE"
                                class="px-4 py-1.5 text-sm bg-emerald-600 text-white rounded hover:bg-emerald-700">
                            <i class="fas fa-cash-register mr-1"></i> Finaliser
                        </button>
                        <button data-renseigner-sim="${data.facture_id}" data-ref="${UI.escapeHtml(data.facture_ref)}"
                                class="px-4 py-1.5 text-sm bg-blue-600 text-white rounded hover:bg-blue-700">
                            <i class="fas fa-sim-card mr-1"></i> Renseigner les SIM
                        </button>
                    </div>
                </div>`;
            }
            (data.ventes_hors_caisse || []).forEach(v => {
                html += `<div class="p-3 bg-purple-50 rounded-lg mb-3">
                    <div class="text-sm font-semibold text-purple-700">Vente partenaire (hors-caisse)</div>
                    <div class="font-mono text-sm mt-1">${UI.escapeHtml(v.facture_ref)}</div>
                    <div class="text-sm mt-1">${UI.escapeHtml(v.produit_nom)} × ${v.quantite} — <b>${UI.formatMoney(v.montant_total)}</b></div>
                    <div class="flex gap-2 mt-2 flex-wrap">
                        <button data-finaliser="${v.facture_id}" data-ref="${UI.escapeHtml(v.facture_ref)}" data-circ="HORS_CAISSE"
                                class="px-4 py-1.5 text-sm bg-emerald-600 text-white rounded hover:bg-emerald-700">
                            <i class="fas fa-cash-register mr-1"></i> Finaliser
                        </button>
                        <button data-renseigner-sim="${v.facture_id}" data-ref="${UI.escapeHtml(v.facture_ref)}"
                                class="px-4 py-1.5 text-sm bg-blue-600 text-white rounded hover:bg-blue-700">
                            <i class="fas fa-sim-card mr-1"></i> Renseigner les SIM
                        </button>
                    </div>
                </div>`;
            });
        } else if (data.type === 'COMMANDE') {
            // ─── Commandes : pas de « Finaliser » ici, paiement occurrence par occurrence ───
            html += `<div class="p-3 bg-amber-50 border border-amber-200 rounded-lg mb-3 text-sm text-amber-800">
                <i class="fas fa-info-circle mr-1"></i>
                <b>${(data.commandes || []).length + (data.commandes_hors_caisse || []).length} commande(s)</b> créée(s).
                Le paiement se fait <b>occurrence par occurrence</b> depuis la page
                <a href="/commandes" class="underline font-semibold">Commandes DSA</a>.
                Une <b>livraison</b> a été créée pour chaque occurrence.
            </div>`;

            const renderCarte = (c, horsCaisse) => `
                <div class="p-3 ${horsCaisse ? 'bg-purple-50 border-purple-200' : 'bg-indigo-50 border-indigo-200'} border rounded-lg mb-3">
                    <div class="flex items-start justify-between gap-3 flex-wrap">
                        <div>
                            <div class="text-sm font-semibold ${horsCaisse ? 'text-purple-700' : 'text-indigo-700'}">
                                ${horsCaisse ? 'Commande partenaire (hors-caisse)' : 'Commande standard (caisse)'}
                            </div>
                            <div class="font-mono text-sm mt-1">${UI.escapeHtml(c.commande_ref)}</div>
                            <div class="text-xs text-gray-600 mt-1">
                                Succursale #${c.succursale_id} · ${c.occurrences} occurrence(s)
                                · <b>${UI.formatMoney(c.montant_total)}</b>
                            </div>
                            ${c.date_livraison_souhaitee ? `<div class="text-xs text-gray-600">Livraison souhaitée : ${UI.escapeHtml(c.date_livraison_souhaitee)}</div>` : ''}
                            ${c.est_recurrente ? `<div class="text-xs text-gray-600">🔄 Récurrente${c.recurrence_nb_occurrences ? ' · ' + c.recurrence_nb_occurrences + ' fois' : ''}${c.recurrence_date_fin ? ' · jusqu\'au ' + c.recurrence_date_fin : ''}</div>` : ''}
                        </div>
                        <div class="flex gap-2 flex-wrap">
                            <a href="/commandes/${c.commande_id}" class="px-3 py-1.5 text-sm bg-amber-600 text-white rounded hover:bg-amber-700">
                                <i class="fas fa-eye mr-1"></i> Ouvrir
                            </a>
                            <a href="/commandes/${c.commande_id}/payer" class="px-3 py-1.5 text-sm bg-emerald-600 text-white rounded hover:bg-emerald-700">
                                <i class="fas fa-cash-register mr-1"></i> Payer
                            </a>
                        </div>
                    </div>
                    ${(c.lignes || []).length ? `
                        <ul class="mt-2 text-xs text-gray-700 list-disc list-inside">
                            ${c.lignes.map(l => `<li>${UI.escapeHtml(l.produit)} × ${l.quantite} — ${UI.formatMoney(l.prix * l.quantite)}</li>`).join('')}
                        </ul>
                    ` : ''}
                </div>
            `;

            (data.commandes || []).forEach(c => { html += renderCarte(c, false); });
            (data.commandes_hors_caisse || []).forEach(c => { html += renderCarte(c, true); });
        } else {
            html += `<div class="p-3 bg-emerald-50 rounded-lg">
                <div class="text-sm font-semibold text-emerald-700">${UI.escapeHtml(data.message || 'Compte épargne')}</div>
                ${data.numero_compte ? `<div class="font-mono text-lg mt-1">${UI.escapeHtml(data.numero_compte)}</div>` : ''}
                ${data.demande_ref ? `<div class="text-xs text-gray-600 mt-1">Demande : ${UI.escapeHtml(data.demande_ref)} (${UI.escapeHtml(data.demande_statut || '')})</div>` : ''}
            </div>`;
        }

        bloc.innerHTML = html;

        bloc.querySelectorAll('[data-finaliser]').forEach(b => {
            b.addEventListener('click', () => ouvrirFinaliser(b.dataset.finaliser, b.dataset.ref, b.dataset.circ));
        });
        bloc.querySelectorAll('[data-renseigner-sim]').forEach(b => {
            b.addEventListener('click', () => ouvrirModalSimFacture(b.dataset.renseignerSim));
        });
    }

    /* ═══ FINALISER (VENTES UNIQUEMENT) ═══ */
    function ouvrirFinaliser(id, ref, circ) {
        $('#finaliser-facture-id').value = id;
        $('#finaliser-facture-ref').textContent = ref;
        $('#finaliser-circ').textContent = circ === 'HORS_CAISSE' ? 'Hors-caisse (partenaire)' : 'Caisse';
        const m = $('#finaliser-modal');
        m.classList.remove('hidden'); m.classList.add('flex');
    }
    function fermerFinaliser() {
        const m = $('#finaliser-modal');
        if (m) { m.classList.add('hidden'); m.classList.remove('flex'); }
    }
    async function finaliser(e) {
        e.preventDefault();
        const btn = $('#btn-finaliser');
        setLoading(btn, true);
        try {
            const id = $('#finaliser-facture-id').value;
            const payload = {
                mode_paiement: $('#finaliser-mode').value,
                montant: parseFloat($('#finaliser-montant').value || 0) || undefined,
                notes: $('#finaliser-notes').value || undefined,
            };
            const res = await API.post(`/dsa/souscriptions/${id}/finaliser`, payload);
            setLoading(btn, false);
            if (res.ok) { toast('success', 'Vente finalisée.'); fermerFinaliser(); }
            else {
                const err = res.data || {};
                toast('danger', Object.values(err.errors || {}).flat().join(' · ') || err.message || 'Erreur');
            }
        } catch (err) {
            setLoading(btn, false);
            console.error(err);
            toast('danger', 'Erreur réseau');
        }
    }

    /* ═══ MODAL SIM FACTURE (inchangé) ═══ */
    async function ouvrirModalSimFacture(factureId) {
        const m = $('#sim-facture-modal');
        if (!m) return;
        m.classList.remove('hidden'); m.classList.add('flex');
        $('#sim-facture-lignes').innerHTML = '<div class="text-sm text-gray-400 text-center py-4">Chargement…</div>';

        try {
            const res = await API.get(`/dsa/activations-sim/cartes-a-renseigner/${factureId}`);
            if (!res.ok) {
                const err = res.data || {};
                toast('danger', err.message || 'Impossible de charger.');
                fermerModalSimFacture();
                return;
            }
            const data = res.data?.data;
            simFactureContext = data;

            $('#sim-facture-ref').textContent = data.facture.reference;
            $('#sim-facture-client').textContent = data.client
                ? `${data.client.nom_complet} (${data.client.code_client || ''})` : '—';
            $('#sim-facture-agent').textContent = data.agent?.nom_complet || '—';
            $('#sim-facture-total').textContent = UI.formatMoney(data.facture.total_ttc);

            const c = $('#sim-facture-lignes');
            if (!data.lignes || !data.lignes.length) {
                c.innerHTML = '<div class="text-sm text-gray-500 text-center py-4">Aucune carte SIM à renseigner.</div>';
                return;
            }

            c.innerHTML = data.lignes.map(ligne => `
                <div class="p-4 border border-gray-200 rounded-lg space-y-3">
                    <div class="flex items-center justify-between">
                        <div>
                            <div class="font-semibold text-gray-900">${UI.escapeHtml(ligne.produit.nom)}</div>
                            <div class="text-xs text-gray-500">Quantité : ${ligne.quantite}</div>
                        </div>
                        <span class="px-2 py-0.5 text-xs rounded bg-blue-100 text-blue-700">CARTE_SIM</span>
                    </div>
                    <div class="space-y-3" data-ligne-id="${ligne.ligne_facture_id}">
                        ${ligne.cartes.map((carte, i) => `
                            <div class="p-3 bg-gray-50 rounded-lg space-y-2" data-carte-index="${i}">
                                <div class="text-xs font-bold text-gray-700 uppercase">Carte #${i + 1}</div>
                                <div class="grid grid-cols-1 md:grid-cols-3 gap-2">
                                    <div>
                                        <label class="block text-xs font-semibold text-gray-700 mb-1">Numéro *</label>
                                        <input type="tel" data-sim-numero required maxlength="20"
                                               value="${UI.escapeHtml(carte.numero_telephone || '')}"
                                               placeholder="+243..."
                                               class="w-full px-3 py-1.5 text-sm border border-gray-200 rounded-lg">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-semibold text-gray-700 mb-1">Date *</label>
                                        <input type="date" data-sim-date required
                                               value="${carte.date || new Date().toISOString().slice(0,10)}"
                                               max="${new Date().toISOString().slice(0,10)}"
                                               class="w-full px-3 py-1.5 text-sm border border-gray-200 rounded-lg">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-semibold text-gray-700 mb-1">Statut *</label>
                                        <select data-sim-statut required class="w-full px-3 py-1.5 text-sm border border-gray-200 rounded-lg">
                                            <option value="ACTIVE" ${carte.statut === 'ACTIVE' ? 'selected' : ''}>Active</option>
                                            <option value="DESACTIVE" ${carte.statut === 'DESACTIVE' ? 'selected' : ''}>Désactivée</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        `).join('')}
                        <div class="p-3 bg-amber-50 border border-amber-200 rounded-lg">
                            <label class="block text-xs font-semibold text-amber-800 mb-1">
                                📷 Preuve (photo / fichier opérateur) *
                            </label>
                            <input type="file" data-sim-preuve required accept="image/*,application/pdf"
                                   class="w-full px-3 py-1.5 text-sm border border-amber-300 rounded-lg bg-white">
                            <p class="text-xs text-amber-700 mt-1">JPG, PNG ou PDF — max 10 Mo.</p>
                        </div>
                    </div>
                </div>
            `).join('');
        } catch (e) {
            console.error(e);
            toast('danger', 'Erreur réseau');
            fermerModalSimFacture();
        }
    }

    function fermerModalSimFacture() {
        const m = $('#sim-facture-modal');
        if (m) { m.classList.add('hidden'); m.classList.remove('flex'); }
        simFactureContext = null;
    }

    async function validerModalSimFacture(e) {
        e.preventDefault();
        if (!simFactureContext) return;
        const btn = $('#btn-sim-facture-valider');
        setLoading(btn, true);

        try {
            const formData = new FormData();
            let hasError = null;

            $$('#sim-facture-lignes [data-ligne-id]').forEach(ligneEl => {
                const ligneId = ligneEl.dataset.ligneId;
                ligneEl.querySelectorAll('[data-carte-index]').forEach((carteEl, i) => {
                    const numero = carteEl.querySelector('[data-sim-numero]').value.trim();
                    const date = carteEl.querySelector('[data-sim-date]').value;
                    const statut = carteEl.querySelector('[data-sim-statut]').value;
                    if (!numero || !date || !statut) { hasError = 'Chaque carte doit être complète.'; return; }
                    formData.append(`lignes[${ligneId}][ligne_facture_id]`, ligneId);
                    formData.append(`lignes[${ligneId}][cartes][${i}][numero_telephone]`, numero);
                    formData.append(`lignes[${ligneId}][cartes][${i}][date]`, date);
                    formData.append(`lignes[${ligneId}][cartes][${i}][statut]`, statut);
                });
                const fichier = ligneEl.querySelector('[data-sim-preuve]').files[0];
                if (!fichier) { hasError = 'La preuve est obligatoire pour chaque produit SIM.'; return; }
                formData.append(`preuves[${ligneId}]`, fichier);
            });

            if (hasError) { toast('danger', hasError); setLoading(btn, false); return; }

            const factureId = simFactureContext.facture.id;
            const token = localStorage.getItem('auth_token');
            const res = await fetch(`${window.APP_BASE}/api/dsa/activations-sim/renseigner/${factureId}`, {
                method: 'POST',
                headers: { 'Authorization': 'Bearer ' + token, 'Accept': 'application/json' },
                body: formData,
            });
            setLoading(btn, false);

            if (!res.ok) {
                const err = await res.json().catch(() => ({}));
                const msg = err.errors ? Object.values(err.errors).flat().join(' · ') : (err.message || 'Erreur');
                toast('danger', msg);
                return;
            }

            toast('success', 'Cartes SIM enregistrées avec preuve.');
            fermerModalSimFacture();
        } catch (err) {
            setLoading(btn, false);
            console.error(err);
            toast('danger', 'Erreur réseau');
        }
    }

    /* ═══ INIT ═══ */
    function init() {
        if (!API.isAuthenticated()) {
            window.location.href = window.APP_BASE + '/login';
            return;
        }
        initRechercheClient();
        initOnglets();
        initModeExecution();

        $('#partenaire_id')?.addEventListener('change', renderProduits);

        document.addEventListener('click', e => {
            const add = e.target.closest('[data-add]');
            if (add) { ajouterAuPanier(add.dataset.add); return; }
            const rem = e.target.closest('[data-remove]');
            if (rem) { state.panier.splice(parseInt(rem.dataset.remove, 10), 1); renderPanier(); return; }

            if (e.target.closest('[data-close-sim]')) { fermerModalSim(); return; }
            if (e.target.id === 'sim-modal') { fermerModalSim(); return; }

            if (e.target.closest('[data-close-sim-facture]')) { fermerModalSimFacture(); return; }
            if (e.target.id === 'sim-facture-modal') { fermerModalSimFacture(); return; }

            if (e.target.closest('[data-close-finaliser]')) { fermerFinaliser(); return; }
            if (e.target.id === 'finaliser-modal') { fermerFinaliser(); return; }
        });

        $('#est_recurrente')?.addEventListener('change', e => {
            $('#recurrence-wrapper')?.classList.toggle('hidden', !e.target.checked);
        });

        $('#btn-soumettre')?.addEventListener('click', soumettre);
        $('#finaliser-form')?.addEventListener('submit', finaliser);
        $('#sim-facture-form')?.addEventListener('submit', validerModalSimFacture);

        loadProduits('STOCK');
    }

    function fermerModalSim() {
        const m = $('#sim-modal');
        if (m) { m.classList.add('hidden'); m.classList.remove('flex'); }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();