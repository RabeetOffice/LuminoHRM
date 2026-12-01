import { useSyncExternalStore } from 'react';
import { toast } from 'sonner';

type InstallOffer = Event & {
    prompt: () => Promise<unknown>;
    userChoice: Promise<unknown>;
};

// The browser makes this offer once, often before the account menu exists, so it is kept here.
let offer: InstallOffer | null = null;
const listeners = new Set<() => void>();

function setOffer(next: InstallOffer | null) {
    offer = next;
    listeners.forEach((listener) => listener());
}

function subscribe(listener: () => void) {
    listeners.add(listener);

    return () => {
        listeners.delete(listener);
    };
}

export function canInstall(): boolean {
    return offer !== null;
}

/** An offer can be shown once; the browser makes a new one if this one is turned down. */
export async function installApp(): Promise<void> {
    const current = offer;

    if (!current) {
        return;
    }

    setOffer(null);

    try {
        await current.prompt();
        await current.userChoice;
    } catch {
        // The browser withdrew the offer; nothing was installed.
    }
}

export function useCanInstall(): boolean {
    return useSyncExternalStore(subscribe, canInstall, () => false);
}

export function initializeInstallApp(): void {
    if (typeof window === 'undefined') {
        return;
    }

    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        const standalone = window.matchMedia(
            '(display-mode: standalone)',
        ).matches;
        setOffer(standalone ? null : (event as InstallOffer));
    });

    window.addEventListener('appinstalled', () => {
        setOffer(null);
        toast.success(
            'Lumino HRM is installed. Open it from your desktop, taskbar or home screen.',
        );
    });

    if ('serviceWorker' in navigator && window.isSecureContext) {
        navigator.serviceWorker
            .register('/sw.js', { scope: '/', updateViaCache: 'none' })
            .catch(() => {});
    }
}
