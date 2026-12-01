<?php

// The release holds only part of resources/. Without the changelog the live site reports version 0.0.0
// and never offers an update, so both scripts must copy it and refuse a release that lacks it.
it('stages the changelog and refuses a release without it', function (string $script, string $copy, string $check) {
    expect(file_get_contents(dirname(__DIR__, 3)."/scripts/{$script}"))->toContain($copy)->toContain($check);
})->with([
    'GitHub' => ['deploy-stage.sh', 'cp resources/changelog.php "$STAGE/resources/changelog.php"', '    resources/changelog.php \\'],
    'manual' => ['deploy.ps1', "Copy-Item -LiteralPath (Join-Path \$RepoRoot 'resources\\changelog.php')", "'resources\\changelog.php', 'deploy"],
]);
