/**
 * The processor's secure card fields (PayArc Hosted Fields or Stripe Elements), mounted into #card-fields.
 * Resolves to { token(details), client, elements }: token() turns the typed card into a single-use token.
 */
import './vendor/payarc-hostedfields.js';

function loadScript(url) {
    return new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = url;
        script.onload = resolve;
        script.onerror = () => reject(new Error('The secure card form could not be loaded.'));
        document.head.appendChild(script);
    });
}

const greetedFrames = new WeakSet();

/**
 * PayArc's markup starts each card iframe with an inline onload="getStyles(this)", which hands the frame its
 * CSS and this page's address. Until a frame has that address it never reports back, so no session is made and
 * tokenizing fails with "Please enter your card details". The page's CSP blocks inline handlers, so this makes
 * the same call from a listener.
 */
function greetPayarcFrames(container) {
    if (!container || container.dataset.payarcGreeter) return;
    container.dataset.payarcGreeter = '1';

    const greet = (frame) => {
        if (greetedFrames.has(frame)) return;
        greetedFrames.add(frame);
        frame.addEventListener('load', () => window.getStyles?.(frame));
    };

    new MutationObserver(() => container.querySelectorAll('iframe').forEach(greet)).observe(container, { childList: true, subtree: true });
}

export async function mountPayarc(config, onFieldError) {
    greetPayarcFrames(document.getElementById('card-fields'));

    const handles = await window.PayarcHostedFields.mount({
        clientId: config.publicKey,
        scriptUrl: config.scriptUrl,
        container: 'card-fields',
        onFieldError,
    });

    return { token: () => window.PayarcHostedFields.tokenize(handles) };
}

export async function mountStripe(config, onFieldError) {
    await loadScript(config.scriptUrl);
    const client = window.Stripe(config.publicKey);
    const elements = client.elements();
    const card = elements.create('card', {
        hidePostalCode: false,
        style: { base: { fontSize: '16px', color: '#161b33', '::placeholder': { color: '#4a5170' } } },
    });
    document.getElementById('card-fields').innerHTML = '';
    card.mount('#card-fields');
    card.on('change', (event) => onFieldError(event.error ? event.error.message : ''));

    return {
        client,
        elements,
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

export function mountCardFields(config, onFieldError) {
    return config.processor === 'stripe' ? mountStripe(config, onFieldError) : mountPayarc(config, onFieldError);
}

export function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]').content;
}
