<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\MailSender;
use Illuminate\Contracts\Mail\Mailer;
use Symfony\Component\Mime\Email;

/**
 * One of Laravel's mailers, offering its send and nothing else of it (SEC-25): the mailer,
 * whose view factory reaches the container, is kept here, out of every plugin's reach.
 */
final readonly class LaravelMailSender implements MailSender
{
    /** @param  Mailer  $mailer  Laravel's mailer, whose view factory reaches the container. */
    public function __construct(private Mailer $mailer) {}

    /**
     * Send one email through the mailer.
     *
     * @param  array<string, \Stringable|string>  $views  The bodies.
     * @param  \Closure  $build  Names the sender, the recipient, the subject and any header.
     */
    #[\Override]
    public function send(array $views, \Closure $build): ?Email
    {
        $original = $this->mailer->send($views, [], $build)?->getOriginalMessage();

        return $original instanceof Email ? $original : null;
    }
}
