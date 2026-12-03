/**
 * Pan and zoom maths for a canvas drawn with `transform: translate(x, y) scale(k)` (transform-origin top left). Pure
 * functions: the hook (resources/js/hooks/use-pan-zoom.ts) owns the pointer events and the DOM writes.
 */

export type View = { x: number; y: number; k: number };

export const MIN_SCALE = 0.2;
export const MAX_SCALE = 2;

/** The scale kept between the limits. */
export function clampScale(
    k: number,
    min: number = MIN_SCALE,
    max: number = MAX_SCALE,
): number {
    return Math.min(max, Math.max(min, k));
}

/**
 * The view after zooming by `factor` around a point of the viewport (px, py): the content under that point stays under
 * it. The scale is kept between the limits.
 */
export function zoomAt(
    view: View,
    factor: number,
    px: number,
    py: number,
    min: number = MIN_SCALE,
    max: number = MAX_SCALE,
): View {
    const k = clampScale(view.k * factor, min, max);
    const ratio = k / view.k;

    return {
        x: px - (px - view.x) * ratio,
        y: py - (py - view.y) * ratio,
        k,
    };
}

/**
 * The view showing the whole content (width w, height h) centred in a viewport (vw, vh), with `padding` pixels around
 * it. Never zoomed in past 1, never below the minimum scale.
 */
export function fitView(
    w: number,
    h: number,
    vw: number,
    vh: number,
    padding = 32,
    min: number = MIN_SCALE,
): View {
    if (w <= 0 || h <= 0 || vw <= 0 || vh <= 0) {
        return { x: 0, y: 0, k: 1 };
    }

    const k = clampScale(
        Math.min((vw - padding * 2) / w, (vh - padding * 2) / h, 1),
        min,
        1,
    );

    return { x: (vw - w * k) / 2, y: (vh - h * k) / 2, k };
}

/**
 * The view that puts a box of the content (left, top, width, height, in unscaled content pixels) in the middle of the
 * viewport horizontally, and either `top` pixels from the top or in the middle vertically.
 */
export function centreOn(
    box: { left: number; top: number; width: number; height: number },
    vw: number,
    vh: number,
    k: number,
    top: number | null = null,
): View {
    return {
        x: vw / 2 - (box.left + box.width / 2) * k,
        y:
            top === null
                ? vh / 2 - (box.top + box.height / 2) * k
                : top - box.top * k,
        k,
    };
}

/** The wheel's zoom factor: a smooth exponential of the scroll distance (pixels; lines count as 16). */
export function wheelFactor(
    deltaY: number,
    deltaMode: number,
    pinch: boolean,
): number {
    const pixels =
        deltaMode === 1 ? deltaY * 16 : deltaMode === 2 ? deltaY * 400 : deltaY;

    return Math.exp(-pixels * (pinch ? 0.01 : 0.0015));
}
