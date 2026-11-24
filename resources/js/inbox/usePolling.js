import { useEffect, useRef } from 'react';

/**
 * Calls `callback` now and every `intervalMs` while the page is visible, and again when it becomes visible.
 */
export function usePolling(callback, intervalMs, deps = []) {
    const saved = useRef(callback);
    saved.current = callback;

    useEffect(() => {
        let timer;
        const tick = () => {
            if (document.visibilityState === 'visible') {
                saved.current();
            }
        };
        tick();
        timer = setInterval(tick, intervalMs);
        document.addEventListener('visibilitychange', tick);

        return () => {
            clearInterval(timer);
            document.removeEventListener('visibilitychange', tick);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, deps);
}
