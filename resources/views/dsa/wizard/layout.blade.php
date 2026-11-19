<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>DSA — Nouvelle souscription</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <style>[x-cloak] { display: none !important; }</style>
</head>
<body class="bg-slate-100 min-h-screen antialiased" x-data="wizardShell()" x-init="init()">

    {{-- Garde : redirection si pas de token --}}
    <template x-if="!token">
        <div class="max-w-md mx-auto mt-20 p-6 bg-white rounded-xl shadow">
            <p class="text-rose-600 font-medium">Session expirée.</p>
            <a href="/login" class="mt-3 inline-block text-indigo-600 underline">Se reconnecter</a>
        </div>
    </template>

    <template x-if="token">
        <div>
            <header class="bg-white shadow-sm border-b border-slate-200">
                <div class="max-w-4xl mx-auto px-4 py-3 flex items-center justify-between">
                    <h1 class="text-lg font-semibold text-slate-800">
                        DSA · Nouvelle souscription
                    </h1>
                    <span class="text-xs text-slate-500" x-text="user?.nom_complet ?? ''"></span>
                </div>
            </header>

            <main class="max-w-4xl mx-auto px-4 py-6">
                @yield('content')
            </main>
        </div>
    </template>

    <script>
        // ── Constantes injectées par Blade
        window.APP_BASE = @json(rtrim(config('app.url'), '/'));
        window.API_BASE = window.APP_BASE + '/api';

        // ── Helper API centralisé (Bearer token + JSON)
        window.DSA_API = {
            getToken() {
                return localStorage.getItem('auth_token');
            },
            headers(json = true) {
                const h = {
                    'Accept': 'application/json',
                    'Authorization': 'Bearer ' + this.getToken(),
                };
                if (json) h['Content-Type'] = 'application/json';
                return h;
            },
            async get(url) {
                const res = await fetch(window.API_BASE + url, { headers: this.headers() });
                const data = await res.json().catch(() => ({}));
                if (!res.ok) throw data;
                return data;
            },
            async post(url, body, isForm = false) {
                const res = await fetch(window.API_BASE + url, {
                    method: 'POST',
                    headers: this.headers(!isForm),
                    body: isForm ? body : JSON.stringify(body),
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok) throw data;
                return data;
            },
            async put(url, body, isForm = false) {
                const res = await fetch(window.API_BASE + url, {
                    method: 'PUT',
                    headers: this.headers(!isForm),
                    body: isForm ? body : JSON.stringify(body),
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok) throw data;
                return data;
            },
        };

        // ── Shell Alpine : charge l'utilisateur connecté
        function wizardShell() {
            return {
                token: null,
                user: null,
                async init() {
                    this.token = localStorage.getItem('auth_token');
                    if (!this.token) return;
                    try {
                        const me = await window.DSA_API.get('/auth/me');
                        this.user = me.data ?? me.user ?? me;
                    } catch (e) {
                        localStorage.removeItem('auth_token');
                        this.token = null;
                    }
                },
            };
        }
    </script>
    @stack('scripts')
</body>
</html>