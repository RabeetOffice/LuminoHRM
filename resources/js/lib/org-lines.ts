import type { Pos } from '@/lib/org-arrange';
import type { LineChange } from '@/lib/org-layout';
import { manager, positions } from '@/routes/organization-chart';
import { reset } from '@/routes/organization-chart/positions';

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

/** A JSON request to the chart's endpoints. Resolves with the body; rejects with an Error in words. */
async function send(
    url: string,
    method: 'PATCH' | 'PUT' | 'DELETE',
    body: unknown,
    fallback: { forbidden: string; failed: string },
): Promise<unknown> {
    let response: Response;

    try {
        response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
    } catch {
        throw new Error('Could not reach the server. The change was undone.');
    }

    const json: unknown = await response.json().catch(() => null);

    if (!response.ok) {
        throw new Error(
            errorMessage(json) ??
                (response.status === 403
                    ? fallback.forbidden
                    : fallback.failed),
        );
    }

    return json;
}

/**
 * Saves one person's reporting line (PATCH organization-chart/{id}/manager). Resolves when saved; rejects with an Error
 * whose message is the server's reason (a loop, a person who left, no permission ...).
 */
export async function saveLine(
    personId: number,
    change: LineChange,
): Promise<void> {
    await send(manager.url(personId), 'PATCH', change, {
        forbidden: 'You are not allowed to change reporting lines.',
        failed: 'Could not save the change. It was undone.',
    });
}

/** The body of PUT organization-chart/positions: null x and y remove a saved spot. */
export function positionsBody(changes: ReadonlyMap<number, Pos | null>): {
    positions: Array<{ id: number; x: number | null; y: number | null }>;
} {
    return {
        positions: [...changes].map(([id, p]) => ({
            id,
            x: p === null ? null : Math.round(p.x),
            y: p === null ? null : Math.round(p.y),
        })),
    };
}

/** Saves card positions on the shared layout (PUT organization-chart/positions). */
export async function savePositions(
    changes: ReadonlyMap<number, Pos | null>,
): Promise<void> {
    if (changes.size === 0) {
        return;
    }

    await send(positions.url(), 'PUT', positionsBody(changes), {
        forbidden: 'You are not allowed to arrange the chart.',
        failed: 'Could not save the layout.',
    });
}

/** Clears the shared layout (DELETE organization-chart/positions, "Auto arrange"). */
export async function resetPositions(): Promise<void> {
    await send(reset.url(), 'DELETE', undefined, {
        forbidden: 'You are not allowed to arrange the chart.',
        failed: 'Could not reset the layout.',
    });
}
