<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Install;

use TheVosCache\McpSuite\Common\Install\HomebrewCask;

/**
 * Paths that survive an upgrade by Homebrew, whose own folders have the version in their name: the tool's link in
 * `<prefix>/bin` and `<prefix>/opt/<formula>/bin/php`. A path that is not Homebrew's stays as it is.
 */
final class StablePaths
{
    /**
     * @param  list<string>  $command
     * @return list<string>
     */
    public static function command(array $command, ?HomebrewCask $cask, string $php = PHP_BINARY): array
    {
        $link = $cask?->link();

        return array_map(static fn (string $part): string => match (true) {
            $part === $php => self::php($php),
            $link !== null && $part === $cask->file => $link,
            default => $part,
        }, $command);
    }

    public static function php(string $php = PHP_BINARY): string
    {
        if (preg_match('#^(/.*?)/Cellar/([^/]+)/[^/]+/(.+)$#', $php, $match) !== 1) {
            return $php;
        }
        $stable = "{$match[1]}/opt/{$match[2]}/{$match[3]}";

        return is_executable($stable) ? $stable : $php;
    }
}
