<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

/**
 * Where a tool's socket goes (the suite's `docs/plan/socket_paths.md`): in the dev build (`APP_ENV=local`) in
 * `~/.dev/<tool>/`, so a deep checkout stays under the socket path limit; a worktree gets its own socket there,
 * named with a hash of its path. Everywhere else (the PHAR, the tests) in `<home>/run/`, as before.
 */
final class SocketPath
{
    public const string DEV_FOLDER = '.dev';

    public static function resolve(string $tool, string $home, string $file, string $environment, ?string $userHome, ?string $checkout): string
    {
        if ($environment !== 'local' || $userHome === null || $userHome === '') {
            return rtrim($home, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'run'.DIRECTORY_SEPARATOR.$file;
        }

        $hash = $checkout === null ? null : self::worktreeHash($checkout);
        if ($hash !== null) {
            $file = pathinfo($file, PATHINFO_FILENAME)."-{$hash}".(pathinfo($file, PATHINFO_EXTENSION) === '' ? '' : '.'.pathinfo($file, PATHINFO_EXTENSION));
        }

        return rtrim($userHome, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.self::DEV_FOLDER.DIRECTORY_SEPARATOR.$tool.DIRECTORY_SEPARATOR.$file;
    }

    /**
     * The socket for this process: its environment, the user's home and, outside a PHAR, the checkout.
     */
    public static function current(string $tool, string $home, string $file): string
    {
        $inPhar = \Phar::running(false) !== '';
        $environment = $inPhar ? 'production' : (string) app()->environment();
        $userHome = getenv('HOME');

        return self::resolve($tool, $home, $file, $environment, is_string($userHome) ? $userHome : null, $inPhar ? null : app()->basePath());
    }

    /**
     * A linked worktree's `.git` is a file naming a git dir that has a `commondir`; then the first 8 hex characters
     * of the sha1 of the checkout's real path. A checkout with a `.git` folder, or a submodule (no `commondir`), is
     * the main checkout: null.
     */
    public static function worktreeHash(string $checkout): ?string
    {
        $dotGit = rtrim($checkout, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'.git';
        if (! is_file($dotGit)) {
            return null;
        }
        if (preg_match('/^gitdir:\s*(.+)$/m', (string) file_get_contents($dotGit), $match) !== 1) {
            return null;
        }
        $gitDir = trim($match[1]);
        if (! str_starts_with($gitDir, DIRECTORY_SEPARATOR)) {
            $gitDir = dirname($dotGit).DIRECTORY_SEPARATOR.$gitDir;
        }
        if (! is_file($gitDir.DIRECTORY_SEPARATOR.'commondir')) {
            return null;
        }

        return substr(sha1((string) (realpath($checkout) ?: $checkout)), 0, 8);
    }
}
