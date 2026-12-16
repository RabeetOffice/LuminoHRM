<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The places a user is signed in (rows of the "database" session driver), for
 * Settings > Security, and signing one or all of the others out.
 *
 * The browser never sees a raw session id (that is the cookie value): each row
 * gets a keyed hash instead, and a sign-out looks the row up by that hash among
 * the user's own sessions only.
 */
class ActiveSessions
{
    public static function enabled(): bool
    {
        return config('session.driver') === 'database';
    }

    /** @return list<array{key: string, browser: string, platform: string, is_mobile: bool, ip_address: ?string, last_active: string, is_current: bool}> */
    public static function list(User $user, string $currentId): array
    {
        if (! self::enabled()) {
            return [];
        }

        return array_values(self::query($user)
            ->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(function ($row) use ($currentId) {
                $agent = self::describeAgent((string) $row->user_agent);

                return [
                    'key' => self::key($row->id),
                    'browser' => $agent['browser'],
                    'platform' => $agent['platform'],
                    'is_mobile' => $agent['is_mobile'],
                    'ip_address' => is_string($row->ip_address) ? $row->ip_address : null,
                    'last_active' => Carbon::createFromTimestamp($row->last_activity)->diffForHumans(),
                    'is_current' => hash_equals($row->id, $currentId),
                ];
            })
            // The current device first, then the most recent.
            ->sortByDesc('is_current')
            ->all());
    }

    /** Sign one other session out. Returns false when the key matches none of the user's other sessions. */
    public static function end(User $user, string $key, string $currentId): bool
    {
        if (! self::enabled()) {
            return false;
        }

        $id = self::query($user)->pluck('id')
            ->first(fn ($id) => hash_equals(self::key($id), $key));

        if ($id === null || hash_equals($id, $currentId)) {
            return false;
        }

        self::query($user)->where('id', $id)->delete();
        self::rotateRememberToken($user);

        return true;
    }

    /** Sign out every session but the current one. Returns how many were ended. */
    public static function endOthers(User $user, string $currentId): int
    {
        $count = self::enabled()
            ? self::query($user)->where('id', '!=', $currentId)->count()
            : 0;

        EndOtherSessions::for($user, $currentId);

        return $count;
    }

    /**
     * A "remember me" cookie on the signed-out device would sign it straight back in,
     * so the token behind every remember cookie is replaced.
     */
    private static function rotateRememberToken(User $user): void
    {
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
    }

    private static function query(User $user): Builder
    {
        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey());
    }

    public static function key(string $sessionId): string
    {
        return substr(hash_hmac('sha256', $sessionId, (string) config('app.key')), 0, 32);
    }

    /** @return array{browser: string, platform: string, is_mobile: bool} */
    public static function describeAgent(string $agent): array
    {
        $browser = match (true) {
            $agent === '' => 'Unknown browser',
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($agent, 'Firefox/') || str_contains($agent, 'FxiOS') => 'Firefox',
            str_contains($agent, 'Chrome/') || str_contains($agent, 'CriOS') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'Unknown browser',
        };

        $platform = match (true) {
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS X') || str_contains($agent, 'Macintosh') => 'Mac',
            str_contains($agent, 'CrOS') => 'ChromeOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => 'Unknown device',
        };

        return [
            'browser' => $browser,
            'platform' => $platform,
            'is_mobile' => in_array($platform, ['iPhone', 'iPad', 'Android'], true) || str_contains($agent, 'Mobile'),
        ];
    }
}
