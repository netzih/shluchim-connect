<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#1b2a78">
    <title>Give to {{ $organization->name }}</title>
    <link rel="icon" type="image/png" href="/app-icons/favicon-64.png">
    @fonts
    @vite(['resources/css/app.css', 'resources/js/give.js'])
</head>
<body class="min-h-screen bg-mist text-ink antialiased">
    <header class="bg-brand-deep px-4 pb-20 pt-10 text-white">
        <div class="mx-auto max-w-md px-5 sm:px-6">
            <p class="text-[15px] text-brand-soft">Give to</p>
            <h1 class="mt-1 text-[28px] font-bold leading-tight tracking-tight">{{ $organization->name }}</h1>
        </div>
    </header>

    <main class="mx-auto -mt-14 max-w-md px-4 pb-10">
        <form id="give-form" class="space-y-6 rounded-3xl bg-white p-5 shadow-[0_1px_3px_rgb(22_27_51/0.08)] sm:p-6" novalidate
              data-config="{{ json_encode($config) }}">
            <fieldset class="space-y-3">
                <legend class="mb-3 text-[15px] font-semibold">Amount</legend>
                <div class="grid grid-cols-3 gap-2">
                    @foreach ($amounts as $amount)
                        <button type="button" data-amount="{{ $amount }}"
                                class="amount-choice h-14 rounded-xl border border-line text-lg font-semibold transition hover:border-brand aria-pressed:border-brand aria-pressed:bg-brand-soft aria-pressed:ring-1 aria-pressed:ring-brand aria-pressed:text-brand-deep"
                                aria-pressed="{{ $presetAmount == $amount ? 'true' : 'false' }}">${{ number_format($amount) }}</button>
                    @endforeach
                    <label class="relative col-span-3 block">
                        <span class="sr-only">Other amount</span>
                        <span class="pointer-events-none absolute inset-y-0 left-4 flex items-center text-lg text-muted">$</span>
                        <input id="other-amount" type="number" inputmode="decimal" min="1" step="0.01" placeholder="Other amount"
                               value="{{ $presetAmount && ! in_array((int) $presetAmount, $amounts, true) ? $presetAmount : '' }}"
                               class="h-14 w-full rounded-xl border border-line pl-8 pr-4 text-lg placeholder:text-muted focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand-soft">
                    </label>
                </div>

                <div class="grid grid-cols-2 gap-1 rounded-xl bg-mist p-1" role="group" aria-label="How often">
                    <button type="button" data-frequency="once" aria-pressed="true"
                            class="frequency-choice h-10 rounded-lg text-[15px] text-muted aria-pressed:bg-white aria-pressed:font-semibold aria-pressed:text-ink aria-pressed:shadow-sm">One time</button>
                    <button type="button" data-frequency="monthly" aria-pressed="false"
                            class="frequency-choice h-10 rounded-lg text-[15px] text-muted aria-pressed:bg-white aria-pressed:font-semibold aria-pressed:text-ink aria-pressed:shadow-sm">Monthly</button>
                </div>
                <p id="monthly-note" class="hidden text-[13px] text-muted">Charged today and on the same day each month. Change your card or cancel anytime with the link in your receipt.</p>
            </fieldset>

            <div class="grid gap-4">
                <label class="block">
                    <span class="mb-1.5 block text-sm font-medium">Full name</span>
                    <input name="name" autocomplete="name" required maxlength="120" class="h-12 w-full rounded-xl border border-line px-4 text-base focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand-soft">
                </label>
                <label class="block">
                    <span class="mb-1.5 block text-sm font-medium">Email for your receipt</span>
                    <input name="email" type="email" autocomplete="email" required maxlength="190" class="h-12 w-full rounded-xl border border-line px-4 text-base focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand-soft">
                </label>
                <details class="group">
                    <summary class="cursor-pointer text-[15px] font-medium text-brand">Add a dedication</summary>
                    <label class="mt-2 block">
                        <span class="sr-only">Dedication</span>
                        <input name="dedication" maxlength="200" placeholder="In honor of… / In memory of…" class="h-12 w-full rounded-xl border border-line px-4 text-base placeholder:text-muted focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand-soft">
                    </label>
                </details>
            </div>

            <div id="wallet-section" class="hidden">
                <div id="wallet-buttons"></div>
                <div class="mt-5 flex items-center gap-3 text-[13px] text-muted">
                    <span class="h-px flex-1 bg-line"></span>or pay by card<span class="h-px flex-1 bg-line"></span>
                </div>
            </div>

            <div>
                <span class="mb-1.5 block text-sm font-medium">Card</span>
                <div id="card-fields" class="card-fields min-h-12 overflow-hidden rounded-xl border border-line bg-white px-4 py-3 focus-within:border-brand focus-within:ring-2 focus-within:ring-brand-soft">
                    <p class="text-sm text-muted">Loading the secure card form…</p>
                </div>
                <p id="card-error" class="mt-1.5 hidden text-sm text-red-700" role="alert"></p>
            </div>

            @if ($savePhoneEnding)
                <label id="save-card" class="flex items-start gap-3 text-[15px]">
                    <input type="checkbox" name="save_card" class="mt-0.5 h-5 w-5 shrink-0 accent-brand">
                    <span>Save this card so I can give again by texting <strong>GIVE</strong> and an amount from my phone ending {{ $savePhoneEnding }}. <span class="text-muted">Msg &amp; data rates may apply. Reply STOP to opt out.</span></span>
                </label>
            @endif

            <p id="form-message" class="hidden rounded-xl px-3 py-2 text-sm" role="status"></p>

            <div class="space-y-3">
                <button id="give-button" type="submit" class="h-14 w-full rounded-2xl bg-brand text-lg font-semibold text-white transition hover:bg-brand-deep disabled:opacity-50" disabled>
                    Give
                </button>
                <p class="text-center text-[13px] text-muted">We email your receipt. Your card goes straight to our payment processor and is never stored by us.</p>
            </div>
        </form>

        <div id="thank-you" class="hidden rounded-3xl bg-white p-8 text-center shadow-[0_1px_3px_rgb(22_27_51/0.08)]">
            <span class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-brass-soft text-brass-ink">
                <svg viewBox="0 0 24 24" class="h-7 w-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.8 8.6a5 5 0 0 0-8.8-3.2 5 5 0 0 0-8.8 3.2c0 5.4 8.8 11 8.8 11s8.8-5.6 8.8-11z"/></svg>
            </span>
            <h2 class="mt-4 text-2xl font-bold">Thank you!</h2>
            <p id="thank-you-message" class="mt-2 text-[15px] text-muted"></p>
        </div>
    </main>
</body>
</html>
