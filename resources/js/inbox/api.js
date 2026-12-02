/**
 * Small fetch wrapper for the inbox API. Uses the session cookie (Sanctum SPA auth) and sends the XSRF token.
 */
export class ApiError extends Error {
    constructor(status, message, errors = {}) {
        super(message);
        this.status = status;
        this.errors = errors;
    }
}

function xsrfToken() {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : null;
}

let csrfReady = null;

async function ensureCsrfCookie() {
    if (!xsrfToken()) {
        csrfReady ??= fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' });
        await csrfReady;
        csrfReady = null;
    }
}

export async function request(method, url, body) {
    if (method !== 'GET') {
        await ensureCsrfCookie();
    }

    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
            ...(xsrfToken() ? { 'X-XSRF-TOKEN': xsrfToken() } : {}),
        },
        body: body !== undefined ? JSON.stringify(body) : undefined,
    });

    if (response.status === 204) {
        return null;
    }

    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new ApiError(response.status, data.message || `Request failed (${response.status})`, data.errors || {});
    }

    return data;
}

export const api = {
    me: () => request('GET', '/api/v1/me'),
    updateMe: (body) => request('PATCH', '/api/v1/me', body),
    placeCall: (org, to) => request('POST', `/api/v1/organizations/${org}/calls`, { to }),
    voiceToken: (org) => request('POST', `/api/v1/organizations/${org}/voice-token`),
    login: (email, password) => request('POST', '/app/session', { email, password }),
    logout: () => request('DELETE', '/app/session'),
    conversations: (org, { status = 'open', search = '' } = {}) =>
        request('GET', `/api/v1/organizations/${org}/conversations?${new URLSearchParams({ status, search })}`),
    conversation: (org, id) => request('GET', `/api/v1/organizations/${org}/conversations/${id}`),
    reply: (org, id, body) => request('POST', `/api/v1/organizations/${org}/conversations/${id}/messages`, { body }),
    markRead: (org, id) => request('POST', `/api/v1/organizations/${org}/conversations/${id}/read`),
    setStatus: (org, id, status) => request('PATCH', `/api/v1/organizations/${org}/conversations/${id}`, { status }),
    rematch: (org, id) => request('POST', `/api/v1/organizations/${org}/conversations/${id}/rematch`),
    contactCandidates: (org, id) => request('GET', `/api/v1/organizations/${org}/conversations/${id}/contact-candidates`),
    chooseContact: (org, id, contactId) => request('POST', `/api/v1/organizations/${org}/conversations/${id}/contact`, { contact_id: contactId }),
    createContact: (org, id, person) => request('POST', `/api/v1/organizations/${org}/conversations/${id}/crm-contact`, person),
    voicemails: (org) => request('GET', `/api/v1/organizations/${org}/voicemails`),
    savedReplies: (org) => request('GET', `/api/v1/organizations/${org}/saved-replies`),
    missedCalls: (org) => request('GET', `/api/v1/organizations/${org}/missed-calls`),
    clearMissedCalls: (org, callIds = null) => request('POST', `/api/v1/organizations/${org}/missed-calls/clear`, callIds ? { call_ids: callIds } : {}),
    assign: (org, id, userId) => request('PATCH', `/api/v1/organizations/${org}/conversations/${id}`, { assigned_user_id: userId }),
    block: (org, id) => request('POST', `/api/v1/organizations/${org}/conversations/${id}/block`),
    unblock: (org, id) => request('DELETE', `/api/v1/organizations/${org}/conversations/${id}/block`),
    addNote: (org, id, body) => request('POST', `/api/v1/organizations/${org}/conversations/${id}/notes`, { body }),
    deleteNote: (org, id, noteId) => request('DELETE', `/api/v1/organizations/${org}/conversations/${id}/notes/${noteId}`),
    setEmailAlerts: (org, choice) => request('PATCH', `/api/v1/organizations/${org}/email-alerts`, { email_voicemails: choice }),
    pushStatus: (endpoint) => request('GET', `/api/v1/push-subscription?${new URLSearchParams({ endpoint })}`),
    pushSave: (body) => request('PUT', '/api/v1/push-subscription', body),
    pushRemove: (endpoint) => request('DELETE', '/api/v1/push-subscription', { endpoint }),
    pushTest: (endpoint) => request('POST', '/api/v1/push-subscription/test', { endpoint }),
};
