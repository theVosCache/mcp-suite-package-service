<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

use Phar;

/**
 * The built PHAR this process runs from. An update by something else (Homebrew) removes that file while the process
 * runs. PHP opens a PHAR again for every class it still has to load, and dies when the file is gone; with one handle
 * open on a file inside the PHAR, PHP keeps the PHAR itself open and can read all of it until the process ends.
 */
final class OwnFile
{
    /** @var resource|null */
    private static $held = null;

    /** @var array{int, int, int, int}|null */
    private readonly ?array $identity;

    public function __construct(public readonly string $path)
    {
        $this->identity = $this->identity();
    }

    /**
     * The running PHAR; null in a checkout.
     */
    public static function running(): ?self
    {
        $phar = Phar::running(false);

        return $phar === '' ? null : new self(realpath($phar) ?: $phar);
    }

    /**
     * Keeps the running PHAR readable for this process, also after its file is removed, renamed or replaced. Does
     * nothing in a checkout.
     */
    public static function hold(): void
    {
        if (self::$held === null && Phar::running(false) !== '') {
            self::$held = fopen(__FILE__, 'rb') ?: null;
        }
    }

    /**
     * Whether the file is no longer at its path: removed, renamed, another file in its place, or overwritten. After an
     * overwrite in place (`cp`) the PHAR is not readable any more: the open handle then reads the new content.
     */
    public function isGone(): bool
    {
        return $this->identity() !== $this->identity || $this->identity === null;
    }

    /**
     * @return array{int, int, int, int}|null
     */
    private function identity(): ?array
    {
        clearstatcache(true, $this->path);
        $stat = is_file($this->path) ? @stat($this->path) : false;

        return $stat === false ? null : [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime']];
    }
}
