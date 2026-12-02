/**
 * Stroke icons used across the inbox. Each takes a className for size and color.
 */
function Stroke({ className, children, width = 2 }) {
    return (
        <svg viewBox="0 0 24 24" className={className} fill="none" stroke="currentColor" strokeWidth={width} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
            {children}
        </svg>
    );
}

export function PhoneIcon({ className = 'h-5 w-5' }) {
    return (
        <Stroke className={className}>
            <path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2z" />
        </Stroke>
    );
}

export function ChatIcon({ className = 'h-6 w-6' }) {
    return (
        <Stroke className={className}>
            <path d="M4 6a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-7l-5 4v-4a2 2 0 0 1-2-2z" />
        </Stroke>
    );
}

export function MicIcon({ className = 'h-4 w-4' }) {
    return (
        <Stroke className={className}>
            <rect x="9" y="2" width="6" height="12" rx="3" />
            <path d="M5 10a7 7 0 0 0 14 0M12 17v5" />
        </Stroke>
    );
}

export function PersonIcon({ className = 'h-6 w-6' }) {
    return (
        <Stroke className={className}>
            <circle cx="12" cy="8" r="4" />
            <path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6" />
        </Stroke>
    );
}

export function SearchIcon({ className = 'h-5 w-5' }) {
    return (
        <Stroke className={className}>
            <circle cx="11" cy="11" r="7" />
            <path d="M20 20l-3.5-3.5" />
        </Stroke>
    );
}

export function BackIcon({ className = 'h-6 w-6' }) {
    return (
        <Stroke className={className} width={2.5}>
            <path d="M15 18l-6-6 6-6" />
        </Stroke>
    );
}

export function SendIcon({ className = 'h-5 w-5' }) {
    return (
        <Stroke className={className} width={2.5}>
            <path d="M12 19V5M5 12l7-7 7 7" />
        </Stroke>
    );
}

export function HeartIcon({ className = 'h-5 w-5' }) {
    return (
        <Stroke className={className}>
            <path d="M20.8 8.6a5 5 0 0 0-8.8-3.2 5 5 0 0 0-8.8 3.2c0 5.4 8.8 11 8.8 11s8.8-5.6 8.8-11z" />
        </Stroke>
    );
}

export function WarningIcon({ className = 'h-5 w-5' }) {
    return (
        <Stroke className={className}>
            <path d="M12 3l10 18H2z" />
            <path d="M12 10v5M12 18h.01" />
        </Stroke>
    );
}

export function PaperclipIcon({ className = 'h-4 w-4' }) {
    return (
        <Stroke className={className}>
            <path d="M21 12.5l-8.5 8.5a5 5 0 0 1-7-7L14 5.5a3.5 3.5 0 0 1 5 5L10.5 19a2 2 0 0 1-3-3L15 8.5" />
        </Stroke>
    );
}

export function CloseIcon({ className = 'h-5 w-5' }) {
    return (
        <Stroke className={className}>
            <path d="M6 6l12 12M18 6L6 18" />
        </Stroke>
    );
}

export function ChevronDownIcon({ className = 'h-4 w-4' }) {
    return (
        <Stroke className={className}>
            <path d="M6 9l6 6 6-6" />
        </Stroke>
    );
}

export function ExternalIcon({ className = 'h-3.5 w-3.5' }) {
    return (
        <Stroke className={className}>
            <path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5" />
        </Stroke>
    );
}

export function NoteIcon({ className = 'h-4 w-4' }) {
    return (
        <Stroke className={className}>
            <path d="M5 3h10l4 4v14H5z" />
            <path d="M15 3v4h4M8 12h8M8 16h5" />
        </Stroke>
    );
}

export function ArchiveIcon({ className = 'h-5 w-5' }) {
    return (
        <Stroke className={className}>
            <rect x="3" y="4" width="18" height="5" rx="1" />
            <path d="M5 9v10a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9M10 13h4" />
        </Stroke>
    );
}

/**
 * The Connect mark: a speech bubble holding a handset, with a brass dot for something new.
 */
export function AppMark({ className = 'h-9 w-9' }) {
    return (
        <svg viewBox="0 0 96 96" className={className} aria-hidden="true">
            <rect width="96" height="96" rx="22" fill="#2c44b8" />
            <path d="M24 30c0-4.4 3.6-8 8-8h32c4.4 0 8 3.6 8 8v24c0 4.4-3.6 8-8 8H44l-12 10V62c-4.4 0-8-3.6-8-8z" fill="#fff" />
            <path
                d="M40 31.5c1.2-1.2 3.2-1.1 4.3.2l2.6 3.1c.9 1.1.9 2.7-.1 3.8l-1.4 1.5c1.3 2.6 3.4 4.7 6 6l1.5-1.4c1.1-1 2.7-1 3.8-.1l3.1 2.6c1.3 1.1 1.4 3.1.2 4.3l-1.6 1.6c-1.6 1.6-4 2.1-6.1 1.2-6.4-2.7-11.5-7.8-14.2-14.2-.9-2.1-.4-4.5 1.2-6.1z"
                fill="#2c44b8"
            />
            <circle cx="72" cy="24" r="9" fill="#d9a441" stroke="#2c44b8" strokeWidth="4" />
        </svg>
    );
}
