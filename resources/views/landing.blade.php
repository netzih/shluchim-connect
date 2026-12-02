<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#1b2a78">
    <title>Shluchim Connect: the phone line for your Chabad house</title>
    <meta name="description" content="One number for your Chabad house. A phone menu that rings the right person, a shared texting inbox, voicemail with transcripts, and gifts by text or phone.">
    <link rel="icon" type="image/png" href="/app-icons/favicon-64.png">
    <link rel="apple-touch-icon" href="/app-icons/apple-touch-icon.png">
    @fonts
    @vite(['resources/css/app.css'])
</head>
<body class="bg-white text-ink antialiased">
    @php
        $mark = '<svg viewBox="0 0 96 96" class="h-9 w-9 shrink-0" aria-hidden="true"><rect width="96" height="96" rx="22" fill="#2c44b8"/><path d="M24 30c0-4.4 3.6-8 8-8h32c4.4 0 8 3.6 8 8v24c0 4.4-3.6 8-8 8H44l-12 10V62c-4.4 0-8-3.6-8-8z" fill="#fff"/><path d="M40 31.5c1.2-1.2 3.2-1.1 4.3.2l2.6 3.1c.9 1.1.9 2.7-.1 3.8l-1.4 1.5c1.3 2.6 3.4 4.7 6 6l1.5-1.4c1.1-1 2.7-1 3.8-.1l3.1 2.6c1.3 1.1 1.4 3.1.2 4.3l-1.6 1.6c-1.6 1.6-4 2.1-6.1 1.2-6.4-2.7-11.5-7.8-14.2-14.2-.9-2.1-.4-4.5 1.2-6.1z" fill="#2c44b8"/><circle cx="72" cy="24" r="9" fill="#d9a441" stroke="#2c44b8" stroke-width="4"/></svg>';
        $field = 'h-12 w-full rounded-xl border border-white/25 bg-white/10 px-4 text-base text-white placeholder:text-white/60 focus:border-brass focus:outline-none focus:ring-2 focus:ring-brass/40';
    @endphp

    <div class="bg-brand-deep text-white">
        <header class="mx-auto flex max-w-6xl flex-wrap items-center gap-x-7 gap-y-3 px-6 py-5">
            <a href="{{ route('home') }}" class="mr-auto flex items-center gap-2.5 text-lg font-semibold">
                {!! $mark !!}
                Shluchim Connect
            </a>
            <nav aria-label="Main" class="flex flex-wrap items-center gap-x-6 gap-y-2 text-[15px]">
                <a href="#callers" class="hidden text-brand-soft hover:text-white sm:inline">Phone menu</a>
                <a href="#inbox" class="hidden text-brand-soft hover:text-white sm:inline">Inbox</a>
                <a href="#gifts" class="hidden text-brand-soft hover:text-white sm:inline">Gifts</a>
                <a href="#start" class="hidden text-brand-soft hover:text-white sm:inline">Get started</a>
                <a href="/app" class="font-medium text-white">Sign in</a>
            </nav>
        </header>

        <section class="mx-auto flex max-w-6xl flex-wrap items-center gap-14 px-6 pb-24 pt-14">
            <div class="min-w-0 flex-[1_1_440px] space-y-6">
                <h1 class="max-w-[13ch] text-5xl font-bold leading-[1.03] tracking-tight sm:text-6xl">Every call to your Chabad house, answered.</h1>
                <p class="max-w-xl text-xl leading-relaxed text-brand-soft">One number for your Chabad house. Callers press a key to reach the right person on their cell. Texts and voicemails land in one inbox your whole team shares, and supporters can give by text or by phone.</p>
                <div class="flex flex-wrap gap-3">
                    <a href="#start" class="rounded-2xl bg-brass px-6 py-4 text-[17px] font-semibold text-ink hover:bg-brass/90">Set it up for your Chabad house</a>
                    <a href="#callers" class="rounded-2xl border border-white/30 px-6 py-4 text-[17px] font-medium text-white hover:bg-white/10">See what callers hear</a>
                </div>
            </div>

            <div class="min-w-0 flex-[1_1_400px] space-y-5 rounded-3xl bg-white p-7 text-ink">
                <h2 class="text-[17px] font-semibold">Someone calls (555) 010-0100</h2>
                <p class="rounded-2xl bg-mist px-5 py-4 text-[17px] leading-relaxed">“Thank you for calling the Chabad House. To reach Rabbi Mendel, press 1. To reach Mushky, press 2. To make a donation, press 5. To leave a message, press 0.”</p>
                <ul class="divide-y divide-mist">
                    <li class="grid grid-cols-[44px_minmax(0,1fr)] gap-3.5 py-3">
                        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-brand font-bold text-white">1</span>
                        <span><span class="block font-medium">Rabbi Mendel's cell rings</span><span class="block text-[15px] text-muted">He hears “Call for the Chabad House. Press 1 to accept.”</span></span>
                    </li>
                    <li class="grid grid-cols-[44px_minmax(0,1fr)] gap-3.5 py-3">
                        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-brass font-bold text-ink">5</span>
                        <span><span class="block font-medium">The caller gets a donate link by text</span><span class="block text-[15px] text-muted">Or enters a card on the keypad.</span></span>
                    </li>
                    <li class="grid grid-cols-[44px_minmax(0,1fr)] gap-3.5 py-3">
                        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-mist font-bold text-brand-deep">0</span>
                        <span><span class="block font-medium">The message lands in your inbox</span><span class="block text-[15px] text-muted">With a written transcript and an alert on your phone.</span></span>
                    </li>
                </ul>
            </div>
        </section>
    </div>

    <section id="callers" class="mx-auto flex max-w-6xl flex-wrap gap-14 px-6 py-24">
        <div class="min-w-0 flex-[1_1_360px] space-y-4">
            <h2 class="text-4xl font-bold leading-tight tracking-tight">Callers reach a person, not a busy signal.</h2>
            <p class="max-w-lg text-lg leading-relaxed text-muted">Callers pick who they want from a short menu, and the call rings that person's own cell. If nobody picks up, they leave a voicemail, and it arrives in the inbox with a written transcript.</p>
        </div>
        <div class="grid min-w-0 flex-[1_1_520px] gap-x-8 gap-y-7 sm:grid-cols-2">
            @foreach ([
                ['Your voice, or ours', 'Type the greeting, upload a recording, or record it by phone.'],
                ['You know it’s a Chabad call', 'A short announcement plays before you’re connected, so you never answer a shul call as a personal one.'],
                ['Office hours', 'After hours, callers hear your after-hours message and can leave a voicemail.'],
                ['An emergency key after hours', 'At night, callers can press a key to reach whoever is on call.'],
                ['Shabbos and Yom Tov', 'From candle lighting to havdalah, callers hear your Shabbos message. Times come from your location.'],
                ['Voicemail by email too', 'Each person chooses whether voicemails also come by email.'],
            ] as [$title, $text])
                <div class="space-y-1.5">
                    <h3 class="text-lg font-semibold">{{ $title }}</h3>
                    <p class="leading-relaxed text-muted">{{ $text }}</p>
                </div>
            @endforeach
        </div>
    </section>

    <section id="inbox" class="bg-mist">
        <div class="mx-auto flex max-w-6xl flex-wrap-reverse items-center gap-14 px-6 py-24">
            <div class="min-w-0 flex-[1_1_440px] space-y-3 rounded-3xl bg-white p-6">
                <p class="max-w-[80%] rounded-2xl rounded-bl-md bg-mist px-4 py-2.5">Hi, is there a minyan tomorrow morning?</p>
                <div class="ml-auto flex max-w-[80%] flex-col items-end gap-1">
                    <p class="rounded-2xl rounded-br-md bg-brand px-4 py-2.5 text-white">Yes, 8:30. We'd love to have you!</p>
                    <span class="text-[13px] text-muted">Mushky · Delivered</span>
                </div>
                <div class="max-w-[86%] space-y-1.5 rounded-2xl bg-mist px-4 py-3">
                    <p class="text-[13px] font-semibold text-brand-deep">Voicemail · 0:21</p>
                    <p>“I'd like to put up a mezuzah in our new home. Can someone call me back?”</p>
                </div>
            </div>
            <div class="min-w-0 flex-[1_1_360px] space-y-4">
                <h2 class="text-4xl font-bold leading-tight tracking-tight">The whole team answers from one number.</h2>
                <p class="max-w-lg text-lg leading-relaxed text-muted">Texts and voicemails land in one shared inbox on everyone's phone. Reply from the Chabad house number, call back from the app, and see who already answered.</p>
                <ul class="list-disc space-y-2 pl-5 text-[17px] leading-relaxed">
                    <li>Alerts on your phone for new texts and voicemails</li>
                    <li>Calls you make from the app show the Chabad house number</li>
                    <li>Every text, call and voicemail is logged in CiviCRM or Salesforce</li>
                </ul>
            </div>
        </div>
    </section>

    <section id="gifts" class="mx-auto flex max-w-6xl flex-wrap items-center gap-14 px-6 py-24">
        <div class="min-w-0 flex-[1_1_360px] space-y-4">
            <h2 class="text-4xl font-bold leading-tight tracking-tight">Gifts by text, by phone, or online.</h2>
            <p class="max-w-lg text-lg leading-relaxed text-muted">Supporters text GIVE and an amount, press a key in the phone menu, or open your donate page. Apple Pay, Google Pay and monthly gifts are built in, and every gift gets a receipt.</p>
            <p class="text-muted">Gifts go to your own Stripe or PayArc account.</p>
        </div>
        <div class="grid min-w-0 flex-[1_1_440px] gap-3 sm:grid-cols-3">
            <div class="space-y-2 rounded-2xl bg-brass-soft p-5 text-brass-ink">
                <p class="text-3xl font-bold text-ink">GIVE 36</p>
                <p class="text-[15px] leading-snug">Texted to your number. A card saved before is charged right away.</p>
            </div>
            <div class="space-y-2 rounded-2xl bg-mist p-5">
                <p class="text-3xl font-bold">Press 5</p>
                <p class="text-[15px] leading-snug text-muted">In the phone menu. The caller gets a link by text, or enters a card by keypad.</p>
            </div>
            <div class="space-y-2 rounded-2xl bg-mist p-5">
                <p class="text-3xl font-bold">/give</p>
                <p class="text-[15px] leading-snug text-muted">Your own donate page, made for phones, with dedications.</p>
            </div>
        </div>
    </section>

    <section id="start" class="scroll-mt-4 bg-brand-deep text-white">
        <div class="mx-auto flex max-w-6xl flex-wrap gap-14 px-6 py-24">
            <div class="min-w-0 flex-[1_1_360px] space-y-6">
                <h2 class="text-4xl font-bold leading-tight tracking-tight">Get started</h2>
                <p class="max-w-md text-lg leading-relaxed text-brand-soft">We set it up with you. Bring your current number or pick a new one. Calls work as soon as the number is connected; texting follows once carrier registration is approved.</p>
                <ol class="space-y-4">
                    @foreach ([
                        ['Tell us about your Chabad house', 'Who should callers reach, and when is the office open?'],
                        ['Record your greeting', 'From your phone, in a couple of minutes.'],
                        ['Add the app to your phone', 'Your team signs in and the inbox is live.'],
                    ] as $index => [$title, $text])
                        <li class="grid grid-cols-[44px_minmax(0,1fr)] gap-4">
                            <span class="flex h-9 w-9 items-center justify-center rounded-full bg-brass font-bold text-ink">{{ $index + 1 }}</span>
                            <span><span class="block text-lg font-semibold">{{ $title }}</span><span class="block text-brand-soft">{{ $text }}</span></span>
                        </li>
                    @endforeach
                </ol>
            </div>

            <div class="min-w-0 flex-[1_1_440px]">
                @if (session('signup') === 'sent')
                    <div class="space-y-2 rounded-3xl bg-white/10 p-8" role="status">
                        <h3 class="text-2xl font-bold">Thank you!</h3>
                        <p class="text-brand-soft">We got your details and will be in touch soon.</p>
                    </div>
                @else
                    <form method="POST" action="{{ route('signup.store') }}" class="space-y-4 rounded-3xl bg-white/10 p-6 sm:p-8">
                        @csrf
                        <h3 class="text-xl font-semibold">Tell us about your Chabad house</h3>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="block">
                                <span class="mb-1.5 block text-sm font-medium">Your name</span>
                                <input name="name" value="{{ old('name') }}" required maxlength="120" autocomplete="name" class="{{ $field }}">
                                @error('name') <span class="mt-1 block text-sm text-brass">{{ $message }}</span> @enderror
                            </label>
                            <label class="block">
                                <span class="mb-1.5 block text-sm font-medium">Chabad house</span>
                                <input name="chabad_house" value="{{ old('chabad_house') }}" required maxlength="160" autocomplete="organization" class="{{ $field }}">
                                @error('chabad_house') <span class="mt-1 block text-sm text-brass">{{ $message }}</span> @enderror
                            </label>
                            <label class="block">
                                <span class="mb-1.5 block text-sm font-medium">City</span>
                                <input name="city" value="{{ old('city') }}" maxlength="120" autocomplete="address-level2" class="{{ $field }}">
                            </label>
                            <label class="block">
                                <span class="mb-1.5 block text-sm font-medium">Phone</span>
                                <input name="phone" type="tel" value="{{ old('phone') }}" maxlength="30" autocomplete="tel" class="{{ $field }}">
                            </label>
                        </div>
                        <label class="block">
                            <span class="mb-1.5 block text-sm font-medium">Email</span>
                            <input name="email" type="email" value="{{ old('email') }}" required maxlength="190" autocomplete="email" class="{{ $field }}">
                            @error('email') <span class="mt-1 block text-sm text-brass">{{ $message }}</span> @enderror
                        </label>
                        <label class="block">
                            <span class="mb-1.5 block text-sm font-medium">Anything we should know? <span class="font-normal text-brand-soft">(optional)</span></span>
                            <textarea name="message" rows="3" maxlength="2000" class="{{ $field }} h-auto py-3">{{ old('message') }}</textarea>
                        </label>
                        <label class="absolute -left-[9999px]" aria-hidden="true">
                            Leave this empty
                            <input name="website" tabindex="-1" autocomplete="off">
                        </label>
                        <button type="submit" class="h-14 w-full rounded-2xl bg-brass text-[17px] font-semibold text-ink hover:bg-brass/90">Send</button>
                    </form>
                @endif
            </div>
        </div>
    </section>

    <footer class="mx-auto flex max-w-6xl flex-wrap justify-between gap-3 px-6 py-7 text-sm text-muted">
        <span>Shluchim Connect</span>
        <a href="/app" class="text-brand">Sign in</a>
    </footer>
</body>
</html>
