<?php

use App\Http\Controllers\GiveController;
use App\Http\Controllers\InboxSessionController;
use App\Http\Controllers\VoicemailAudioController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/app');

Route::post('/app/session', [InboxSessionController::class, 'store'])->middleware('throttle:10,1')->name('inbox.login');
Route::delete('/app/session', [InboxSessionController::class, 'destroy'])->name('inbox.logout');
Route::view('/app/{path?}', 'inbox')->where('path', '.*')->name('inbox');

Route::get('/voicemails/{voicemail}/audio', VoicemailAudioController::class)
    ->middleware('auth:web,sanctum')
    ->name('voicemails.audio');

Route::get('/give/{organization:slug}', [GiveController::class, 'show'])->name('give.show');
Route::post('/give/{organization:slug}', [GiveController::class, 'store'])->middleware('throttle:10,1')->name('give.store');
