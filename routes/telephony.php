<?php

/*
 * Webhooks from each organization's own phone provider. The {provider} segment (twilio or telnyx) must match the
 * organization's provider; ValidateProviderSignature checks that and the request signature. Twilio URLs are
 * unchanged from before Telnyx support, e.g. /twilio/{uuid}/voice/incoming.
 */

use App\Http\Controllers\Telephony\BrowserCallController;
use App\Http\Controllers\Telephony\DonateCallController;
use App\Http\Controllers\Telephony\OutboundCallController;
use App\Http\Controllers\Telephony\RecordingController;
use App\Http\Controllers\Telephony\VoiceController;
use App\Http\Controllers\Telnyx\MessagingController;
use App\Http\Controllers\Twilio\SmsController;
use Illuminate\Support\Facades\Route;

Route::prefix('{provider}/{organization}/voice')
    ->name('voice.')
    ->controller(VoiceController::class)
    ->group(function () {
        Route::post('incoming', 'incoming')->name('incoming');
        Route::post('menu', 'menu')->name('menu');
        Route::post('after-hours-key', 'afterHoursKey')->name('after-hours-key');
        Route::post('whisper', 'whisper')->name('whisper');
        Route::post('whisper-accept', 'whisperAccept')->name('whisper-accept');
        Route::post('dial-done', 'dialDone')->name('dial-done');
        Route::post('voicemail', 'voicemail')->name('voicemail');
        Route::post('voicemail-done', 'voicemailDone')->name('voicemail-done');
        Route::post('recording', 'recording')->name('recording');
        Route::post('transcription', 'transcription')->name('transcription');
        Route::post('status', 'status')->name('status');
        Route::post('preview', 'preview')->name('preview');
    });

Route::prefix('{provider}/{organization}/donate')
    ->name('donate.')
    ->controller(DonateCallController::class)
    ->group(function () {
        Route::post('start', 'start')->name('start');
        Route::post('choice', 'choice')->name('choice');
        Route::post('amount', 'amount')->name('amount');
        Route::post('confirm', 'confirm')->name('confirm');
        Route::post('paid', 'paid')->name('paid');
    });

Route::prefix('{provider}/{organization}/outbound/{call}')
    ->name('outbound.')
    ->controller(OutboundCallController::class)
    ->scopeBindings()
    ->group(function () {
        Route::post('answer', 'answer')->name('answer');
        Route::post('connect', 'connect')->name('connect');
        Route::post('done', 'done')->name('done');
        Route::post('status', 'status')->name('status');
    });

Route::prefix('{provider}/{organization}/browser')
    ->name('browser.')
    ->controller(BrowserCallController::class)
    ->group(function () {
        Route::post('connect', 'connect')->name('connect');
        Route::post('status', 'status')->name('status');
    });

Route::prefix('{provider}/{organization}/sms')
    ->where(['provider' => 'twilio'])
    ->name('sms.')
    ->controller(SmsController::class)
    ->group(function () {
        Route::post('incoming', 'incoming')->name('incoming');
        Route::post('status', 'status')->name('status');
    });

Route::prefix('{provider}/{organization}/record/{slot}')
    ->name('record.')
    ->controller(RecordingController::class)
    ->group(function () {
        Route::post('start', 'start')->name('start');
        Route::post('done', 'done')->name('done');
        Route::post('confirm', 'confirm')->name('confirm');
    });

/*
 * Telnyx texting events (incoming texts and delivery updates) arrive as JSON at one URL.
 */
Route::post('{provider}/{organization}/messaging', MessagingController::class)
    ->where(['provider' => 'telnyx'])
    ->name('messaging');
