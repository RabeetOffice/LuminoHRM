import { expect, it } from 'vitest';
import { leavesPage } from './use-unsaved-changes';

it('asks only for a real navigation, not for hovering a link or saving', () => {
    expect(leavesPage({ method: 'get', prefetch: false })).toBe(true);
    expect(leavesPage({ method: 'get', prefetch: true })).toBe(false);
    expect(leavesPage({ method: 'post', prefetch: false })).toBe(false);
    expect(leavesPage({ method: 'put', prefetch: false })).toBe(false);
});
