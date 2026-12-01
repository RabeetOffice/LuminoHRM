<?php

it('has a manifest whose icons exist at the stated size', function () {
    $manifest = json_decode((string) file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest['display'])->toBe('standalone')
        ->and($manifest['start_url'])->toBe('/dashboard')
        ->and(array_column($manifest['icons'], 'purpose'))->toContain('any')->toContain('maskable');

    foreach ($manifest['icons'] as $icon) {
        [$width, $height] = getimagesize(public_path($icon['src']));

        expect("{$width}x{$height}")->toBe($icon['sizes']);
    }
});

it('links the manifest from the sign-in page and has the worker and its offline page', function () {
    $this->withoutVite()->get('/login')->assertOk()->assertSee('rel="manifest" href="/manifest.webmanifest"', false);

    expect(file_get_contents(public_path('sw.js')))->toContain("'/offline.html'")
        ->and(is_file(public_path('offline.html')))->toBeTrue();
});
