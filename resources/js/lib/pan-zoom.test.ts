import { describe, expect, it } from 'vitest';
import {
    MAX_SCALE,
    MIN_SCALE,
    centreOn,
    clampScale,
    fitView,
    wheelFactor,
    zoomAt,
} from '@/lib/pan-zoom';

describe('clampScale', () => {
    it('keeps the scale between the limits', () => {
        expect(clampScale(0.01)).toBe(MIN_SCALE);
        expect(clampScale(9)).toBe(MAX_SCALE);
        expect(clampScale(1.3)).toBe(1.3);
    });
});

describe('zoomAt', () => {
    it('keeps the point under the cursor in place', () => {
        const view = { x: 40, y: 20, k: 1 };
        const next = zoomAt(view, 2, 140, 120);
        // Content point under (140, 120) before: ((140 - 40) / 1, (120 - 20) / 1) = (100, 100).
        expect((140 - next.x) / next.k).toBeCloseTo(100);
        expect((120 - next.y) / next.k).toBeCloseTo(100);
        expect(next.k).toBe(2);
    });

    it('stops at the limits without moving the view', () => {
        const view = { x: 10, y: 10, k: MAX_SCALE };
        expect(zoomAt(view, 3, 50, 50)).toEqual(view);
    });
});

describe('fitView', () => {
    it('shrinks a large chart to fit and centres it', () => {
        const v = fitView(2000, 500, 1064, 600, 32);
        expect(v.k).toBeCloseTo(0.5);
        expect(v.x).toBeCloseTo((1064 - 1000) / 2);
        expect(v.y).toBeCloseTo((600 - 250) / 2);
    });

    it('never zooms a small chart in past 100%', () => {
        expect(fitView(200, 100, 1000, 800).k).toBe(1);
    });

    it('answers the identity for an empty box', () => {
        expect(fitView(0, 0, 100, 100)).toEqual({ x: 0, y: 0, k: 1 });
    });
});

describe('centreOn', () => {
    it('centres a box horizontally and pins it near the top', () => {
        const v = centreOn(
            { left: 500, top: 0, width: 200, height: 100 },
            1000,
            600,
            1,
            24,
        );
        expect(v).toEqual({ x: 1000 / 2 - 600, y: 24, k: 1 });
    });

    it('centres a box both ways', () => {
        const v = centreOn(
            { left: 0, top: 0, width: 100, height: 100 },
            400,
            400,
            2,
        );
        expect(v).toEqual({ x: 100, y: 100, k: 2 });
    });
});

describe('wheelFactor', () => {
    it('zooms in when scrolling up and out when scrolling down', () => {
        expect(wheelFactor(-100, 0, false)).toBeGreaterThan(1);
        expect(wheelFactor(100, 0, false)).toBeLessThan(1);
    });

    it('treats line mode as 16 pixels a line', () => {
        expect(wheelFactor(3, 1, false)).toBeCloseTo(wheelFactor(48, 0, false));
    });
});
