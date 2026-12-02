<?php

namespace App\Http\Controllers;

use App\Models\SignupRequest;
use App\Notifications\SignupRequested;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * The "Get started" form on the landing page. Every request is saved, and emailed when an address is set.
 */
class SignupRequestController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        // Bots fill every field, including this hidden one; people never see it.
        if (filled($request->input('website'))) {
            return redirect()->to(route('home').'#start')->with('signup', 'sent');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'chabad_house' => ['required', 'string', 'max:160'],
            'city' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['required', 'email', 'max:190'],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        $signup = SignupRequest::create([
            ...$validated,
            'phone' => filled($validated['phone'] ?? null) ? (PhoneNumber::toE164($validated['phone']) ?? $validated['phone']) : null,
        ]);

        $recipient = config('services.connect.signup_email');

        if ($recipient) {
            Notification::route('mail', $recipient)->notify(new SignupRequested($signup));
        } else {
            Log::warning('A Connect sign-up came in, but SIGNUP_EMAIL is not set.', ['signup_request_id' => $signup->id]);
        }

        return redirect()->to(route('home').'#start')->with('signup', 'sent');
    }
}
