<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * Builds one of Laravel's mailers from one mailer's configuration, for a provider that sends email through
 * it (docs/design.md SEC-25, INT-6, R92). It is the one thing a provider is given of Laravel's mail: the
 * mail manager behind it, and the mailer it builds, reach the container, and through it every other
 * service and secret, so a provider is handed neither, and the mailer only as a {@see MailSender}.
 */
interface Mailers
{
    /**
     * A sender built from a configuration, as `config/mail.php` names one of its mailers: its transport,
     * and that transport's own options and credentials. Nothing of the server's own mailers is used.
     *
     * @param  array<string, mixed>  $configuration  The mailer's configuration.
     *
     * @throws \InvalidArgumentException When the transport is not one Laravel has.
     */
    public function build(array $configuration): MailSender;
}
