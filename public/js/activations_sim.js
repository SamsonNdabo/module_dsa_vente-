(function () {
    'use strict';
    if (!document.getElementById('table-body')) return;

    const state = { page: 1, recherche: '', statut: '' };

    const $  = sel => document.querySelector(sel);
    const $$ = sel => [...document.querySelectorAll(sel)];

    function toast(type, msg) {
        if (window.UI && typeof UI.toast === 'function') UI.toast(type, msg);
        else console.log(type, msg);
    }

    function setLoading(btn, loading) {
        if (!btn) return;
        const spinner = btn.querySelector('.spinner');
        if (spinner) spinner.classList.toggle('hidden', !loading);
        btn.disabled = loading;
    }

    async function init() {
        if (!API.isAuthenticated()) {
            window.location.href = window.APP_BASE + '/login';
            return;
        }
        attachEvents();
        await Promise.all([loadClients(), loadProduitsSim(), loadStats()]);
        await loadActivations();
    }

    /* ─── Stats serveur ─── */
    async function loadStats() {
        try {
            const res = await API.get('/dsa/activations-sim/stats');
            if (!res.ok) return;
            const d = res.data?.data || {};
            $('#stat-activees').textContent = d.activees    ?? '—';
            $('#stat-mois').textContent     = d.ce_mois     ?? '—';
            $('#stat-attente').textContent  = d.desactivees ?? '—';
        } catch (e) { console.error(e); }
    }

    /* ─── Liste ─── */
    async function loadActivations(page = 1) {
        state.page = page;
        const tbody = $('#table-body');
        tbody.innerHTML = `<tr><td colspan="7" class="p-10 text-center text-gray-400">
            <i class="fas fa-spinner fa-spin text-2xl"></i></td></tr>`;

        const params = new URLSearchParams({ page, per_page: 15 });
        if (state.recherche) params.append('numero', state.recherche);
        if (state.statut)    params.append('statut', state.statut);

        try {
            const res = await API.get('/dsa/activations-sim?' + params);
            if (!res.ok) {
                tbody.innerHTML = `<tr><td colspan="7" class="p-10 text-center text-red-500">Erreur ${res.status}</td></tr>`;
                return;
            }
            const items = res.data?.data || [];
            const meta  = res.data?.meta || {};
            renderTable(items);

            if (meta.last_page > 1) {
                UI.renderPagination($('#pagination'), {
                    current_page: meta.current_page,
                    last_page: meta.last_page,
                }, p => loadActivations(p));
            } else {
                $('#pagination').innerHTML = '';
            }
        } catch (e) {
            console.error(e);
            tbody.innerHTML = `<tr><td colspan="7" class="p-10 text-center text-red-500">${UI.escapeHtml(e.message)}</td></tr>`;
        }
    }

    function statutBadge(statut) {
        return statut === 'ACTIVE'
            ? '<span class="px-2 py-0.5 text-xs font-semibold rounded-full bg-emerald-100 text-emerald-700">Active</span>'
            : '<span class="px-2 py-0.5 text-xs font-semibold rounded-full bg-gray-200 text-gray-700">Désactivée</span>';
    }

    function renderTable(items) {
        const tbody = $('#table-body');
        if (!items.length) {
            tbody.innerHTML = `<tr><td colspan="7" class="p-10 text-center text-gray-400">
                <i class="fas fa-inbox text-3xl mb-2 block"></i>Aucune activation SIM</td></tr>`;
            return;
        }

        tbody.innerHTML = items.map(a => `
            <tr class="hover:bg-gray-50">
                <td class="px-4 py-3 font-mono text-xs">${UI.escapeHtml(a.reference || '—')}</td>
                <td class="px-4 py-3 font-medium">${UI.escapeHtml(a.numero_telephone || '—')}</td>
                <td class="px-4 py-3 text-gray-700">${UI.escapeHtml(a.client?.nom_complet || '—')}</td>
                <td class="px-4 py-3">${statutBadge(a.statut)}</td>
                <td class="px-4 py-3 text-gray-600 text-xs">
                    ${a.date_statut ? UI.escapeHtml(new Date(a.date_statut).toLocaleDateString('fr-FR')) : '—'}
                </td>
                <td class="px-4 py-3 text-center">
                    ${a.preuve_fichier_ref
                        ? '<i class="fas fa-check-circle text-emerald-500"></i>'
                        : '<i class="fas fa-times-circle text-red-500"></i>'}
                </td>
                <td class="px-4 py-3 text-right space-x-1">
                    ${a.preuve_fichier_ref ? `
                        <button data-action="download" data-id="${a.id}"
                                class="px-2 py-1 text-xs text-indigo-600 bg-indigo-50 rounded hover:bg-indigo-100"
                                title="Télécharger la preuve">
                            <i class="fas fa-download"></i>
                        </button>
                    ` : `
                        <button data-action="joindre" data-id="${a.id}"
                                class="px-2 py-1 text-xs text-amber-700 bg-amber-50 rounded hover:bg-amber-100"
                                title="Joindre une preuve">
                            <i class="fas fa-upload"></i>
                        </button>
                    `}
                    ${a.statut === 'DESACTIVE' && a.preuve_fichier_ref ? `
                        <button data-action="activer" data-id="${a.id}"
                                class="px-2 py-1 text-xs text-emerald-700 bg-emerald-50 rounded hover:bg-emerald-100"
                                title="Activer">
                            <i class="fas fa-check"></i>
                        </button>
                    ` : ''}
                </td>
            </tr>
        `).join('');
    }

    /* ─── Selects ─── */
    async function loadClients() {
        try {
            const res = await API.get('/dsa/clients?per_page=500');
            if (!res.ok) return;
            const items = res.data?.data || res.data || [];
            const select = $('#sim-client');
            items.forEach(c => {
                const opt = document.createElement('option');
                opt.value = c.id;
                opt.textContent = `${c.nom_complet}${c.telephone ? ' (' + c.telephone + ')' : ''}`;
                select.appendChild(opt);
            });
        } catch (e) { console.error(e); }
    }

    async function loadProduitsSim() {
        try {
            // On filtre côté client sur le type CARTE_SIM
            const res = await API.get('/produits?per_page=500');
            if (!res.ok) return;
            const items = res.data?.data || res.data || [];
            const select = $('#sim-produit');
            items
                .filter(p => {
                    const t = Array.isArray(p.type) ? p.type[0] : p.type;
                    return t === 'CARTE_SIM' && p.actif;
                })
                .forEach(p => {
                    const opt = document.createElement('option');
                    opt.value = p.id;
                    opt.textContent = p.nom;
                    select.appendChild(opt);
                });
        } catch (e) { console.error(e); }
    }

    /* ─── Modales ─── */
    function openModal(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.remove('hidden');
        el.classList.add('flex');
    }
    function closeModal(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.add('hidden');
        el.classList.remove('flex');
    }

    /* ─── Soumission : activation avec preuve ─── */
    async function submitActivation(e) {
        e.preventDefault();
        const btn = $('#btn-activer');
        setLoading(btn, true);

        try {
            const fd = new FormData();
            fd.append('client_id',        $('#sim-client').value);
            fd.append('produit_id',       $('#sim-produit').value);
            fd.append('numero_telephone', $('#sim-numero').value.trim());
            fd.append('date',             $('#sim-date').value);
            const notes = $('#sim-notes').value.trim();
            if (notes) fd.append('notes', notes);

            const fichier = $('#sim-preuve').files[0];
            if (!fichier) {
                toast('danger', 'La photo de preuve est obligatoire.');
                setLoading(btn, false);
                return;
            }
            fd.append('preuve', fichier);

            const token = localStorage.getItem('auth_token');
            const res = await fetch(`${window.APP_BASE}/api/dsa/activations-sim/activer`, {
                method: 'POST',
                headers: { 'Authorization': 'Bearer ' + token, 'Accept': 'application/json' },
                body: fd,
            });

            setLoading(btn, false);

            if (res.ok) {
                toast('success', 'SIM activée avec succès !');
                closeModal('sim-modal');
                $('#sim-form').reset();
                await Promise.all([loadActivations(1), loadStats()]);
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
            toast('danger', 'Erreur réseau');
        }
    }

    /* ─── Télécharger la preuve ─── */
    async function downloadPreuve(id) {
        try {
            const token = localStorage.getItem('auth_token');
            const res = await fetch(`${window.APP_BASE}/api/dsa/activations-sim/${id}/preuve`, {
                headers: { 'Authorization': 'Bearer ' + token },
            });
            if (!res.ok) { toast('danger', 'Téléchargement impossible'); return; }

            const blob = await res.blob();
            const disposition = res.headers.get('content-disposition') || '';
            const match = disposition.match(/filename="?([^"]+)"?/);
            const filename = match ? match[1] : 'preuve_sim_' + id;

            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            a.remove();
            window.URL.revokeObjectURL(url);
        } catch (e) {
            console.error(e);
            toast('danger', 'Erreur réseau');
        }
    }

    /* ─── Joindre une preuve à une carte existante ─── */
    function joindrePreuve(id) {
        const input = document.createElement('input');
        input.type = 'file';
        input.accept = 'image/*,application/pdf';
        input.onchange = async () => {
            const fichier = input.files[0];
            if (!fichier) return;

            const fd = new FormData();
            fd.append('preuve', fichier);

            try {
                const token = localStorage.getItem('auth_token');
                const res = await fetch(`${window.APP_BASE}/api/dsa/activations-sim/${id}/preuve`, {
                    method: 'POST',
                    headers: { 'Authorization': 'Bearer ' + token, 'Accept': 'application/json' },
                    body: fd,
                });
                if (res.ok) {
                    toast('success', 'Preuve ajoutée.');
                    await Promise.all([loadActivations(state.page), loadStats()]);
                } else {
                    const err = await res.json().catch(() => ({}));
                    toast('danger', err.message || 'Erreur upload');
                }
            } catch (e) {
                console.error(e);
                toast('danger', 'Erreur réseau');
            }
        };
        input.click();
    }

    /* ─── Activer une carte déjà enregistrée ─── */
    async function activerExistante(id) {
        try {
            const res = await API.post(`/dsa/activations-sim/${id}/statut`, {
                statut: 'ACTIVE',
                date: new Date().toISOString().slice(0, 10),
            });
            if (res.ok) {
                toast('success', 'Carte activée.');
                await Promise.all([loadActivations(state.page), loadStats()]);
            } else {
                const err = res.data || {};
                toast('danger', err.message || 'Activation impossible (preuve manquante ?)');
            }
        } catch (e) {
            console.error(e);
            toast('danger', 'Erreur réseau');
        }
    }

    function attachEvents() {
        $('#search-input')?.addEventListener('input', UI.debounce(e => {
            state.recherche = e.target.value.trim();
            loadActivations(1);
        }, 400));

        $('#filtre-statut')?.addEventListener('change', e => {
            state.statut = e.target.value;
            loadActivations(1);
        });

        $('#btn-refresh')?.addEventListener('click', () => {
            loadActivations(state.page);
            loadStats();
        });

        $('#btn-new')?.addEventListener('click', () => {
            $('#sim-form').reset();
            $('#sim-date').value = new Date().toISOString().slice(0, 10);
            openModal('sim-modal');
        });

        $('#sim-form')?.addEventListener('submit', submitActivation);

        document.addEventListener('click', e => {
            const btn = e.target.closest('[data-action]');
            if (!btn) return;
            const id = btn.dataset.id;
            switch (btn.dataset.action) {
                case 'download': downloadPreuve(id); break;
                case 'joindre':  joindrePreuve(id);  break;
                case 'activer':  activerExistante(id); break;
            }
        });

        $$('[data-close-modal]').forEach(b => {
            b.addEventListener('click', () => closeModal(b.dataset.closeModal));
        });

        $('#sim-modal')?.addEventListener('click', e => {
            if (e.target.id === 'sim-modal') closeModal('sim-modal');
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();