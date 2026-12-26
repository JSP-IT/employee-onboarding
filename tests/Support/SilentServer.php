<?php

namespace Tests\Support;

use PHPUnit\Framework\Assert;

/** A local server that only listens, for checking that nothing connects to it. */
final class SilentServer
{
    /** @var resource */
    private $socket;

    public readonly int $port;

    public function __construct()
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        Assert::assertIsResource($socket);
        $this->socket = $socket;
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    }

    public function url(string $path = ''): string
    {
        return 'http://127.0.0.1:'.$this->port.$path;
    }

    /** Whether something has connected since the last question. The system accepts the connection for us. */
    public function wasContacted(): bool
    {
        $read = [$this->socket];
        $write = $except = null;
        if (stream_select($read, $write, $except, 0, 50_000) !== 1) {
            return false;
        }
        $connection = stream_socket_accept($this->socket, 0);
        if (is_resource($connection)) {
            fclose($connection);
        }

        return true;
    }
}
