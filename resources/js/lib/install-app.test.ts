import { expect, it, vi } from 'vitest';
import { canInstall, initializeInstallApp, installApp } from './install-app';

function setup(standalone: boolean) {
    const target = new EventTarget();
    vi.stubGlobal(
        'window',
        Object.assign(target, {
            isSecureContext: false,
            matchMedia: () => ({ matches: standalone }),
        }),
    );
    vi.stubGlobal('navigator', {});
    initializeInstallApp();

    return target;
}

function makeOffer(prompt: () => Promise<unknown>) {
    return Object.assign(
        new Event('beforeinstallprompt', { cancelable: true }),
        { prompt, userChoice: Promise.resolve() },
    );
}

it('keeps the offer, and uses it only once', async () => {
    const prompt = vi.fn(() => Promise.resolve());
    const offer = makeOffer(prompt);
    setup(false).dispatchEvent(offer);

    expect(offer.defaultPrevented).toBe(true);
    expect(canInstall()).toBe(true);

    await installApp();
    await installApp();

    expect(prompt).toHaveBeenCalledTimes(1);
    expect(canInstall()).toBe(false);
});

it('offers nothing inside the installed app', () => {
    setup(true).dispatchEvent(makeOffer(() => Promise.resolve()));

    expect(canInstall()).toBe(false);
});

it('survives a prompt the browser refuses', async () => {
    setup(false).dispatchEvent(
        makeOffer(() => Promise.reject(new Error('refused'))),
    );

    await expect(installApp()).resolves.toBeUndefined();
    expect(canInstall()).toBe(false);
});
