<?php

declare(strict_types=1);

namespace Maize\Blender\Support;

use Closure;
use Maize\Blender\Blender;
use Symfony\Component\Process\ExecutableFinder;

/**
 * In-memory cache of the detected Blender versions, shared by every
 * Blender instance of the PHP process (so long-running workers and
 * Octane detect the version only once).
 *
 * Entries are keyed by the binary as configured, the executable it resolves
 * to (through $PATH and symlinks) and that file's modification time: replacing
 * or upgrading Blender invalidates them. Failures are never cached.
 *
 * @internal Use {@see Blender::version()} and {@see Blender::flushVersionCache()}.
 */
final class VersionCache
{
    /** @var array<string, array<string, string>> versions by binary, then by resolved executable and mtime */
    private static array $versions = [];

    /**
     * The cached version of the given binary, detected with the callback when missing or stale.
     *
     * @param  Closure(): string  $detect
     */
    public static function remember(string $binary, Closure $detect): string
    {
        $fingerprint = self::fingerprint($binary);

        if (isset(self::$versions[$binary][$fingerprint])) {
            return self::$versions[$binary][$fingerprint];
        }

        $version = $detect();

        // A single entry per binary: a stale fingerprint is replaced, not accumulated.
        self::$versions[$binary] = [$fingerprint => $version];

        return $version;
    }

    /**
     * Forget the version of the given binary, or of every binary.
     */
    public static function flush(?string $binary = null): void
    {
        if ($binary === null) {
            self::$versions = [];
        } else {
            unset(self::$versions[$binary]);
        }
    }

    /**
     * Identifies the executable the binary currently resolves to.
     */
    private static function fingerprint(string $binary): string
    {
        $path = str_contains($binary, '/') || str_contains($binary, '\\')
            ? $binary
            : (new ExecutableFinder)->find($binary);

        $real = $path === null ? false : realpath($path);

        if ($real === false) {
            return '';
        }

        clearstatcache(true, $real);
        $mtime = @filemtime($real);

        return $real.'@'.($mtime === false ? '' : $mtime);
    }
}
