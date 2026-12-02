<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex">
    <title>Your monthly gift to {{ $organization->name }}</title>
    <meta name="theme-color" content="#1b2a78">
    <link rel="icon" type="image/png" href="/app-icons/favicon-64.png">
    @fonts
    @vite(['resources/css/app.css', 'resources/js/give-monthly.js'])
</head>
<body class="min-h-screen bg-mist text-ink antialiased">
    <header class="bg-brand-deep px-4 pb-20 pt-10 text-white">
        <div class="mx-auto max-w-md px-5 sm:px-6">
            <p class="text-[15px] text-brand-soft">Your monthly gift to</p>
            <h1 class="mt-1 text-[28px] font-bold leading-tight tracking-tight">{{ $organization->name }}</h1>
        </div>
    </header>

    <main class="mx-auto -mt-14 max-w-md px-4 pb-10">
        <section class="space-y-5 rounded-3xl bg-white p-5 shadow-[0_1px_3px_rgb(22_27_51/0.08)] sm:p-6">
            <dl class="grid grid-cols-2 gap-y-3 text-[15px]">
                <dt class="text-muted">Amount</dt>
                <dd class="text-right font-semibold">{{ $gift->amountForDisplay() }} a month</dd>
                <dt class="text-muted">Status</dt>
                <dd id="gift-status" class="text-right font-medium">
                    @if ($gift->status === 'active') Active @elseif ($gift->status === 'paused') <span class="text-brass-ink">Paused: please update your card</span> @else Cancelled @endif
                </dd>
                @if ($gift->status !== 'cancelled')
                    <dt class="text-muted">Next gift</dt>
                    <dd class="text-right">{{ $gift->status === 'active' ? $gift->next_charge_on->format('F j, Y') : 'After you update your card' }}</dd>
                    <dt class="text-muted">Card</dt>
                    <dd class="text-right">{{ $gift->savedCard?->label() ?? '—' }}</dd>
                @endif
                @if ($gift->dedication)
                    <dt class="text-muted">Dedication</dt>
                    <dd class="text-right">{{ $gift->dedication }}</dd>
                @endif
            </dl>

            <p id="manage-message" class="hidden rounded-xl px-3 py-2 text-sm" role="status"></p>

            @if ($config)
                <div id="manage" data-config="{{ json_encode($config) }}" class="space-y-4">
                    <details id="update-card" class="group" @if ($gift->status === 'paused') open @endif>
                        <summary class="cursor-pointer text-[15px] font-medium text-brand">Use a different card</summary>
                        <div class="mt-3 space-y-3">
                            <div id="card-fields" class="card-fields min-h-12 overflow-hidden rounded-xl border border-line bg-white px-4 py-3 focus-within:border-brand focus-within:ring-2 focus-within:ring-brand-soft">
                                <p class="text-sm text-muted">Loading the secure card form…</p>
                            </div>
                            <p id="card-error" class="hidden text-sm text-red-700" role="alert"></p>
                            <button id="save-card" type="button" disabled class="h-12 w-full rounded-xl bg-brand font-semibold text-white hover:bg-brand-deep disabled:opacity-50">Save card</button>
                        </div>
                    </details>
                    <button id="cancel-gift" type="button" class="h-12 w-full rounded-xl text-[15px] font-medium text-red-700 ring-1 ring-red-200 hover:bg-red-50">Cancel my monthly gift</button>
                </div>
            @endif
        </section>
    </main>
</body>
</html>
