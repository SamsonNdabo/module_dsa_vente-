
(function () {
    'use strict';

    if (!document.getElementById('table-body')) return;

    let state = {
        page: 1,
        recherche: '',
        actif: ''
    };

    let superviseurs = [];

    const $ = sel => document.querySelector(sel);
    const $$ = sel => [...document.querySelectorAll(sel)];

    async function init() {
        if (!API.isAuthenticated()) {
            window.location.href = window.APP_BASE + '/login';
            return;
        }

        await loadSuperviseurs();
        await loadZones();
    }

    /**
     * Chargement des superviseurs depuis l'endpoint dédié.
     */
    async function loadSuperviseurs(selectedId = '') {
        const select = $('#superviseur_id');

        select.innerHTML = '<option value="">Chargement...</option>';
        select.disabled = true;

        const res = await API.get('/zones/superviseurs');

        if (!res.ok) {
            select.innerHTML = '<option value="">Erreur de chargement</option>';
            UI.toast('danger', 'Impossible de charger les superviseurs');
            return;
        }

        superviseurs = res.data?.data || [];

        select.innerHTML = '<option value="">— Sélectionner un superviseur —</option>';

        superviseurs.forEach(u => {
            const option = document.createElement('option');

            option.value = u.id;
            option.disabled = !u.assignable;

            const succursale = u.succursale_nom
                ? ` — Succursale : ${u.succursale_nom}`
                : ' — Aucune succursale';

            option.textContent = `${u.nom_complet}${succursale}`;

            select.appendChild(option);
        });

        select.disabled = false;

        if (selectedId) {
            select.value = selectedId;
        }
    }

    /**
     * Chargement des zones.
     */
    async function loadZones(page = 1) {
        state.page = page;

        const tbody = $('#table-body');

        tbody.innerHTML = `
            <tr>
                <td colspan="8" class="p-10 text-center text-gray-400">
                    <i class="fas fa-spinner fa-spin text-2xl"></i>
                </td>
            </tr>`;

        const params = new URLSearchParams({
            page: state.page,
            per_page: 15
        });

        if (state.recherche) {
            params.set('q', state.recherche);
        }

        if (state.actif !== '') {
            params.set('actif', state.actif);
        }

        const res = await API.get('/zones?' + params.toString());

        if (!res.ok) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="8" class="p-10 text-center text-red-500">
                        Erreur de chargement des zones
                    </td>
                </tr>`;
            return;
        }

        const pagination = res.data?.data;

        renderTable(pagination?.data || []);

        UI.renderPagination(
            $('#pagination'),
            pagination,
            p => loadZones(p)
        );
    }

    /**
     * Affichage du tableau.
     */
    function renderTable(zones) {
        const tbody = $('#table-body');

        if (!zones.length) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="8" class="p-10 text-center text-gray-400">
                        <i class="fas fa-inbox text-3xl mb-2 block"></i>
                        Aucune zone trouvée
                    </td>
                </tr>`;
            return;
        }

        tbody.innerHTML = zones.map(z => `
            <tr class="hover:bg-gray-50">

                <td class="px-4 py-3 font-mono text-xs">
                    ${UI.escapeHtml(z.code || '—')}
                </td>

                <td class="px-4 py-3 font-medium text-gray-900">
                    ${UI.escapeHtml(z.nom || '—')}
                </td>

                <td class="px-4 py-3 text-gray-600">
                    ${UI.escapeHtml(z.ville || '—')}
                </td>

                <td class="px-4 py-3 text-gray-600">
                    ${UI.escapeHtml(z.region || '—')}
                </td>

                <td class="px-4 py-3">
                    <div class="font-medium text-gray-800">
                        ${UI.escapeHtml(z.superviseur?.nom_complet || '—')}
                    </div>
                    <div class="text-xs text-gray-400">
                        ${UI.escapeHtml(z.succursale?.nom || 'Aucune succursale')}
                    </div>
                </td>

                <td class="px-4 py-3">
                    <span class="px-2 py-1 text-xs font-semibold rounded-full bg-indigo-50 text-indigo-700">
                        ${z.agents_dsa_count ?? z.agents_count ?? 0} agent(s)
                    </span>
                </td>

                <td class="px-4 py-3">
                    ${z.actif
                        ? `<span class="px-2 py-1 text-xs font-semibold rounded-full bg-emerald-50 text-emerald-700">Active</span>`
                        : `<span class="px-2 py-1 text-xs font-semibold rounded-full bg-gray-100 text-gray-600">Inactive</span>`
                    }
                </td>

                <td class="px-4 py-3 text-right whitespace-nowrap">

                    <button data-action="edit"
                            data-id="${z.id}"
                            title="Modifier"
                            class="px-2 py-1 text-xs text-indigo-600 bg-indigo-50 rounded hover:bg-indigo-100">
                        <i class="fas fa-edit"></i>
                    </button>

                    <button data-action="delete"
                            data-id="${z.id}"
                            data-name="${UI.escapeHtml(z.nom || '')}"
                            title="Supprimer"
                            class="px-2 py-1 text-xs text-red-600 bg-red-50 rounded hover:bg-red-100">
                        <i class="fas fa-trash"></i>
                    </button>

                </td>
            </tr>
        `).join('');
    }

    /**
     * Actions du tableau.
     */
    document.addEventListener('click', async e => {
        const btn = e.target.closest('[data-action]');

        if (!btn) return;

        const { action, id, name } = btn.dataset;

        if (action === 'edit') {
            return openEdit(id);
        }

        if (action === 'delete') {
            return confirmDelete(id, name);
        }
    });

    /**
     * Création.
     */
    async function openCreate() {
        $('#modal-title').textContent = 'Nouvelle zone';

        $('#zone-form').reset();
        $('#zone-id').value = '';
        $('#actif').checked = true;

        await loadSuperviseurs();

        UI.openModal('zone-modal');
    }

    /**
     * Modification.
     */
    async function openEdit(id) {
        const res = await API.get('/zones/' + id);

        if (!res.ok) {
            UI.toast('danger', 'Zone introuvable');
            return;
        }

        const z = res.data?.data;

        if (!z) {
            UI.toast('danger', 'Données de la zone indisponibles');
            return;
        }

        await loadSuperviseurs(z.superviseur_id);

        $('#modal-title').textContent = 'Modifier la zone';

        $('#zone-id').value = z.id;
        $('#code').value = z.code || '';
        $('#nom').value = z.nom || '';
        $('#ville').value = z.ville || '';
        $('#region').value = z.region || '';
        $('#rayon_km').value = z.rayon_km ?? '';
        $('#actif').checked = !!z.actif;

        $('#superviseur_id').value = z.superviseur_id || '';

        UI.openModal('zone-modal');
    }

    /**
     * Enregistrement.
     */
    $('#zone-form').addEventListener('submit', async e => {
        e.preventDefault();

        const id = $('#zone-id').value;
        const isEdit = !!id;

        const btn = $('#btn-save');

        const superviseurId = $('#superviseur_id').value;

        if (!superviseurId) {
            UI.toast('warning', 'Veuillez sélectionner un superviseur');
            return;
        }

        const superviseur = superviseurs.find(
            u => String(u.id) === String(superviseurId)
        );

        if (!superviseur || !superviseur.assignable) {
            UI.toast(
                'warning',
                'Ce superviseur doit être rattaché à une succursale avant de lui affecter une zone.'
            );
            return;
        }

        const payload = {
            code: $('#code').value.trim(),
            nom: $('#nom').value.trim(),
            ville: $('#ville').value.trim() || null,
            region: $('#region').value.trim() || null,
            superviseur_id: superviseurId,
            rayon_km: $('#rayon_km').value || null,
            actif: $('#actif').checked
        };

        UI.setLoading(btn, true);

        try {
            const res = isEdit
                ? await API.put('/zones/' + id, payload)
                : await API.post('/zones', payload);

            if (res.ok) {
                UI.toast(
                    'success',
                    isEdit ? 'Zone mise à jour avec succès' : 'Zone créée avec succès'
                );

                UI.closeModal('zone-modal');

                await loadZones(isEdit ? state.page : 1);

            } else {
                const errors = res.data?.errors || res.data?.error || res.data?.message;

                if (typeof errors === 'object' && errors !== null) {
                    UI.toast('danger', Object.values(errors).flat().join(' · '));
                } else {
                    UI.toast('danger', errors || 'Une erreur est survenue');
                }
            }

        } catch (error) {
            console.error(error);
            UI.toast('danger', 'Erreur de communication avec le serveur');
        } finally {
            UI.setLoading(btn, false);
        }
    });

    /**
     * Suppression.
     */
    function confirmDelete(id, name) {
        UI.confirm(
            `Supprimer la zone "${name}" ?`,
            async () => {
                const res = await API.delete('/zones/' + id);

                if (res.ok) {
                    UI.toast('success', 'Zone supprimée');
                    await loadZones(state.page);
                } else {
                    const errors = res.data?.errors || res.data?.error || res.data?.message;

                    UI.toast(
                        'danger',
                        typeof errors === 'object'
                            ? Object.values(errors).flat().join(' · ')
                            : errors || 'Impossible de supprimer cette zone'
                    );
                }
            },
            {
                title: 'Supprimer',
                confirmText: 'Supprimer'
            }
        );
    }

    /**
     * Recherche.
     */
    $('#search-input').addEventListener(
        'input',
        UI.debounce(e => {
            state.recherche = e.target.value.trim();
            loadZones(1);
        }, 400)
    );

    /**
     * Filtre actif/inactif.
     */
    $('#filter-actif').addEventListener('change', e => {
        state.actif = e.target.value;
        loadZones(1);
    });

    /**
     * Actualisation.
     */
    $('#btn-refresh').addEventListener('click', () => {
        loadZones(state.page);
    });

    /**
     * Nouvelle zone.
     */
    $('#btn-create').addEventListener('click', openCreate);

    /**
     * Fermeture du modal.
     */
    $$('[data-close-modal]').forEach(btn => {
        btn.addEventListener('click', () => {
            UI.closeModal('zone-modal');
        });
    });

    $('#zone-modal').addEventListener('click', e => {
        if (e.target.id === 'zone-modal') {
            UI.closeModal('zone-modal');
        }
    });

    init();

})();
