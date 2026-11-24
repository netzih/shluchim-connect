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

export async function mountPayarc(config, onFieldError) {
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
        style: { base: { fontSize: '16px', color: '#0f172a', '::placeholder': { color: '#94a3b8' } } },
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
