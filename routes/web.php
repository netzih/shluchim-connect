<?php

use App\Http\Controllers\GiveController;
use App\Http\Controllers\InboxSessionController;
use App\Http\Controllers\MonthlyGiftController;
use App\Http\Controllers\SignupRequestController;
use App\Http\Controllers\VoicemailAudioController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'landing')->name('home');
Route::post('/get-started', [SignupRequestController::class, 'store'])->middleware('throttle:5,1')->name('signup.store');

Route::post('/app/session', [InboxSessionController::class, 'store'])->middleware('throttle:10,1')->name('inbox.login');
Route::delete('/app/session', [InboxSessionController::class, 'destroy'])->name('inbox.logout');
Route::view('/app/{path?}', 'inbox')->where('path', '.*')->name('inbox');

Route::get('/voicemails/{voicemail}/audio', VoicemailAudioController::class)
    ->middleware('auth:web,sanctum')
    ->name('voicemails.audio');

Route::get('/give/{organization:slug}', [GiveController::class, 'show'])->name('give.show');
Route::post('/give/{organization:slug}', [GiveController::class, 'store'])->middleware('throttle:10,1')->name('give.store');
Route::get('/give/{organization:slug}/monthly/{token}', [MonthlyGiftController::class, 'show'])->name('give.monthly');
Route::post('/give/{organization:slug}/monthly/{token}/card', [MonthlyGiftController::class, 'updateCard'])->middleware('throttle:6,1')->name('give.monthly.card');
Route::post('/give/{organization:slug}/monthly/{token}/cancel', [MonthlyGiftController::class, 'cancel'])->middleware('throttle:6,1')->name('give.monthly.cancel');
