/**
 * Zoom and pan of the office stage (p5.polish). Pure helpers: the stage is scaled by a CSS
 * transform (origin top left), so the view is a scale and a translation, clamped so the stage
 * always covers its viewport. Nothing here animates: a zoom or pan is the owner's own input,
 * applied at once, which is also what reduced motion asks for.
 */
export interface View {
    zoom: number;
    /** Translation in viewport pixels (zero or negative). */
    x: number;
    y: number;
}

export const MIN_ZOOM = 1;
export const MAX_ZOOM = 3;
export const ZOOM_STEP = 0.5;
export const HOME: View = { zoom: 1, x: 0, y: 0 };

const clamp = (v: number, lo: number, hi: number) =>
    Math.max(lo, Math.min(hi, v));

/** Keeps the scaled stage covering the viewport (width `w`, height `h`). */
export function clampView(view: View, w: number, h: number): View {
    const zoom = clamp(view.zoom, MIN_ZOOM, MAX_ZOOM);
    return {
        zoom,
        x: clamp(view.x, -(zoom - 1) * w, 0) || 0,
        y: clamp(view.y, -(zoom - 1) * h, 0) || 0,
    };
}

/** Zoom to `zoom`, keeping the viewport point (cx, cy) fixed under the pointer or center. */
export function zoomView(
    view: View,
    zoom: number,
    w: number,
    h: number,
    cx: number = w / 2,
    cy: number = h / 2,
): View {
    const z = clamp(zoom, MIN_ZOOM, MAX_ZOOM);
    const k = z / view.zoom;
    return clampView(
        { zoom: z, x: cx - (cx - view.x) * k, y: cy - (cy - view.y) * k },
        w,
        h,
    );
}

export function panView(
    view: View,
    dx: number,
    dy: number,
    w: number,
    h: number,
): View {
    return clampView({ ...view, x: view.x + dx, y: view.y + dy }, w, h);
}

export const transformOf = (view: View): string =>
    `translate(${view.x}px, ${view.y}px) scale(${view.zoom})`;
