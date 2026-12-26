<?php

namespace App\Providers;

use App\Support\IsolatedMode;
use App\Support\OutboundRefused;
use App\Support\RefusingMailTransport;
use Illuminate\Http\Client\Factory;
use Illuminate\Mail\MailManager;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;

/**
 * The one gate for outbound connections. In isolated mode every request of the Http client and every mail transport
 * refuses before it opens a connection, and the log stays on this computer. So everything that connects out has to use
 * the Http client or a mailer: a test refuses other ways out.
 */
class IsolatedModeServiceProvider extends ServiceProvider
{
    /** Every transport that the framework can make, `log` too: messages do not belong in the log. */
    private const MAIL_TRANSPORTS = ['smtp', 'sendmail', 'mail', 'ses', 'ses-v2', 'mailgun', 'postmark', 'resend', 'cloudflare', 'failover', 'roundrobin', 'log', 'array'];

    public function register(): void
    {
        if (! IsolatedMode::on()) {
            return;
        }
        // Found once, before the log channels change: a cached configuration already has the names.
        if (! is_array(config('isolated.ignored'))) {
            config(['isolated.ignored' => IsolatedMode::findIgnored()]);
        }
        config(['logging.channels' => IsolatedMode::localLogChannels((array) config('logging.channels'))]);

        $this->callAfterResolving(Factory::class, function (Factory $http): void {
            $http->globalRequestMiddleware(fn (RequestInterface $request): RequestInterface => throw new OutboundRefused);
        });
        $this->callAfterResolving('mail.manager', function (MailManager $mail): void {
            foreach (self::MAIL_TRANSPORTS as $transport) {
                $mail->extend($transport, fn (): RefusingMailTransport => new RefusingMailTransport);
            }
        });
    }

    public function boot(): void
    {
        // "php artisan optimize" is part of the start: the Docker image runs it every time, and so does an installation.
        $this->optimizes(optimize: 'isolated:report', key: 'isolated mode');
    }
}
