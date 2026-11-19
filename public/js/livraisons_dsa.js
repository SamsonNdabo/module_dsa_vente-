/* public/js/livraisons_dsa.js */
(function () {
    'use strict';
    if (!document.getElementById('table-body')) return;

    const state = { page: 1, recherche: '', statut: 'EN_ATTENTE' };

    const $  = sel => document.querySelector(sel);
    const $$ = sel => [...document.querySelectorAll(sel)];

    function toast(type, msg) {
        if (window.UI?.toast) UI.toast(type, msg);
        else console.log(type, msg);
    }

    function setLoading(btn, loading) {
        if (!btn) return;
        const s = btn.querySelector('.spinner');
        if (s) s.classList.toggle('hidden', !loading);
        btn.disabled = loading;
    }

    function ouvrirModal(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.remove('hidden');
        el.classList.add('flex');
    }
    function fermerModal(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.add('hidden');
        el.classList.remove('flex');
    }

    async function init() {
        if (!API.isAuthenticated()) {
            window.location.href = window.APP_BASE + '/login';
            return;
        }
        attachEvents();
        await Promise.all([loadStats(), loadLivraisons()]);
    }

    async function loadStats() {
        try {
            const [attente, livrees, echecs] = await Promise.all([
                API.get('/dsa/livraisons?statut=EN_ATTENTE&per_page=1'),
                API.get('/dsa/livraisons?statut=LIVREE&per_page=1'),
                API.get('/dsa/livraisons?statut=ECHEC&per_page=1'),
            ]);
            if (attente.ok) $('#stat-attente').textContent = attente.data?.total ?? '—';
            if (livrees.ok) $('#stat-livrees').textContent = livrees.data?.total ?? '—';
            if (echecs.ok)  $('#stat-echecs').textContent  = echecs.data?.total  ?? '—';
        } catch (e) { console.error(e); }
    }

    async function loadLivraisons(page = 1) {
        state.page = page;
        const tbody = $('#table-body');
        tbody.innerHTML = `<tr><td colspan="6" class="p-10 text-center text-gray-400">
            <i class="fas fa-spinner fa-spin text-2xl"></i></td></tr>`;

        const params = new URLSearchParams({ page, per_page: 15 });
        if (state.statut)    params.append('statut', state.statut);
        if (state.recherche) params.append('q', state.recherche);

        try {
            const res = await API.get('/dsa/livraisons?' + params);
            if (!res.ok) {
                tbody.innerHTML = `<tr><td colspan="6" class="p-10 text-center text-red-500">Erreur ${res.status}</td></tr>`;
                return;
            }
            const items = res.data?.data || [];
            const meta  = res.data || {};
            renderTable(items);

            if ((meta.last_page || 1) > 1) {
                UI.renderPagination($('#pagination'), {
                    current_page: meta.current_page,
                    last_page: meta.last_page,
                }, p => loadLivraisons(p));
            } else {
                $('#pagination').innerHTML = '';
            }
        } catch (e) {
            console.error(e);
            tbody.innerHTML = `<tr><td colspan="6" class="p-10 text-center text-red-500">${UI.escapeHtml(e.message)}</td></tr>`;
        }
    }

    function badgeStatut(statut) {
        if (statut === 'LIVREE') return '<span class="px-2 py-0.5 text-xs font-semibold rounded-full bg-emerald-100 text-emerald-700">Livrée</span>';
        if (statut === 'ECHEC')  return '<span class="px-2 py-0.5 text-xs font-semibold rounded-full bg-red-100 text-red-700">Échec</span>';
        return '<span class="px-2 py-0.5 text-xs font-semibold rounded-full bg-amber-100 text-amber-700">En attente</span>';
    }

    function renderTable(items) {
        const tbody = $('#table-body');
        if (!items.length) {
            tbody.innerHTML = `<tr><td colspan="6" class="p-10 text-center text-gray-400">
                <i class="fas fa-inbox text-3xl mb-2 block"></i>Aucune livraison</td></tr>`;
            return;
        }

        tbody.innerHTML = items.map(l => {
            const adresse = l.adresse_livraison?.adresse || '—';
            const peutLivrer = l.statut === 'EN_ATTENTE';
            const peutVoir = l.statut === 'LIVREE';
            return `
                <tr class="hover:bg-gray-50">
                    <td class="px-4 py-3 font-mono text-xs">${UI.escapeHtml(l.reference)}</td>
                    <td class="px-4 py-3">
                        <div class="font-medium">${UI.escapeHtml(l.client?.nom_complet || l.nom_destinataire || '—')}</div>
                        <div class="text-xs text-gray-500">${UI.escapeHtml(l.client?.code_client || '')}</div>
                    </td>
                    <td class="px-4 py-3 text-gray-600">${UI.escapeHtml(l.telephone_destinataire || '—')}</td>
                    <td class="px-4 py-3 text-gray-600 text-xs">${UI.escapeHtml(adresse)}</td>
                    <td class="px-4 py-3">${badgeStatut(l.statut)}</td>
                    <td class="px-4 py-3 text-right space-x-1">
                        ${peutLivrer ? `
                            <button data-livrer="${l.id}"
                                    data-ref="${UI.escapeHtml(l.reference)}"
                                    data-client="${UI.escapeHtml(l.client?.nom_complet || l.nom_destinataire || '')}"
                                    data-tel="${UI.escapeHtml(l.telephone_destinataire || '')}"
                                    class="px-3 py-1.5 text-xs bg-emerald-600 text-white rounded hover:bg-emerald-700">
                                <i class="fas fa-check mr-1"></i> Livrer
                            </button>
                        ` : ''}
                        ${peutVoir ? `
                            <button data-voir="${l.id}" data-ref="${UI.escapeHtml(l.reference)}"
                                    class="px-3 py-1.5 text-xs bg-indigo-50 text-indigo-600 rounded hover:bg-indigo-100">
                                <i class="fas fa-eye"></i>
                            </button>
                        ` : ''}
                    </td>
                </tr>
            `;
        }).join('');
    }

    function openLivrer(id, ref, client, tel) {
        $('#livrer-id').value = id;
        $('#livrer-ref').textContent = ref;
        $('#livrer-client').textContent = client || '—';
        $('#livrer-tel').textContent = tel || '';
        $('#livrer-form').reset();
        ouvrirModal('livrer-modal');
    }

    async function submitLivrer(e) {
        e.preventDefault();
        const btn = $('#btn-livrer');
        setLoading(btn, true);

        try {
            const id = $('#livrer-id').value;
            const fichiers = $('#livrer-fichiers').files;
            if (!fichiers || !fichiers.length) {
                toast('danger', 'Au moins une preuve est obligatoire.');
                setLoading(btn, false);
                return;
            }

            const fd = new FormData();
            for (let i = 0; i < fichiers.length; i++) {
                fd.append('fichiers[]', fichiers[i]);
            }
            const notes = $('#livrer-notes').value.trim();
            if (notes) fd.append('notes', notes);

            const token = localStorage.getItem('auth_token');
            const res = await fetch(`${window.APP_BASE}/api/dsa/livraisons/${id}/livrer`, {
                method: 'POST',
                headers: { 'Authorization': 'Bearer ' + token, 'Accept': 'application/json' },
                body: fd,
            });

            setLoading(btn, false);

            if (res.ok) {
                toast('success', 'Livraison confirmée. Stock sorti et écritures créées.');
                fermerModal('livrer-modal');
                await Promise.all([loadStats(), loadLivraisons(state.page)]);
            } else {
                const err = await res.json().catch(() => ({}));
                const msg = err.errors
                    ? Object.values(err.errors).flat().join(' · ')
                    : (err.message || 'Erreur');
                toast('danger', msg);
            }
        } catch (e) {
            setLoading(btn, false);
            console.error(e);
            toast('danger', 'Erreur réseau : ' + e.message);
        }
    }

    async function voirPreuves(id, ref) {
        $('#voir-ref').textContent = ref;
        $('#voir-body').innerHTML = '<div class="text-center text-gray-400 py-4"><i class="fas fa-spinner fa-spin"></i></div>';
        ouvrirModal('voir-modal');

        try {
            const res = await API.get(`/dsa/livraisons/${id}`);
            if (!res.ok) { $('#voir-body').innerHTML = '<div class="text-red-500">Erreur</div>'; return; }
            const livraison = res.data;
            const preuves = livraison.preuve_livraison?.fichiers || [];

            if (!preuves.length) {
                $('#voir-body').innerHTML = '<div class="text-gray-500 text-sm">Aucune preuve disponible.</div>';
                return;
            }

            $('#voir-body').innerHTML = preuves.map((p, i) => {
                const isImage = (p.mime_type || '').startsWith('image/');
                const url = `${window.APP_BASE}/api/dsa/livraisons/${id}/preuves/${i}`;
                return `
                    <div class="p-3 border border-gray-200 rounded-lg flex items-center justify-between">
                        <div class="flex items-center gap-3">
                            ${isImage
                                ? `<i class="fas fa-image text-indigo-500 text-xl"></i>`
                                : `<i class="fas fa-file-pdf text-red-500 text-xl"></i>`}
                            <div>
                                <div class="text-sm font-medium">${UI.escapeHtml(p.nom_original || 'Preuve')}</div>
                                <div class="text-xs text-gray-500">
                                    ${UI.escapeHtml(new Date(p.uploaded_at).toLocaleString('fr-FR'))}
                                    — ${Math.round((p.taille_octets || 0) / 1024)} Ko
                                </div>
                            </div>
                        </div>
                        <div class="flex gap-2">
                            <a href="${url}" target="_blank"
                               class="px-3 py-1.5 text-xs text-indigo-600 bg-indigo-50 rounded hover:bg-indigo-100">
                                <i class="fas fa-eye"></i>
                            </a>
                            <a href="${url}" download
                               class="px-3 py-1.5 text-xs text-gray-700 bg-gray-100 rounded hover:bg-gray-200">
                                <i class="fas fa-download"></i>
                            </a>
                        </div>
                    </div>
                `;
            }).join('');
        } catch (e) {
            console.error(e);
            $('#voir-body').innerHTML = '<div class="text-red-500">Erreur réseau</div>';
        }
    }

    function attachEvents() {
        $('#search-input')?.addEventListener('input', UI.debounce(e => {
            state.recherche = e.target.value.trim();
            loadLivraisons(1);
        }, 400));

        $('#filtre-statut')?.addEventListener('change', e => {
            state.statut = e.target.value;
            loadLivraisons(1);
        });

        $('#btn-refresh')?.addEventListener('click', () => {
            loadStats();
            loadLivraisons(state.page);
        });

        document.addEventListener('click', e => {
            const livrerBtn = e.target.closest('[data-livrer]');
            if (livrerBtn) {
                openLivrer(livrerBtn.dataset.livrer, livrerBtn.dataset.ref, livrerBtn.dataset.client, livrerBtn.dataset.tel);
                return;
            }

            const voirBtn = e.target.closest('[data-voir]');
            if (voirBtn) {
                voirPreuves(voirBtn.dataset.voir, voirBtn.dataset.ref);
                return;
            }

            const closeBtn = e.target.closest('[data-close]');
            if (closeBtn) { fermerModal(closeBtn.dataset.close); return; }

            if (e.target.id === 'livrer-modal') fermerModal('livrer-modal');
            if (e.target.id === 'voir-modal')   fermerModal('voir-modal');
        });

        $('#livrer-form')?.addEventListener('submit', submitLivrer);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();