import { Eye } from 'lucide-react';
import { useEffect, useState } from 'react';

/** Mirrors LiveViewerCounter::PING_SECONDS. */
const PING_MS = 30_000;
const VISITOR_ID_KEY = 'sd_viewer_id';

/**
 * This browser's random id, shared by its tabs so one browser counts once.
 * Nothing personal: it is only ever sent to count viewers, and stored
 * hashed.
 */
function visitorId(): string | null {
    try {
        const saved = window.localStorage.getItem(VISITOR_ID_KEY);

        if (saved && /^[A-Za-z0-9-]{16,64}$/.test(saved)) {
            return saved;
        }

        const fresh =
            typeof crypto.randomUUID === 'function'
                ? crypto.randomUUID()
                : Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) =>
                      b.toString(16).padStart(2, '0'),
                  ).join('');
        window.localStorage.setItem(VISITOR_ID_KEY, fresh);

        return fresh;
    } catch {
        // Storage blocked (private mode, strict settings): no badge.
        return null;
    }
}

/**
 * DISC-161: "N people watching" with a LIVE tag, the real number of
 * browsers on this product page (this one included). The page checks in
 * every 30 seconds while it's visible; nothing shows until the first answer,
 * and the badge hides if the check-in fails.
 */
export function LiveViewersBadge({
    productId,
}: {
    productId: number;
}): React.JSX.Element | null {
    const [count, setCount] = useState<number | null>(null);

    useEffect(() => {
        const id = visitorId();

        if (id === null) {
            return;
        }

        let cancelled = false;
        let inFlight = false;

        const checkIn = (): void => {
            if (inFlight || document.visibilityState !== 'visible') {
                return;
            }

            inFlight = true;
            fetch(`/api/products/${productId}/viewers`, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ visitor_id: id }),
            })
                .then((response) => (response.ok ? response.json() : null))
                .then((data: { count?: number } | null) => {
                    if (!cancelled) {
                        setCount(
                            typeof data?.count === 'number' && data.count > 0
                                ? data.count
                                : null,
                        );
                    }
                })
                .catch(() => {
                    if (!cancelled) {
                        setCount(null);
                    }
                })
                .finally(() => {
                    inFlight = false;
                });
        };

        checkIn();
        const timer = window.setInterval(checkIn, PING_MS);
        document.addEventListener('visibilitychange', checkIn);

        return () => {
            cancelled = true;
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', checkIn);
        };
    }, [productId]);

    if (count === null) {
        return null;
    }

    return (
        <div
            className="mb-3 inline-flex items-center gap-2 rounded-full border border-[var(--color-border)] bg-white px-3 py-1.5 shadow-sm"
            aria-live="polite"
        >
            <span className="relative flex size-2.5" aria-hidden="true">
                <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-[var(--color-error)] opacity-60" />
                <span className="relative inline-flex size-2.5 rounded-full bg-[var(--color-error)]" />
            </span>
            <Eye
                className="size-4 text-[var(--color-primary)]"
                aria-hidden="true"
            />
            <span className="text-sm font-semibold text-[var(--color-text-primary)]">
                <span className="text-[var(--color-primary)]">{count}</span>{' '}
                {count === 1 ? 'person' : 'people'} watching
            </span>
            <span className="rounded-md bg-[var(--color-error)] px-1.5 py-0.5 text-[10px] font-bold tracking-wide text-white">
                LIVE
            </span>
        </div>
    );
}
