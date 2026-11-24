/**
 * The donate page. Card details are typed into the processor's own fields (PayArc Hosted Fields or
 * Stripe Elements), which hand back a single-use token; only that token is sent to this app.
 */
import './vendor/payarc-hostedfields.js';

const form = document.getElementById('give-form');
const config = JSON.parse(form.dataset.config);
const button = document.getElementById('give-button');
const otherAmount = document.getElementById('other-amount');
const cardError = document.getElementById('card-error');
const message = document.getElementById('form-message');
const choices = [...document.querySelectorAll('.amount-choice')];

let processor = null;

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
    button.textContent = amount > 0 ? `Give ${formatAmount(amount)}` : 'Give';
    button.disabled = !processor || amount < 1;
}

function showCardError(text) {
    cardError.textContent = text || '';
    cardError.classList.toggle('hidden', !text);
}

function showMessage(text, kind) {
    message.textContent = text || '';
    message.className = `rounded-xl px-3 py-2 text-sm ${kind === 'error' ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-800'}`;
    message.classList.toggle('hidden', !text);
}

choices.forEach((choice) =>
    choice.addEventListener('click', () => {
        choices.forEach((other) => other.setAttribute('aria-pressed', String(other === choice)));
        otherAmount.value = '';
        refreshButton();
    }),
);
otherAmount.addEventListener('input', () => {
    if (otherAmount.value) choices.forEach((choice) => choice.setAttribute('aria-pressed', 'false'));
    refreshButton();
});

function loadScript(url) {
    return new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = url;
        script.onload = resolve;
        script.onerror = () => reject(new Error('The secure card form could not be loaded.'));
        document.head.appendChild(script);
    });
}

async function payarc() {
    const handles = await window.PayarcHostedFields.mount({
        clientId: config.publicKey,
        scriptUrl: config.scriptUrl,
        container: 'card-fields',
        onFieldError: showCardError,
    });

    return { token: () => window.PayarcHostedFields.tokenize(handles) };
}

async function stripe() {
    await loadScript(config.scriptUrl);
    const client = window.Stripe(config.publicKey);
    const card = client.elements().create('card', {
        hidePostalCode: false,
        style: { base: { fontSize: '16px', color: '#0f172a', '::placeholder': { color: '#94a3b8' } } },
    });
    document.getElementById('card-fields').innerHTML = '';
    card.mount('#card-fields');
    card.on('change', (event) => showCardError(event.error ? event.error.message : ''));

    return {
        async token(details) {
            const { paymentMethod, error } = await client.createPaymentMethod({
                type: 'card',
                card,
                billing_details: { name: details.name, email: details.email },
            });
            if (error) throw new Error(error.message);
            return paymentMethod.id;
        },
    };
}

async function submit(event) {
    event.preventDefault();
    showMessage('');
    if (!form.reportValidity()) return;

    const amount = selectedAmount();
    const data = new FormData(form);
    const details = { name: String(data.get('name') || '').trim(), email: String(data.get('email') || '').trim() };

    button.disabled = true;
    button.textContent = 'Processing…';

    try {
        const token = await processor.token(details);
        const response = await fetch(config.action, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify({
                amount,
                ...details,
                dedication: String(data.get('dedication') || '').trim() || null,
                save_card: data.get('save_card') === 'on',
                token,
                d: config.giveToken,
                processor: config.processor,
            }),
        });
        const result = await response.json().catch(() => ({}));

        if (result.status === 'succeeded') {
            form.classList.add('hidden');
            document.getElementById('thank-you-message').textContent = result.message;
            document.getElementById('thank-you').classList.remove('hidden');
            return;
        }

        if (result.status === 'unknown') {
            // The charge may have gone through: don't invite a second attempt.
            form.querySelectorAll('input, button').forEach((element) => (element.disabled = true));
            showMessage(result.message, 'warning');
            return;
        }

        const firstError = result.errors ? Object.values(result.errors)[0]?.[0] : null;
        showMessage(firstError || result.message || 'Something went wrong. Please try again.', 'error');
        // PayArc tokens are single-use, so a declined card needs the fields mounted again.
        if (config.processor === 'payarc') processor = await payarc();
    } catch (error) {
        showMessage(error.message || 'Something went wrong. Please try again.', 'error');
    }

    refreshButton();
}

form.addEventListener('submit', submit);

(config.processor === 'stripe' ? stripe() : payarc())
    .then((ready) => {
        processor = ready;
        refreshButton();
    })
    .catch((error) => showCardError(error.message || 'The secure card form could not be loaded.'));
