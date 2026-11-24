export function relativeTime(iso) {
    if (!iso) return '';
    const date = new Date(iso);
    const now = new Date();
    const sameDay = date.toDateString() === now.toDateString();
    const yesterday = new Date(now.getTime() - 86400000).toDateString() === date.toDateString();

    if (sameDay) return date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    if (yesterday) return 'Yesterday';
    if (now - date < 6 * 86400000) return date.toLocaleDateString([], { weekday: 'long' });

    return date.toLocaleDateString([], { month: 'numeric', day: 'numeric', year: '2-digit' });
}

export function fullTime(iso) {
    return new Date(iso).toLocaleString([], { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}

export function duration(seconds) {
    const s = Math.max(0, Math.round(seconds || 0));
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

export function initials(name, fallback = '#') {
    if (!name) return fallback;
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0].toUpperCase())
        .join('');
}
