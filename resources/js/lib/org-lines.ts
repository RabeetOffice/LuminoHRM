import { manager } from '@/routes/organization-chart';
import type { LineChange } from '@/lib/org-layout';

/** The first message of a Laravel JSON error ({message, errors: {field: [..]}}), or null. */
export function errorMessage(body: unknown): string | null {
    if (typeof body !== 'object' || body === null) {
        return null;
    }

    const { errors, message } = body as {
        errors?: Record<string, unknown>;
        message?: unknown;
    };

    for (const list of Object.values(errors ?? {})) {
        const first = Array.isArray(list) ? list[0] : list;

        if (typeof first === 'string' && first !== '') {
            return first;
        }
    }

    return typeof message === 'string' && message !== '' ? message : null;
}

/** Laravel's XSRF-TOKEN cookie (it is URL-encoded), which it accepts back as the X-XSRF-TOKEN header. */
function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * Saves one person's reporting line (PATCH organization-chart/{id}/manager). Resolves when saved; rejects with an Error
 * whose message is the server's reason (a loop, a person who left, no permission ...).
 */
export async function saveLine(
    personId: number,
    change: LineChange,
): Promise<void> {
    let response: Response;

    try {
        response = await fetch(manager.url(personId), {
            method: 'PATCH',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify(change),
        });
    } catch {
        throw new Error('Could not reach the server. The change was undone.');
    }

    if (!response.ok) {
        const body: unknown = await response.json().catch(() => null);

        throw new Error(
            errorMessage(body) ??
                (response.status === 403
                    ? 'You are not allowed to change reporting lines.'
                    : 'Could not save the change. It was undone.'),
        );
    }
}
