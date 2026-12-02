/**
 * The donate page. Card details are typed into the processor's own fields (PayArc Hosted Fields or
 * Stripe Elements), and Apple Pay / Google Pay run in the processor's own sheet. Either way only a
 * single-use token is sent to this app.
 */
import { csrfToken, mountCardFields, mountPayarc } from './card-fields.js';

const form = document.getElementById('give-form');
const config = JSON.parse(form.dataset.config);
const button = document.getElementById('give-button');
const otherAmount = document.getElementById('other-amount');
const cardError = document.getElementById('card-error');
const message = document.getElementById('form-message');
const walletSection = document.getElementById('wallet-section');
const walletButtons = document.getElementById('wallet-buttons');
const choices = [...document.querySelectorAll('.amount-choice')];
const frequencies = [...document.querySelectorAll('.frequency-choice')];
const saveCard = document.getElementById('save-card');
const amountListeners = [];

let processor = null;
let walletsAvailable = false;

function monthly() {
    return frequencies.find((choice) => choice.getAttribute('aria-pressed') === 'true')?.dataset.frequency === 'monthly';
}

function selectedAmount() {
    const typed = parseFloat(otherAmount.value);
    if (typed > 0) return Math.round(typed * 100) / 100;
    const chosen = choices.find((choice) => choice.getAttribute('aria-pressed') === 'true');
    return chosen ? Number(chosen.dataset.amount) : 0;
}

function formatAmount(amount) {
    return '$' + (Number.isInteger(amount) ? amount.toLocaleString('en-US') : amount.toFixed(2));
}

function refreshButton() {
    const amount = selectedAmount();
    button.textContent = amount > 0 ? `Give ${formatAmount(amount)}${monthly() ? ' monthly' : ''}` : 'Give';
    document.getElementById('monthly-note').classList.toggle('hidden', !monthly());
    // Apple Pay / Google Pay tokens can't be saved, so they're for one-time gifts; monthly gifts always save the card.
    walletSection.classList.toggle('hidden', !walletsAvailable || monthly());
    saveCard?.classList.toggle('hidden', monthly());
    button.disabled = !processor || amount < 1;
    amountListeners.forEach((listener) => listener(amount));
}

function showCardError(text) {
    cardError.textContent = text || '';
    cardError.classList.toggle('hidden', !text);
}

function showMessage(text, kind) {
    message.textContent = text || '';
    message.className = `rounded-xl px-3 py-2 text-sm ${kind === 'error' ? 'bg-red-50 text-red-700' : 'bg-brass-soft text-brass-ink'}`;
    message.classList.toggle('hidden', !text);
}

function donorDetails() {
    const data = new FormData(form);
    return {
        name: String(data.get('name') || '').trim(),
        email: String(data.get('email') || '').trim(),
        dedication: String(data.get('dedication') || '').trim() || null,
        save_card: data.get('save_card') === 'on',
    };
}

/**
 * Wallet sheets don't return a usable name and email everywhere (PayArc's returns none), so the donor
 * fills those in first.
 */
function readyForWallet() {
    showMessage('');
    const fields = ['name', 'email'].map((name) => form.elements.namedItem(name));
    const invalid = fields.find((field) => !field.checkValidity());
    if (invalid) {
        invalid.reportValidity();
        return false;
    }
    if (selectedAmount() < 1) {
        showMessage('Please choose an amount first.', 'error');
        return false;
    }
    return true;
}

choices.forEach((choice) =>
    choice.addEventListener('click', () => {
        choices.forEach((other) => other.setAttribute('aria-pressed', String(other === choice)));
        otherAmount.value = '';
        refreshButton();
    }),
);
frequencies.forEach((choice) =>
    choice.addEventListener('click', () => {
        frequencies.forEach((other) => other.setAttribute('aria-pressed', String(other === choice)));
        refreshButton();
    }),
);
otherAmount.addEventListener('input', () => {
    if (otherAmount.value) choices.forEach((choice) => choice.setAttribute('aria-pressed', 'false'));
    refreshButton();
});

async function send(token, details, { wallet = false } = {}) {
    const response = await fetch(config.action, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify({
            amount: selectedAmount(),
            ...details,
            save_card: wallet ? false : details.save_card,
            frequency: wallet || !monthly() ? 'once' : 'monthly',
            wallet,
            token,
            d: config.giveToken,
            processor: config.processor,
        }),
    });

    return response.json().catch(() => ({}));
}

/**
 * Shows the outcome. Returns true when the page is finished (thanked, or stopped because the answer
 * was unclear and a second attempt could charge twice).
 */
function settle(result) {
    if (result.status === 'succeeded') {
        form.classList.add('hidden');
        document.getElementById('thank-you-message').textContent = result.message;
        document.getElementById('thank-you').classList.remove('hidden');
        return true;
    }

    if (result.status === 'unknown') {
        form.querySelectorAll('input, button').forEach((element) => (element.disabled = true));
        walletSection.classList.add('hidden');
        showMessage(result.message, 'warning');
        return true;
    }

    const firstError = result.errors ? Object.values(result.errors)[0]?.[0] : null;
    showMessage(firstError || result.message || 'Something went wrong. Please try again.', 'error');
    return false;
}

async function payarcWallets() {
    // Checked before PayArc's own click handler opens the wallet window.
    walletButtons.addEventListener(
        'click',
        (event) => {
            if (!readyForWallet()) {
                event.preventDefault();
                event.stopPropagation();
            }
        },
        true,
    );

    const row = await window.PayarcHostedFields.wallets({
        clientId: config.publicKey,
        scriptUrl: config.scriptUrl,
        targetDiv: walletButtons,
        wallets: ['apple-pay', 'google-pay'],
        getAmount: () => selectedAmount().toFixed(2),
        onKey: async (token) => {
            showMessage('Processing…', 'warning');
            const result = await send(token, donorDetails(), { wallet: true }).catch(() => ({}));
            if (!settle(result)) refreshButton();
        },
        onError: (text) => showMessage(text, 'error'),
        onCancel: () => showMessage(''),
    });

    walletsAvailable = !!row;
    refreshButton();
}

async function stripeWallets(client, elements) {
    const total = () => ({ label: config.organizationName, amount: Math.round(selectedAmount() * 100) });
    const request = client.paymentRequest({
        country: 'US',
        currency: 'usd',
        total: total(),
        requestPayerName: true,
        requestPayerEmail: true,
    });

    if (!(await request.canMakePayment())) return;

    const walletButton = elements.create('paymentRequestButton', { paymentRequest: request, style: { paymentRequestButton: { height: '48px' } } });
    walletButton.on('click', (event) => {
        if (!readyForWallet()) event.preventDefault();
    });
    amountListeners.push(() => request.update({ total: total() }));
    request.on('paymentmethod', async (event) => {
        const typed = donorDetails();
        const result = await send(event.paymentMethod.id, { ...typed, name: typed.name || event.payerName, email: typed.email || event.payerEmail }, { wallet: true }).catch(() => ({}));
        event.complete(result.status === 'succeeded' ? 'success' : 'fail');
        if (!settle(result)) refreshButton();
    });

    walletButton.mount(walletButtons);
    walletsAvailable = true;
    refreshButton();
}

async function submit(event) {
    event.preventDefault();
    showMessage('');
    if (!form.reportValidity()) return;

    button.disabled = true;
    button.textContent = 'Processing…';

    try {
        const details = donorDetails();
        const token = await processor.token(details);
        if (settle(await send(token, details))) return;
        // PayArc tokens are single-use, so a declined card needs the fields mounted again.
        if (config.processor === 'payarc') processor = await mountPayarc(config, showCardError);
    } catch (error) {
        showMessage(error.message || 'Something went wrong. Please try again.', 'error');
    }

    refreshButton();
}

form.addEventListener('submit', submit);

mountCardFields(config, showCardError)
    .then((ready) => {
        processor = ready;
        refreshButton();
        const wallets = config.processor === 'stripe' ? stripeWallets(ready.client, ready.elements) : payarcWallets();
        wallets.catch(() => {});
    })
    .catch((error) => showCardError(error.message || 'The secure card form could not be loaded.'));
