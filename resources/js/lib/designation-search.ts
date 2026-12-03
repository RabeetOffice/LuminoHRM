/**
 * Matching for the employee form's designation picker. Typing filters the department's designations without regard to
 * case or extra spaces; besides the names that contain what was typed it also offers "similar" ones: names sharing a
 * word with it, or with a word a small typo away ("devloper" finds "Developer", "social" finds "Social Media
 * Marketing"). Best matches first: the exact name, then names starting with the text, then names containing it, then
 * the similar ones; alphabetical within each group.
 */

export type DesignationChoice = { id: number; name: string };

/** Lower case, single spaces, trimmed: how two names are compared ("  Sr.  Developer" equals "sr. developer"). */
export function designationKey(value: string): string {
    return value.trim().replace(/\s+/g, ' ').toLowerCase();
}

/** The words of a name worth comparing: letters and digits only, at least 3 long ("of", "sr" and "&" are left out). */
function words(value: string): string[] {
    return designationKey(value)
        .split(/[^\p{L}\p{N}]+/u)
        .filter((word) => word.length >= 3);
}

/** The Levenshtein distance, stopping early once it is above $limit (then $limit + 1 is returned). */
export function editDistance(a: string, b: string, limit = 3): number {
    if (Math.abs(a.length - b.length) > limit) {
        return limit + 1;
    }

    let previous = Array.from({ length: b.length + 1 }, (_, i) => i);

    for (let i = 1; i <= a.length; i++) {
        const current = [i];
        let best = i;

        for (let j = 1; j <= b.length; j++) {
            const cost = a[i - 1] === b[j - 1] ? 0 : 1;
            current[j] = Math.min(
                previous[j] + 1,
                current[j - 1] + 1,
                previous[j - 1] + cost,
            );
            best = Math.min(best, current[j]);
        }

        if (best > limit) {
            return limit + 1;
        }

        previous = current;
    }

    return previous[b.length];
}

/** How many typos a word of this length may have and still count as the same word. */
function allowedTypos(length: number): number {
    return length <= 4 ? 0 : length <= 7 ? 1 : 2;
}

/** Two words are alike when equal, one starts the other (4+ letters typed), or a typo or two apart. */
function wordsAlike(typed: string, word: string): boolean {
    if (typed === word) {
        return true;
    }

    if (typed.length >= 4 && word.startsWith(typed)) {
        return true;
    }

    const typos = allowedTypos(Math.min(typed.length, word.length));

    return typos > 0 && editDistance(typed, word, typos) <= typos;
}

/** True when a name is "similar" to the typed text (see the file comment). */
export function isSimilar(name: string, query: string): boolean {
    const key = designationKey(name);
    const typed = designationKey(query);

    if (typed === '') {
        return false;
    }

    const whole = allowedTypos(typed.length);

    if (whole > 0 && editDistance(key, typed, whole) <= whole) {
        return true;
    }

    const nameWords = words(name);

    return words(query).some((t) => nameWords.some((w) => wordsAlike(t, w)));
}

/**
 * The designations to list for the typed text, best first (see the file comment), and whether one is named exactly
 * that (then "Create ..." is not offered). An empty text lists them all, alphabetically.
 */
export function searchDesignations<T extends DesignationChoice>(
    designations: T[],
    query: string,
): { matches: T[]; exact: T | null } {
    const typed = designationKey(query);
    const byName = [...designations].sort((a, b) =>
        a.name.localeCompare(b.name),
    );

    if (typed === '') {
        return { matches: byName, exact: null };
    }

    const rank = (d: T): number => {
        const key = designationKey(d.name);

        if (key === typed) {
            return 0;
        }

        if (key.startsWith(typed)) {
            return 1;
        }

        if (key.includes(typed)) {
            return 2;
        }

        return isSimilar(d.name, query) ? 3 : 4;
    };

    const ranked = byName
        .map((d) => ({ d, r: rank(d) }))
        .filter(({ r }) => r < 4)
        .sort((a, b) => a.r - b.r);

    return {
        matches: ranked.map(({ d }) => d),
        exact: ranked.find(({ r }) => r === 0)?.d ?? null,
    };
}
