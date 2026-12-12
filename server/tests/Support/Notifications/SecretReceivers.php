<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Notifications\NotificationReceivers;
use App\Models\People\Person;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Receivers a test binds in the container (docs/design.md NTF-1, R42): one person, told a notice that
 * carries a secret value, as an emailed link does, so a test can follow a secret through a hook's job.
 */
final readonly class SecretReceivers implements NotificationReceivers
{
    /**
     * @param  Person  $person  Who is told.
     * @param  string  $secret  The secret value, under the parameter `link`.
     */
    public function __construct(
        private Person $person,
        #[\SensitiveParameter] private string $secret,
    ) {}

    /**
     * The person, with the secret.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        return [new NotificationTarget(Recipient::person($this->person), ['name' => $this->person->display_name], ['link' => $this->secret])];
    }
}
