<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Server;

use Phar;

/**
 * The built PHAR this process runs from. An update by something else (Homebrew) removes that file while the process
 * runs. PHP opens a PHAR again for every class it still has to load, and dies when the file is gone; with one handle
 * open on a file inside the PHAR, PHP keeps the PHAR itself open and can read all of it until the process ends. That
 * has to be a file PHP did not read before: one that it read already comes from memory and opens nothing.
 */
final class OwnFile
{
    /** Next to this class, so a PHAR that has the class has it too. */
    private const UNREAD = __DIR__.'/unread.php';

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
     * nothing in a checkout. Without the file it opens (left out of the PHAR, or the PHAR is gone already) the process
     * goes on, says so on stderr, and dies at the next class it loads once the PHAR is gone.
     */
    public static function hold(): void
    {
        if (self::$held !== null || Phar::running(false) === '') {
            return;
        }
        $handle = @fopen(self::UNREAD, 'rb');
        if ($handle === false) {
            fwrite(STDERR, 'Cannot keep '.Phar::running(false).' open: this process may fail after an update.'.PHP_EOL);

            return;
        }
        self::$held = $handle;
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
