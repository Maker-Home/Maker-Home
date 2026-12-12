<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\MailerFactory;
use App\Contracts\Capabilities\MailSender;
use Illuminate\Mail\MailManager;

/**
 * Laravel's mailers, built by its own mail manager and offering nothing else of it (docs/design.md
 * SEC-25): the manager, and each mailer it builds, are kept here, out of every plugin's reach.
 */
final readonly class LaravelMailerFactory implements MailerFactory
{
    /**
     * @param  MailManager  $mail  Laravel's mail manager.
     */
    public function __construct(private MailManager $mail) {}

    /**
     * Create a mailer from a configuration, as a sender.
     *
     * @param  array<string, mixed>  $configuration  The mailer's configuration.
     */
    #[\Override]
    public function create(array $configuration): MailSender
    {
        return new LaravelMailSender($this->mail->build($configuration));
    }
}
