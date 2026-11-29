import { useReducedMotion } from 'framer-motion';
import { Children, useCallback, useEffect, useRef, useState } from 'react';

import { isMousePointer } from '@/lib/mouse-hover';
import { cn } from '@/lib/utils';

type TrackMeasurements = { step: number; overflow: number };

type AutoSliderProps = {
    children: React.ReactNode;
    /** Milliseconds between automatic steps. */
    interval?: number;
    className?: string;
    label: string;
};

/**
 * A scrollbar-less row that advances one item at a time by itself and wraps
 * back to the start at the end. It is swipeable by touch (native scrolling with
 * snap points) and draggable with a mouse, and it pauses while someone hovers,
 * touches or focuses it. People who prefer reduced motion get no auto-advance.
 * Every item must be a direct child; they should be a fixed width.
 */
export function AutoSlider({
    children,
    interval = 3000,
    className,
    label,
}: AutoSliderProps): React.JSX.Element {
    const trackRef = useRef<HTMLDivElement>(null);
    const [paused, setPaused] = useState(false);
    const reducedMotion = useReducedMotion();
    // PERF-REFLOW: auto-advance only while the row is on screen.
    const [inView, setInView] = useState(true);
    const drag = useRef<{ x: number; left: number; moved: boolean } | null>(
        null,
    );
    // PERF-REFLOW: the step and overflow are measured once and again only
    // after a resize or a change of items, instead of on every tick (each
    // tick's getComputedStyle/offsetWidth/scrollWidth forced a layout).
    const measurements = useRef<TrackMeasurements | null>(null);
    const itemCount = Children.count(children);

    const measure = useCallback((): TrackMeasurements | null => {
        const track = trackRef.current;
        const first = track?.firstElementChild as HTMLElement | null;

        if (!track || !first) {
            return null;
        }

        const gap = parseFloat(getComputedStyle(track).columnGap) || 0;
        measurements.current = {
            step: first.offsetWidth + gap,
            overflow: track.scrollWidth - track.clientWidth,
        };

        return measurements.current;
    }, []);

    useEffect(() => {
        const track = trackRef.current;
        measurements.current = null;

        if (!track || typeof ResizeObserver === 'undefined') {
            return undefined;
        }

        const resizeObserver = new ResizeObserver(() => {
            measurements.current = null;
        });
        resizeObserver.observe(track);

        const intersectionObserver =
            typeof IntersectionObserver === 'undefined'
                ? null
                : new IntersectionObserver(([entry]) =>
                      setInView(entry.isIntersecting),
                  );
        intersectionObserver?.observe(track);

        return () => {
            resizeObserver.disconnect();
            intersectionObserver?.disconnect();
        };
    }, [itemCount]);

    const advance = useCallback(() => {
        const track = trackRef.current;
        const sizes = measurements.current ?? measure();

        if (!track || !sizes || sizes.overflow <= 4) {
            return;
        }

        const atEnd = track.scrollLeft >= sizes.overflow - 4;

        track.scrollTo({
            left: atEnd ? 0 : track.scrollLeft + sizes.step,
            behavior: 'smooth',
        });
    }, [measure]);

    useEffect(() => {
        if (paused || reducedMotion || !inView) {
            return;
        }

        const timer = window.setInterval(() => {
            if (!document.hidden) {
                advance();
            }
        }, interval);

        return () => window.clearInterval(timer);
    }, [advance, interval, paused, reducedMotion, inView]);

    const onPointerDown = (event: React.PointerEvent<HTMLDivElement>) => {
        const track = trackRef.current;

        if (event.pointerType !== 'mouse' || !track) {
            return;
        }

        drag.current = {
            x: event.clientX,
            left: track.scrollLeft,
            moved: false,
        };
    };

    const onPointerMove = (event: React.PointerEvent<HTMLDivElement>) => {
        const track = trackRef.current;
        const state = drag.current;

        if (!track || !state) {
            return;
        }

        const delta = event.clientX - state.x;

        if (!state.moved && Math.abs(delta) > 5) {
            state.moved = true;
            track.style.scrollSnapType = 'none';
            track.style.scrollBehavior = 'auto';
            track.setPointerCapture(event.pointerId);
        }

        if (state.moved) {
            track.scrollLeft = state.left - delta;
        }
    };

    const endDrag = () => {
        const track = trackRef.current;

        if (track && drag.current?.moved) {
            track.style.scrollSnapType = '';
            track.style.scrollBehavior = '';
        }

        // Keep the flag until the click that follows a drag has been swallowed.
        window.setTimeout(() => {
            drag.current = null;
        }, 0);
    };

    return (
        <div
            role="region"
            aria-roledescription="carousel"
            aria-label={label}
            // A real mouse only: touch has its own touchstart/touchend pause,
            // and an emulated mouseenter after a tap used to leave it paused.
            onPointerEnter={(event) => {
                if (isMousePointer(event)) {
                    setPaused(true);
                }
            }}
            onPointerLeave={(event) => {
                if (isMousePointer(event)) {
                    setPaused(false);
                }
            }}
            onFocus={() => setPaused(true)}
            onBlur={() => setPaused(false)}
            onTouchStart={() => setPaused(true)}
            onTouchEnd={() => setPaused(false)}
        >
            <div
                ref={trackRef}
                onPointerDown={onPointerDown}
                onPointerMove={onPointerMove}
                onPointerUp={endDrag}
                onPointerCancel={endDrag}
                onClickCapture={(event) => {
                    if (drag.current?.moved) {
                        event.preventDefault();
                        event.stopPropagation();
                    }
                }}
                onDragStart={(event) => event.preventDefault()}
                className={cn(
                    'flex cursor-grab snap-x snap-mandatory overflow-x-auto scroll-smooth select-none active:cursor-grabbing [&::-webkit-scrollbar]:hidden',
                    className,
                )}
                style={{ scrollbarWidth: 'none' }}
            >
                {children}
            </div>
        </div>
    );
}
