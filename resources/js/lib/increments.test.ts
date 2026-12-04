import { describe, expect, test } from 'vitest';
import {
    cycleText,
    decisionPill,
    duePill,
    dueWhen,
    percentBetween,
    raiseBy,
    signedPercent,
} from '@/lib/increments';

describe('raiseBy', () => {
    test('adds the percentage and rounds half up to a whole rupee', () => {
        expect(raiseBy(6_000_000, 1000)).toBe(6_600_000);
        expect(raiseBy(4_525_000, 850)).toBe(4_909_600); // 49,096.25 -> 49,096
        expect(raiseBy(100_100, 5000)).toBe(150_200); // 1,501.50 -> 1,502
        expect(raiseBy(6_000_000, 0)).toBe(6_000_000);
    });
});

describe('percentBetween', () => {
    test('gives basis points, rounded half up', () => {
        expect(percentBetween(6_000_000, 6_600_000)).toBe(1000);
        expect(percentBetween(3_000_000, 3_100_000)).toBe(333);
        expect(percentBetween(6_000_000, 5_700_000)).toBe(-500);
        expect(percentBetween(0, 100)).toBeNull();
    });
});

describe('labels', () => {
    test('due pills and words', () => {
        expect(duePill('overdue')).toEqual({ label: 'Overdue', tone: 'red' });
        expect(duePill('nonsense').label).toBe('Upcoming');
        expect(dueWhen('overdue', 0)).toBe('Overdue');
        expect(dueWhen('due_this_month', 0)).toBe('This month');
        expect(dueWhen('due_next_month', 1)).toBe('Tomorrow');
        expect(dueWhen('upcoming', 40)).toBe('In 40 days');
    });

    test('decisions, percentages and cycles', () => {
        expect(decisionPill('approved').tone).toBe('green');
        expect(signedPercent(850)).toBe('+8.5%');
        expect(signedPercent(-500)).toBe('-5%');
        expect(signedPercent(0)).toBe('0%');
        expect(cycleText(6)).toBe('Every 6 months');
        expect(cycleText(1)).toBe('Every month');
    });
});
