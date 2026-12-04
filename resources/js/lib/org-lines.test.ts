import { describe, expect, it } from 'vitest';
import { errorMessage } from '@/lib/org-lines';

describe('errorMessage', () => {
    it('prefers the first field error', () => {
        expect(
            errorMessage({
                message: 'The given data was invalid.',
                errors: {
                    manager_id: [
                        'This would make the reporting line loop back on itself.',
                    ],
                },
            }),
        ).toBe('This would make the reporting line loop back on itself.');
    });

    it('falls back to the message, then null', () => {
        expect(errorMessage({ message: 'Forbidden' })).toBe('Forbidden');
        expect(errorMessage({})).toBeNull();
        expect(errorMessage(null)).toBeNull();
    });
});
