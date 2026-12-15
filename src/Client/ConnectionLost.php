<?php

declare(strict_types=1);

namespace TheVosCache\McpSuite\Service\Client;

use RuntimeException;

/**
 * @internal the socket closed under a request; the client connects again once
 */
final class ConnectionLost extends RuntimeException {}
