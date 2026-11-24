<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex">
    <title>Your monthly gift to {{ $organization->name }}</title>
    <link rel="icon" type="image/png" href="/app-icons/favicon-64.png">
    @vite(['resources/css/app.css', 'resources/js/give-monthly.js'])
</head>
<body class="min-h-screen bg-slate-50 text-slate-900 antialiased">
    <main class="mx-auto max-w-md px-4 py-8">
        <header class="mb-6 text-center">
            <p class="text-sm font-medium uppercase tracking-wide text-blue-600">Your monthly gift</p>
            <h1 class="mt-1 text-2xl font-semibold">{{ $organization->name }}</h1>
        </header>

        <section class="space-y-4 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200">
            <dl class="grid grid-cols-2 gap-y-2 text-sm">
                <dt class="text-slate-500">Amount</dt>
                <dd class="text-right font-semibold">{{ $gift->amountForDisplay() }} a month</dd>
                <dt class="text-slate-500">Status</dt>
                <dd id="gift-status" class="text-right font-medium">
                    @if ($gift->status === 'active') Active @elseif ($gift->status === 'paused') <span class="text-amber-700">Paused: please update your card</span> @else Cancelled @endif
                </dd>
                @if ($gift->status !== 'cancelled')
                    <dt class="text-slate-500">Next gift</dt>
                    <dd class="text-right">{{ $gift->status === 'active' ? $gift->next_charge_on->format('F j, Y') : 'After you update your card' }}</dd>
                    <dt class="text-slate-500">Card</dt>
                    <dd class="text-right">{{ $gift->savedCard?->label() ?? '—' }}</dd>
                @endif
                @if ($gift->dedication)
                    <dt class="text-slate-500">Dedication</dt>
                    <dd class="text-right">{{ $gift->dedication }}</dd>
                @endif
            </dl>

            <p id="manage-message" class="hidden rounded-xl px-3 py-2 text-sm" role="status"></p>

            @if ($config)
                <div id="manage" data-config="{{ json_encode($config) }}" class="space-y-4">
                    <details id="update-card" class="group" @if ($gift->status === 'paused') open @endif>
                        <summary class="cursor-pointer font-medium text-blue-600">Use a different card</summary>
                        <div class="mt-3 space-y-3">
                            <div id="card-fields" class="card-fields min-h-12 overflow-hidden rounded-xl border border-slate-300 bg-white px-3 py-3 focus-within:border-blue-500 focus-within:ring-2 focus-within:ring-blue-200">
                                <p class="text-sm text-slate-400">Loading secure card form…</p>
                            </div>
                            <p id="card-error" class="hidden text-sm text-red-600" role="alert"></p>
                            <button id="save-card" type="button" disabled class="w-full rounded-xl bg-blue-600 px-4 py-3 font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Save card</button>
                        </div>
                    </details>
                    <button id="cancel-gift" type="button" class="w-full rounded-xl px-4 py-3 text-sm font-medium text-red-600 ring-1 ring-red-200 hover:bg-red-50">Cancel my monthly gift</button>
                </div>
            @endif
        </section>
    </main>
</body>
</html>
