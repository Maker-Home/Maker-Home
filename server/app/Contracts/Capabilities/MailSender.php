<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use Illuminate\Mail\Message;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Email;

/**
 * One mailer, built from one mailer's configuration, as a provider is given it (docs/design.md SEC-25,
 * INT-6, R92): it sends a message and offers nothing else. Laravel's mailer holds the view factory, and
 * through it the container, so a provider is never handed the mailer itself.
 */
interface MailSender
{
    /**
     * Send one email.
     *
     * @param  array<string, \Stringable|string>  $views  The bodies as Laravel's mailer takes them: `text`,
     *                                                    and `html` where there is one.
     * @param  \Closure(Message): void  $build  Names the sender, the recipient, the subject and any header.
     * @return ?Email The message as the transport sent it, with the headers it added, such as the outside
     *                system's own id for it; null when nothing was sent.
     *
     * @throws TransportExceptionInterface When the transport did not take it.
     */
    public function send(array $views, \Closure $build): ?Email;
}
