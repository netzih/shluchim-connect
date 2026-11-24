<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex">
    <title>Give to {{ $organization->name }}</title>
    <link rel="icon" type="image/png" href="/app-icons/favicon-64.png">
    @vite(['resources/css/app.css', 'resources/js/give.js'])
</head>
<body class="min-h-screen bg-slate-50 text-slate-900 antialiased">
    <main class="mx-auto max-w-md px-4 py-8">
        <header class="mb-6 text-center">
            <p class="text-sm font-medium uppercase tracking-wide text-blue-600">Make a gift</p>
            <h1 class="mt-1 text-2xl font-semibold">{{ $organization->name }}</h1>
        </header>

        <form id="give-form" class="space-y-5 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200" novalidate
              data-config="{{ json_encode($config) }}">
            <fieldset>
                <legend class="mb-2 text-sm font-medium text-slate-700">Amount</legend>
                <div class="grid grid-cols-3 gap-2">
                    @foreach ($amounts as $amount)
                        <button type="button" data-amount="{{ $amount }}"
                                class="amount-choice rounded-xl border border-slate-300 px-3 py-3 text-lg font-semibold transition hover:border-blue-500 aria-pressed:border-blue-600 aria-pressed:bg-blue-600 aria-pressed:text-white"
                                aria-pressed="{{ $presetAmount == $amount ? 'true' : 'false' }}">${{ number_format($amount) }}</button>
                    @endforeach
                    <label class="relative col-span-3 block">
                        <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-slate-500">$</span>
                        <input id="other-amount" type="number" inputmode="decimal" min="1" step="0.01" placeholder="Other amount"
                               value="{{ $presetAmount && ! in_array((int) $presetAmount, $amounts, true) ? $presetAmount : '' }}"
                               class="w-full rounded-xl border border-slate-300 py-3 pl-7 pr-3 text-lg focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-200">
                    </label>
                </div>
            </fieldset>

            <div>
                <div class="grid grid-cols-2 gap-1 rounded-xl bg-slate-100 p-1">
                    <button type="button" data-frequency="once" aria-pressed="true"
                            class="frequency-choice rounded-lg px-3 py-2 text-sm font-medium text-slate-600 aria-pressed:bg-white aria-pressed:text-slate-900 aria-pressed:shadow-sm">One time</button>
                    <button type="button" data-frequency="monthly" aria-pressed="false"
                            class="frequency-choice rounded-lg px-3 py-2 text-sm font-medium text-slate-600 aria-pressed:bg-white aria-pressed:text-slate-900 aria-pressed:shadow-sm">Monthly</button>
                </div>
                <p id="monthly-note" class="mt-2 hidden text-xs text-slate-500">Charged today and on the same day each month. Change your card or cancel anytime with the link in your receipt.</p>
            </div>

            <div class="grid gap-3">
                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-slate-700">Full name</span>
                    <input name="name" autocomplete="name" required maxlength="120" class="w-full rounded-xl border border-slate-300 px-3 py-3 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-200">
                </label>
                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-slate-700">Email <span class="font-normal text-slate-500">(for your receipt)</span></span>
                    <input name="email" type="email" autocomplete="email" required maxlength="190" class="w-full rounded-xl border border-slate-300 px-3 py-3 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-200">
                </label>
                <details class="group">
                    <summary class="cursor-pointer text-sm font-medium text-blue-600">Dedicate this gift</summary>
                    <input name="dedication" maxlength="200" placeholder="In honor of… / In memory of…" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-200">
                </details>
            </div>

            <div id="wallet-section" class="hidden">
                <div id="wallet-buttons"></div>
                <div class="mt-4 flex items-center gap-3 text-xs text-slate-400">
                    <span class="h-px flex-1 bg-slate-200"></span>or pay with a card<span class="h-px flex-1 bg-slate-200"></span>
                </div>
            </div>

            <div>
                <span class="mb-1 block text-sm font-medium text-slate-700">Card</span>
                <div id="card-fields" class="card-fields min-h-12 overflow-hidden rounded-xl border border-slate-300 bg-white px-3 py-3 focus-within:border-blue-500 focus-within:ring-2 focus-within:ring-blue-200">
                    <p class="text-sm text-slate-400">Loading secure card form…</p>
                </div>
                <p id="card-error" class="mt-1 hidden text-sm text-red-600" role="alert"></p>
            </div>

            @if ($savePhoneEnding)
                <label id="save-card" class="flex items-start gap-3 text-sm text-slate-700">
                    <input type="checkbox" name="save_card" class="mt-0.5 h-5 w-5 accent-blue-600">
                    <span>Save this card so I can give again by texting <strong>GIVE</strong> and an amount from my phone ending {{ $savePhoneEnding }}.</span>
                </label>
            @endif

            <p id="form-message" class="hidden rounded-xl px-3 py-2 text-sm" role="status"></p>

            <button id="give-button" type="submit" class="w-full rounded-xl bg-blue-600 px-4 py-3.5 text-lg font-semibold text-white transition hover:bg-blue-700 disabled:opacity-50" disabled>
                Give
            </button>
            <p class="text-center text-xs text-slate-500">Your card details go straight to our payment processor and are never stored by us.</p>
        </form>

        <div id="thank-you" class="hidden rounded-2xl bg-white p-6 text-center shadow-sm ring-1 ring-slate-200">
            <p class="text-4xl">💝</p>
            <h2 class="mt-2 text-xl font-semibold">Thank you!</h2>
            <p id="thank-you-message" class="mt-2 text-slate-600"></p>
        </div>
    </main>
</body>
</html>
