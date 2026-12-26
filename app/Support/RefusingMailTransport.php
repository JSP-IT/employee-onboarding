<?php

namespace App\Support;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/** The only mail transport in isolated mode. It sends nothing and writes nothing into the log either. */
final class RefusingMailTransport implements TransportInterface
{
    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        throw new OutboundRefused;
    }

    public function __toString(): string
    {
        return 'refused';
    }
}
