<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Souscription\WizardController;

// ============================================================
// AUTHENTIFICATION (pages HTML)
// ============================================================
Route::get('/login', fn () => view('auth.login'))->name('login');
Route::get('/forgot-password', fn () => view('auth.forgot-password'))->name('password.request');
Route::get('/reset-password/{token}', fn ($token) => view('auth.reset-password', [
    'token' => $token,
    'email' => request('email', ''),
]))->name('password.reset');
Route::get('/verify-email-code', fn () => view('auth.verify-email-code'))->name('2fa.verify');

// ============================================================
// DASHBOARD & ADMINISTRATION
// (protection côté JS : le middleware auth n'est pas appliqué)
// ============================================================
Route::get('/dashboard', fn () => view('dashboard'))->name('dashboard');

Route::get('/utilisateurs', fn () => view('utilisateurs.index'))->name('utilisateurs.index');
Route::get('/roles', fn () => view('roles.index'))->name('roles.index');
Route::get('/permissions', fn () => view('permissions.index'))->name('permissions.index');

// ============================================================
// AGENTS / ZONES / RÉFÉRENTIEL DSA
// ============================================================
Route::get('/agents', fn () => view('agents.index'))->name('agents.index');
Route::get('/zones', fn () => view('zones.index'))->name('zones.index');

Route::get('/produits-dsa', fn () => view('produits_dsa.index'))->name('produits_dsa.index');
Route::get('/partenaires', fn () => view('partenaires.index'))->name('partenaires.index');
Route::get('/regles-kyc', fn () => view('regles_kyc.index'))->name('regles-kyc.index');
Route::get('/succursales', fn () => view('succursales.index'))->name('succursales.index');
Route::get('/clients-dsa', fn () => view('clients_dsa.index'))->name('clients_dsa.index');
Route::get('/objectifs', fn () => view('objectifs.index'))->name('objectifs.index');

// ============================================================
// KYC
// ============================================================
Route::get('/kyc-dossiers', fn () => view('kyc.index'))->name('kyc.index');
Route::get('/kyc-dossiers/{id}', fn ($id) => view('kyc.dossier', ['demandeId' => (int) $id]))
    ->whereNumber('id')
    ->name('kyc.dossier');

Route::get('/demandes', fn () => view('demandes.index'))->name('demandes.index');

// ============================================================
// CAMPAGNES / OBJECTIFS
// ============================================================
Route::get('/campagnes', fn () => view('campagnes.index'))->name('campagnes.index');

Route::get('/objectifs-agent/{campagneId}/{agentId}', fn ($campagneId, $agentId) => view('objectifs.agent', [
    'campagneId' => (int) $campagneId,
    'agentId'    => (int) $agentId,
]))->whereNumber('campagneId')->whereNumber('agentId')->name('objectifs.agent');

Route::get('/campagnes/{id}/objectifs-agents', fn ($id) => view('campagnes.objectifs_agents', [
    'campagneId' => (int) $id,
]))->whereNumber('id')->name('campagnes.objectifs-agents');

Route::get('/campagnes/{id}/objectifs-mesurables', fn ($id) => view('campagnes.objectifs_mesurables', [
    'campagneId' => (int) $id,
]))->whereNumber('id')->name('campagnes.objectifs-mesurables');

// ============================================================
// SOUSCRIPTIONS (wizard — /souscriptions + /souscriptions/suivi)
// ============================================================
Route::prefix('souscriptions')->name('souscriptions.')->group(function () {
    Route::get('/',      [WizardController::class, 'index'])->name('index');
    Route::get('/suivi', [WizardController::class, 'suivi'])->name('suivi');
});

// ============================================================
// STOCK / ACTIVATIONS / LIVRAISONS (POS)
// ============================================================
Route::get('/stock-dsa', fn () => view('stock_dsa.index'))->name('stock_dsa.index');
Route::get('/activations-sim', fn () => view('activations_sim.index'))->name('activations_sim.index');
Route::get('/livraisons', fn () => view('livraisons.index'))->name('livraisons.index');

// ============================================================
// DSA — COMMANDES & LIVRAISONS (pages Blade dédiées)
// ============================================================
Route::prefix('dsa')->name('dsa.')->group(function () {
    Route::view('commandes', 'dsa.commandes')->name('commandes');
    Route::view('commandes/nouvelle', 'dsa.souscription')->name('souscription');
    Route::view('livraisons', 'dsa.livraisons')->name('livraisons');
});