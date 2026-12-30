<?php

declare(strict_types=1);

/*
 * The main file of the test PHAR (makeServicePhar()): `serve:start` runs the demo service, `status` prints which
 * version answers, `session` is a client that stays open: it prints the version at every line it gets, and `quiet` is a
 * client that reads nothing new from the PHAR after it was made, until it gets a line. `idle` is a command that only
 * registered the package's provider.
 */

spl_autoload_register(static function (string $class): void {
    $folders = [
        'Tests\\Fixtures\\' => 'fixtures',
        'TheVosCache\\McpSuite\\Service\\' => 'service',
        'TheVosCache\\McpSuite\\Common\\' => 'common',
        'React\\EventLoop\\' => 'event-loop',
        'React\\Socket\\' => 'socket',
        'React\\Stream\\' => 'stream',
        'React\\Promise\\' => 'promise',
        'React\\Dns\\' => 'dns',
        'Evenement\\' => 'evenement',
    ];
    foreach ($folders as $prefix => $folder) {
        if (str_starts_with($class, $prefix)) {
            require __DIR__."/{$folder}/".str_replace('\\', '/', substr($class, strlen($prefix))).'.php';

            return;
        }
    }
});
require __DIR__.'/promise/functions_include.php';
require __DIR__.'/fixtures/DemoService.php';

use Tests\Fixtures\DemoService;
use Tests\Fixtures\LateStop;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\SocketServer;
use TheVosCache\McpSuite\Service\ServiceServiceProvider;

$definition = new class((string) getenv('DEMO_HOME')) extends DemoService
{
    public function version(): string
    {
        return trim((string) file_get_contents(__DIR__.'/version'));
    }

    public function serviceEnvironment(): array
    {
        return ['DEMO_HOME' => (string) getenv('DEMO_HOME')];
    }

    public function stopping(Service $service): void
    {
        // Nothing of this was loaded or read before: it all comes from the PHAR while the service stops.
        file_put_contents(getenv('DEMO_HOME').'/stopped', LateStop::text().file_get_contents(__DIR__.'/late.txt'));
    }
};

if ($argv[1] === 'serve:start') {
    try {
        (new SocketServer($definition))->run();
    } catch (RuntimeException $exception) {
        fwrite(STDERR, $exception->getMessage().PHP_EOL);
        exit(1);
    }
    exit(0);
}

if (in_array($argv[1], ['quiet', 'idle'], true)) {
    if ($argv[1] === 'quiet') {
        $client = $definition->client(['client' => 'cli', 'name' => 'quiet']);
    } else {
        require __DIR__.'/ServiceProvider.php';
        (new ServiceServiceProvider(new class
        {
            public function bindIf(): void {}
        }))->register();
    }
    echo 'ready', PHP_EOL;
    fgets(STDIN);
    echo LateStop::text(), file_get_contents(__DIR__.'/late.txt'), PHP_EOL;
    exit(0);
}

$client = $definition->client(['client' => 'cli', 'name' => $argv[1]]);
if ($argv[1] === 'status') {
    echo $client->call('status')['version'], PHP_EOL;
}
while ($argv[1] === 'session' && fgets(STDIN) !== false) {
    echo $client->call('status')['version'], PHP_EOL;
}
