import { describe, expect, it } from 'vitest';
import {
    designationKey,
    editDistance,
    isSimilar,
    searchDesignations,
} from '@/lib/designation-search';

const production = [
    'Developer',
    'Junior Developer',
    'Sr. Developer',
    'Head of Development',
    'Social Media Marketing',
    'Junior Social Media Marketing',
    'Video Editor',
    'Designer',
    'Content Writer',
].map((name, i) => ({ id: i + 1, name }));

const names = (query: string) =>
    searchDesignations(production, query).matches.map((d) => d.name);

describe('designationKey', () => {
    it('ignores case and extra spaces', () => {
        expect(designationKey('  Sr.   DEVELOPER ')).toBe('sr. developer');
    });
});

describe('editDistance', () => {
    it('counts single-letter edits and stops past the limit', () => {
        expect(editDistance('devloper', 'developer')).toBe(1);
        expect(editDistance('kitten', 'sitting')).toBe(3);
        expect(editDistance('abc', 'xyzxyzxyz', 2)).toBe(3);
    });
});

describe('searchDesignations', () => {
    it('lists everything alphabetically for an empty search', () => {
        expect(names('')).toEqual(production.map((d) => d.name).sort());
        expect(searchDesignations(production, ' ').exact).toBeNull();
    });

    it('filters case-insensitively, exact match first, then starts-with, then contains', () => {
        expect(names('developer').slice(0, 3)).toEqual([
            'Developer',
            'Junior Developer',
            'Sr. Developer',
        ]);
        expect(searchDesignations(production, 'DEVELOPER').exact?.name).toBe(
            'Developer',
        );
    });

    it('finds names a typo away', () => {
        expect(names('devloper')).toContain('Developer');
        expect(names('devloper')).toContain('Sr. Developer');
        expect(searchDesignations(production, 'devloper').exact).toBeNull();
    });

    it('finds names sharing a word', () => {
        expect(names('social')).toEqual([
            'Social Media Marketing',
            'Junior Social Media Marketing',
        ]);
        expect(names('media manager')).toContain('Social Media Marketing');
    });

    it('offers nothing unrelated', () => {
        expect(names('accountant')).toEqual([]);
        expect(isSimilar('Video Editor', 'of')).toBe(false);
    });
});
