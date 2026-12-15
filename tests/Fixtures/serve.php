<?php

declare(strict_types=1);

/*
 * Runs the demo service on a real socket until it is stopped: php serve.php <home>
 */

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/DemoService.php';

use Tests\Fixtures\DemoService;
use TheVosCache\McpSuite\Service\Server\SocketServer;

try {
    (new SocketServer(new DemoService($argv[1])))->run();
} catch (RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
}
