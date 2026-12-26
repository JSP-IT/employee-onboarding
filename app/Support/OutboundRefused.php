<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;

/** An outbound connection was tried in isolated mode. No connection was opened. */
final class OutboundRefused extends ConnectionException
{
    public function __construct()
    {
        parent::__construct('Isolated mode: outbound connections are off.');
    }
}
