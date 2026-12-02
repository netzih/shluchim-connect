<?php

use App\Http\Controllers\Api\V1\CallController;
use App\Http\Controllers\Api\V1\ConversationController;
use App\Http\Controllers\Api\V1\EmailAlertController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\MessageMediaController;
use App\Http\Controllers\Api\V1\MissedCallController;
use App\Http\Controllers\Api\V1\PushSubscriptionController;
use App\Http\Controllers\Api\V1\SavedReplyController;
use App\Http\Controllers\Api\V1\VoicemailController;
use App\Http\Controllers\Api\V1\VoiceTokenController;
use App\Http\Middleware\EnsureOrganizationMember;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->middleware('auth:sanctum')->group(function () {
    Route::get('me', [MeController::class, 'show'])->name('me');
    Route::patch('me', [MeController::class, 'update'])->name('me.update');

    Route::get('push-subscription', [PushSubscriptionController::class, 'show'])->name('push.show');
    Route::put('push-subscription', [PushSubscriptionController::class, 'store'])->name('push.store');
    Route::delete('push-subscription', [PushSubscriptionController::class, 'destroy'])->name('push.destroy');
    Route::post('push-subscription/test', [PushSubscriptionController::class, 'test'])->middleware('throttle:6,1')->name('push.test');

    Route::prefix('organizations/{organization:slug}')
        ->middleware(EnsureOrganizationMember::class)
        ->scopeBindings()
        ->group(function () {
            Route::get('conversations', [ConversationController::class, 'index'])->name('conversations.index');
            Route::get('conversations/{conversation}', [ConversationController::class, 'show'])->name('conversations.show');
            Route::patch('conversations/{conversation}', [ConversationController::class, 'update'])->name('conversations.update');
            Route::post('conversations/{conversation}/messages', [ConversationController::class, 'reply'])->name('conversations.reply');
            Route::post('conversations/{conversation}/read', [ConversationController::class, 'read'])->name('conversations.read');
            Route::post('conversations/{conversation}/block', [ConversationController::class, 'block'])->name('conversations.block');
            Route::delete('conversations/{conversation}/block', [ConversationController::class, 'unblock'])->name('conversations.unblock');
            Route::post('conversations/{conversation}/notes', [ConversationController::class, 'storeNote'])->name('conversations.notes.store');
            Route::delete('conversations/{conversation}/notes/{note}', [ConversationController::class, 'destroyNote'])->name('conversations.notes.destroy');
            Route::post('conversations/{conversation}/rematch', [ConversationController::class, 'rematch'])->name('conversations.rematch');
            Route::get('conversations/{conversation}/contact-candidates', [ConversationController::class, 'contactCandidates'])->name('conversations.contact-candidates');
            Route::post('conversations/{conversation}/contact', [ConversationController::class, 'chooseContact'])->name('conversations.contact');
            Route::post('conversations/{conversation}/crm-contact', [ConversationController::class, 'createContact'])->name('conversations.create-contact');
            Route::get('voicemails', [VoicemailController::class, 'index'])->name('voicemails.index');
            Route::get('saved-replies', [SavedReplyController::class, 'index'])->name('saved-replies.index');
            Route::get('missed-calls', [MissedCallController::class, 'index'])->name('missed-calls.index');
            Route::post('missed-calls/clear', [MissedCallController::class, 'clear'])->name('missed-calls.clear');
            Route::patch('email-alerts', EmailAlertController::class)->name('email-alerts');
            Route::post('calls', [CallController::class, 'store'])->middleware('throttle:10,1')->name('calls.store');
            Route::post('voice-token', VoiceTokenController::class)->middleware('throttle:20,1')->name('voice-token');
            Route::get('messages/{message}/media/{index}', MessageMediaController::class)->whereNumber('index')->name('messages.media');
        });
});
