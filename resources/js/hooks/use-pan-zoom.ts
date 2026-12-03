import { useCallback, useEffect, useRef, useState } from 'react';
import type { KeyboardEvent as ReactKeyboardEvent } from 'react';
import {
    MAX_SCALE,
    MIN_SCALE,
    centreOn,
    fitView,
    wheelFactor,
    zoomAt,
} from '@/lib/pan-zoom';
import type { View } from '@/lib/pan-zoom';

/** Moves under this many pixels are a click, not a drag. */
const DRAG_THRESHOLD = 4;
/** The grid drawn on the canvas background, in unscaled pixels. */
const GRID = 24;
const EASE = 'cubic-bezier(0.22, 1, 0.36, 1)';
const DURATION = 320;

const reducedMotion = () =>
    typeof window !== 'undefined' &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/** An element's position inside `container` in unscaled pixels (offsets ignore CSS transforms). */
export function offsetWithin(
    el: HTMLElement,
    container: HTMLElement,
): { left: number; top: number; width: number; height: number } {
    let left = 0;
    let top = 0;
    let current: HTMLElement | null = el;

    while (current && current !== container) {
        left += current.offsetLeft;
        top += current.offsetTop;
        current = current.offsetParent as HTMLElement | null;
    }

    return { left, top, width: el.offsetWidth, height: el.offsetHeight };
}

/**
 * Pan (drag with a mouse, pen or one finger) and zoom (wheel, trackpad or two-finger pinch, keyboard, buttons) for a
 * canvas. The view lives in a ref and is written straight to the content's `transform`, so dragging never re-renders
 * React; only the zoom percentage is state. A drag that started on a link or button swallows the click that follows,
 * so letting go over a card never opens it by accident.
 */
export function usePanZoom() {
    const viewport = useRef<HTMLDivElement>(null);
    const content = useRef<HTMLDivElement>(null);
    const view = useRef<View>({ x: 0, y: 0, k: 1 });
    const [zoom, setZoom] = useState(1);
    const [dragging, setDragging] = useState(false);

    const apply = useCallback((next: View, animate = false) => {
        view.current = next;
        const el = content.current;
        const vp = viewport.current;

        if (!el || !vp) {
            return;
        }

        const transition =
            animate && !reducedMotion() ? `${DURATION}ms ${EASE}` : '';
        el.style.transition = transition ? `transform ${transition}` : 'none';
        el.style.transform = `translate3d(${next.x}px, ${next.y}px, 0) scale(${next.k})`;
        vp.style.transition = transition
            ? `background-position ${transition}, background-size ${transition}`
            : 'none';
        vp.style.backgroundPosition = `${next.x}px ${next.y}px`;
        vp.style.backgroundSize = `${GRID * next.k}px ${GRID * next.k}px`;
        setZoom((previous) =>
            Math.abs(previous - next.k) < 0.001 ? previous : next.k,
        );
    }, []);

    /** Zoom by a factor around the viewport's centre (the buttons and the keyboard). */
    const zoomBy = useCallback(
        (factor: number) => {
            const vp = viewport.current;

            if (!vp) {
                return;
            }

            apply(
                zoomAt(
                    view.current,
                    factor,
                    vp.clientWidth / 2,
                    vp.clientHeight / 2,
                ),
                true,
            );
        },
        [apply],
    );

    /** Show the whole content. */
    const fit = useCallback(
        (animate = true) => {
            const vp = viewport.current;
            const el = content.current;

            if (!vp || !el) {
                return;
            }

            apply(
                fitView(
                    el.offsetWidth,
                    el.offsetHeight,
                    vp.clientWidth,
                    vp.clientHeight,
                ),
                animate,
            );
        },
        [apply],
    );

    /**
     * Bring an element of the content into view: centred horizontally, and `top` pixels from the top (or in the middle
     * when top is null). Keeps the current scale unless `k` is given.
     */
    const focus = useCallback(
        (
            target: HTMLElement,
            options: {
                k?: number;
                top?: number | null;
                animate?: boolean;
            } = {},
        ) => {
            const vp = viewport.current;
            const el = content.current;

            if (!vp || !el) {
                return;
            }

            apply(
                centreOn(
                    offsetWithin(target, el),
                    vp.clientWidth,
                    vp.clientHeight,
                    options.k ?? view.current.k,
                    options.top ?? null,
                ),
                options.animate ?? true,
            );
        },
        [apply],
    );

    /** Remember where an element is, and return a function that moves the view so it stays put after a re-layout. */
    const pin = useCallback(
        (target: HTMLElement | null) => {
            const el = content.current;

            if (!target || !el) {
                return () => {};
            }

            const before = offsetWithin(target, el);

            return (after: HTMLElement | null) => {
                if (!after) {
                    return;
                }

                const now = offsetWithin(after, el);
                const { x, y, k } = view.current;
                apply({
                    x: x + (before.left - now.left) * k,
                    y: y + (before.top - now.top) * k,
                    k,
                });
            };
        },
        [apply],
    );

    // Pointer, wheel and click handling, on native listeners (React's wheel listener is passive and cannot stop the
    // page from scrolling).
    useEffect(() => {
        const vp = viewport.current;

        if (!vp) {
            return;
        }

        const pointers = new Map<number, { x: number; y: number }>();
        let start: { x: number; y: number } | null = null;
        let moved = false;
        let swallowClick = false;
        let pinch: { distance: number; mid: { x: number; y: number } } | null =
            null;

        const local = (e: PointerEvent | WheelEvent) => {
            const box = vp.getBoundingClientRect();

            return { x: e.clientX - box.left, y: e.clientY - box.top };
        };

        const pinchState = () => {
            const [a, b] = [...pointers.values()];

            return {
                distance: Math.hypot(a.x - b.x, a.y - b.y),
                mid: { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 },
            };
        };

        const onDown = (e: PointerEvent) => {
            if (e.pointerType === 'mouse' && e.button !== 0) {
                return;
            }

            if (
                (e.target as HTMLElement).closest(
                    'input, textarea, select, [data-no-pan]',
                )
            ) {
                return;
            }

            pointers.set(e.pointerId, local(e));

            if (pointers.size === 1) {
                start = local(e);
                moved = false;
            } else if (pointers.size === 2) {
                pinch = pinchState();
                moved = true;
                vp.setPointerCapture(e.pointerId);
            }
        };

        const onMove = (e: PointerEvent) => {
            const previous = pointers.get(e.pointerId);

            if (!previous) {
                return;
            }

            const point = local(e);
            pointers.set(e.pointerId, point);

            if (pointers.size >= 2 && pinch) {
                const next = pinchState();
                const zoomed = zoomAt(
                    view.current,
                    next.distance / (pinch.distance || 1),
                    next.mid.x,
                    next.mid.y,
                    MIN_SCALE,
                    MAX_SCALE,
                );
                apply({
                    ...zoomed,
                    x: zoomed.x + next.mid.x - pinch.mid.x,
                    y: zoomed.y + next.mid.y - pinch.mid.y,
                });
                pinch = next;

                return;
            }

            if (!moved && start) {
                if (
                    Math.hypot(point.x - start.x, point.y - start.y) <
                    DRAG_THRESHOLD
                ) {
                    return;
                }

                moved = true;
                vp.setPointerCapture(e.pointerId);
                setDragging(true);
            }

            apply({
                ...view.current,
                x: view.current.x + point.x - previous.x,
                y: view.current.y + point.y - previous.y,
            });
        };

        const onUp = (e: PointerEvent) => {
            if (!pointers.delete(e.pointerId)) {
                return;
            }

            if (pointers.size < 2) {
                pinch = null;
            }

            if (pointers.size === 0) {
                if (moved) {
                    swallowClick = true;
                    // A click (if any) fires straight after pointerup; drop the flag if none came.
                    window.setTimeout(() => (swallowClick = false), 0);
                }

                moved = false;
                start = null;
                setDragging(false);
            }
        };

        const onClick = (e: MouseEvent) => {
            if (swallowClick) {
                e.preventDefault();
                e.stopPropagation();
                swallowClick = false;
            }
        };

        const onWheel = (e: WheelEvent) => {
            e.preventDefault();
            const point = local(e);

            // A trackpad scrolling sideways (and not pinching) pans; a mouse wheel or a pinch zooms.
            if (!e.ctrlKey && Math.abs(e.deltaX) > Math.abs(e.deltaY)) {
                apply({
                    ...view.current,
                    x: view.current.x - e.deltaX,
                    y: view.current.y - e.deltaY,
                });

                return;
            }

            apply(
                zoomAt(
                    view.current,
                    wheelFactor(e.deltaY, e.deltaMode, e.ctrlKey),
                    point.x,
                    point.y,
                ),
            );
        };

        // Links and pictures would otherwise start the browser's own drag-and-drop.
        const onDragStart = (e: DragEvent) => e.preventDefault();

        vp.addEventListener('pointerdown', onDown);
        vp.addEventListener('dragstart', onDragStart);
        vp.addEventListener('pointermove', onMove);
        vp.addEventListener('pointerup', onUp);
        vp.addEventListener('pointercancel', onUp);
        vp.addEventListener('click', onClick, true);
        vp.addEventListener('wheel', onWheel, { passive: false });

        return () => {
            vp.removeEventListener('pointerdown', onDown);
            vp.removeEventListener('dragstart', onDragStart);
            vp.removeEventListener('pointermove', onMove);
            vp.removeEventListener('pointerup', onUp);
            vp.removeEventListener('pointercancel', onUp);
            vp.removeEventListener('click', onClick, true);
            vp.removeEventListener('wheel', onWheel);
        };
    }, [apply]);

    /** Arrow keys pan, + and - zoom, 0 shows everything. For the focused canvas only. */
    const onKeyDown = useCallback(
        (e: ReactKeyboardEvent<HTMLDivElement>) => {
            if (e.target !== e.currentTarget) {
                return;
            }

            const step = 60;
            const pan: Record<string, [number, number]> = {
                ArrowLeft: [step, 0],
                ArrowRight: [-step, 0],
                ArrowUp: [0, step],
                ArrowDown: [0, -step],
            };

            if (pan[e.key]) {
                e.preventDefault();
                const [dx, dy] = pan[e.key];
                apply(
                    {
                        ...view.current,
                        x: view.current.x + dx,
                        y: view.current.y + dy,
                    },
                    true,
                );
            } else if (e.key === '+' || e.key === '=') {
                e.preventDefault();
                zoomBy(1.2);
            } else if (e.key === '-' || e.key === '_') {
                e.preventDefault();
                zoomBy(1 / 1.2);
            } else if (e.key === '0') {
                e.preventDefault();
                fit();
            }
        },
        [apply, fit, zoomBy],
    );

    return {
        viewport,
        content,
        zoom,
        dragging,
        zoomBy,
        fit,
        focus,
        pin,
        onKeyDown,
    };
}
