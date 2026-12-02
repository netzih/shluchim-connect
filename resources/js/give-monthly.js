/**
 * A donor's monthly-gift page: put a new card on the gift, or cancel it.
 */
import { csrfToken, mountCardFields } from './card-fields.js';

const root = document.getElementById('manage');
const message = document.getElementById('manage-message');

function show(text, ok) {
    message.textContent = text;
    message.className = `rounded-xl px-3 py-2 text-sm ${ok ? 'bg-answer-soft text-answer' : 'bg-red-50 text-red-700'}`;
}

async function post(url, body = {}) {
    const response = await fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken() },
        body: JSON.stringify(body),
    });
    const result = await response.json().catch(() => ({}));
    return { ok: response.ok, message: result.message || 'Something went wrong. Please try again.' };
}

if (root) {
    const config = JSON.parse(root.dataset.config);
    const saveButton = document.getElementById('save-card');
    const cardError = document.getElementById('card-error');
    const showCardError = (text) => {
        cardError.textContent = text || '';
        cardError.classList.toggle('hidden', !text);
    };
    let fields = null;

    const mount = () =>
        mountCardFields(config, showCardError)
            .then((ready) => {
                fields = ready;
                saveButton.disabled = false;
            })
            .catch((error) => showCardError(error.message));

    // Load the card fields only when the donor opens that section.
    const details = document.getElementById('update-card');
    if (details.open) mount();
    else details.addEventListener('toggle', () => details.open && !fields && mount(), { once: false });

    saveButton.addEventListener('click', async () => {
        saveButton.disabled = true;
        saveButton.textContent = 'Saving…';
        try {
            const token = await fields.token({ name: config.name || '', email: config.email || '' });
            const result = await post(config.cardAction, { token });
            show(result.message, result.ok);
            if (result.ok) {
                details.remove();
                return;
            }
            if (config.processor === 'payarc') await mount();
        } catch (error) {
            show(error.message, false);
        }
        saveButton.disabled = false;
        saveButton.textContent = 'Save card';
    });

    document.getElementById('cancel-gift').addEventListener('click', async () => {
        if (!window.confirm('Cancel your monthly gift? Gifts already given are not affected.')) return;
        const result = await post(config.cancelAction);
        show(result.message, result.ok);
        if (result.ok) {
            root.remove();
            document.getElementById('gift-status').textContent = 'Cancelled';
        }
    });
}
