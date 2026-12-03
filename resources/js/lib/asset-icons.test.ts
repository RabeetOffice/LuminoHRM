import { Laptop, Package } from 'lucide-react';
import { describe, expect, it } from 'vitest';
import { assetIcon, assetKind, kindOf } from '@/lib/asset-icons';

describe('kindOf', () => {
    it.each([
        ['Laptop', 'laptop'],
        ['NOTEBOOKS', 'laptop'],
        ['MacBook Pro 14', 'laptop'],
        ['Desktop', 'desktop'],
        ['PC', 'desktop'],
        ['Monitor', 'monitor'],
        ['Mouse', 'mouse'],
        ['Keyboard', 'keyboard'],
        ['Headset', 'headset'],
        ['Headphones', 'headset'],
        ['Phone', 'phone'],
        ['Mobile Phone', 'phone'],
        ['Tablet', 'tablet'],
        ['iPad Air', 'tablet'],
        ['Charger & Cable', 'charger'],
        ['Laptop charger', 'charger'],
        ['USB-C cable', 'charger'],
        ['Webcam', 'webcam'],
        ['Printer', 'printer'],
        ['Router', 'network'],
        ['Network Device', 'network'],
        ['Chair', 'chair'],
        ['Desk', 'desk'],
        ['SIM Card', 'sim'],
        ['USB drive', 'usb'],
        ['Hard Drive', 'storage'],
        ['External SSD', 'storage'],
        ['Bag', 'bag'],
        ['Laptop backpack', 'bag'],
        ['Licence', 'licence'],
    ] as const)('reads "%s" as %s', (text, kind) => {
        expect(kindOf(text)).toBe(kind);
    });

    it('does not read a desktop as a desk, or a compound word as a part of it', () => {
        expect(kindOf('Desktop')).toBe('desktop');
        expect(kindOf('Desks')).toBe('desk');
    });

    it('answers null for nothing it knows', () => {
        expect(kindOf('Other')).toBeNull();
        expect(kindOf('')).toBeNull();
        expect(kindOf(null)).toBeNull();
    });
});

describe('assetKind', () => {
    it('trusts the category first', () => {
        expect(assetKind('Bag', 'Dell laptop sleeve')).toBe('bag');
        expect(assetKind('Monitor', 'HDMI cable')).toBe('monitor');
    });

    it('falls back to the asset name when the category is generic', () => {
        expect(assetKind('Other', 'Logitech mouse')).toBe('mouse');
        expect(assetKind('Accessories', 'Dell 24" monitor')).toBe('monitor');
    });

    it('answers other when neither says', () => {
        expect(assetKind('Other', 'Thing')).toBe('other');
        expect(assetKind(null)).toBe('other');
    });
});

describe('assetIcon', () => {
    it('maps kinds to icons', () => {
        expect(assetIcon('Laptops')).toBe(Laptop);
        expect(assetIcon('Other')).toBe(Package);
    });
});
