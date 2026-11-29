<?php

use App\Http\Controllers\Api\AgentController;
use App\Http\Middleware\AgentToken;
use Illuminate\Support\Facades\Route;

// API de l'assistant (Claude) : lecture complète des dossiers et mise à jour du suivi. Jeton dans AGENT_API_TOKEN.
Route::middleware([AgentToken::class, 'throttle:240,1'])->prefix('agent')->name('agent.')->controller(AgentController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('dossiers', 'dossiers')->name('dossiers');
    Route::get('dossiers/{dossier}', 'dossier')->name('dossier');
    Route::patch('dossiers/{dossier}', 'updateDossier')->name('dossier.update');
    Route::post('dossiers/{dossier}/notes', 'addNote')->name('dossier.note');
    Route::post('dossiers/{dossier}/depot', 'deposit')->name('dossier.deposit');
    Route::post('dossiers/{dossier}/documents', 'addDocument')->name('dossier.document');
    Route::get('clients', 'clients')->name('clients');
    Route::get('clients/{client}', 'client')->whereNumber('client')->name('client');
    Route::patch('clients/{client}', 'updateClient')->whereNumber('client')->name('client.update');
    Route::get('documents/{document}/fichier', 'download')->whereNumber('document')->name('document.download');
});
