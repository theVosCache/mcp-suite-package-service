<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Launchd;

use RuntimeException;

/**
 * The launchd user agent that keeps a tool's service running on macOS: a plist in ~/Library/LaunchAgents with
 * RunAtLoad and KeepAlive, loaded with launchctl.
 */
final readonly class LaunchAgent
{
    /**
     * @param  list<string>  $program  the command launchd runs
     * @param  array<string, string>  $environment
     */
    public function __construct(
        public string $label,
        public array $program,
        public array $environment,
        public string $logPath,
        public string $agentsFolder,
    ) {}

    /**
     * The command launchd can run. launchd gives an agent only /usr/bin:/bin:/usr/sbin:/sbin as PATH, where macOS has
     * no php, so a PHP script that starts itself (a PHAR's `#!/usr/bin/env php`) is run with $php in front.
     *
     * @param  list<string>  $command
     * @return list<string>
     */
    public static function program(array $command, string $php = PHP_BINARY): array
    {
        $first = $command[0] ?? '';
        if ($first === '' || $first === $php || ! is_file($first)) {
            return $command;
        }

        $handle = @fopen($first, 'rb');
        $line = $handle === false ? false : fgets($handle, 256);
        if ($handle !== false) {
            fclose($handle);
        }

        $isPhpScript = str_ends_with(strtolower($first), '.phar')
            || (is_string($line) && str_starts_with($line, '#!') && str_contains($line, 'php'));

        return $isPhpScript ? [$php, ...$command] : $command;
    }

    public function plistPath(): string
    {
        return rtrim($this->agentsFolder, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$this->label.'.plist';
    }

    public function isInstalled(): bool
    {
        return is_file($this->plistPath());
    }

    public function plist(): string
    {
        $arguments = implode('', array_map(static fn (string $argument): string => "\n        <string>".self::xml($argument).'</string>', $this->program));
        $environment = implode('', array_map(
            static fn (string $key, string $value): string => "\n        <key>".self::xml($key)."</key>\n        <string>".self::xml($value).'</string>',
            array_keys($this->environment),
            $this->environment,
        ));
        $label = self::xml($this->label);
        $log = self::xml($this->logPath);

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
            <plist version="1.0">
            <dict>
                <key>Label</key>
                <string>{$label}</string>
                <key>ProgramArguments</key>
                <array>{$arguments}
                </array>
                <key>EnvironmentVariables</key>
                <dict>{$environment}
                </dict>
                <key>RunAtLoad</key>
                <true/>
                <key>KeepAlive</key>
                <true/>
                <key>StandardOutPath</key>
                <string>{$log}</string>
                <key>StandardErrorPath</key>
                <string>{$log}</string>
            </dict>
            </plist>

            XML;
    }

    /**
     * Writes the plist and loads it (an older one is unloaded first).
     */
    public function install(Launchctl $launchctl): void
    {
        $folder = dirname($this->plistPath());
        if (! is_dir($folder) && ! @mkdir($folder, 0755, true) && ! is_dir($folder)) {
            throw new RuntimeException("Cannot create {$folder}.");
        }

        $temporary = $this->plistPath().'.'.bin2hex(random_bytes(4)).'.tmp';
        if (file_put_contents($temporary, $this->plist()) === false || ! chmod($temporary, 0644) || ! rename($temporary, $this->plistPath())) {
            @unlink($temporary);

            throw new RuntimeException("Cannot write {$this->plistPath()}.");
        }

        $launchctl->run(['bootout', $launchctl->domain().'/'.$this->label]);
        [$code, $output] = $launchctl->run(['bootstrap', $launchctl->domain(), $this->plistPath()]);
        if ($code !== 0) {
            throw new RuntimeException("launchctl could not load {$this->plistPath()}: {$output}");
        }
    }

    public function uninstall(Launchctl $launchctl): void
    {
        $launchctl->run(['bootout', $launchctl->domain().'/'.$this->label]);
        if (is_file($this->plistPath())) {
            @unlink($this->plistPath());
        }
    }

    private static function xml(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES);
    }
}
