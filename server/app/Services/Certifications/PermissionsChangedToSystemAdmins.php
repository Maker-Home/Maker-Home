<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Notifications\NoticeValues;
use App\Services\Permissions\RoleGrantReader;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Who is told that what a certification carries, or how one that carries permissions lasts or is earned,
 * changed (docs/design.md PRM-7, CERT-1, NTF-5): everyone who holds the global admin permission when the
 * hook is worked, the one who changed it included, each once, filled with their own name, who changed it,
 * the certification's name and how many hold it now. Nobody is told of a certification no longer on file.
 */
final readonly class PermissionsChangedToSystemAdmins implements NotificationReceivers
{
    /** The parameter of who changed it. */
    public const string BY = 'by';

    /** The parameter of the certification's name. */
    public const string CERTIFICATION = 'certification';

    /** The parameter of how many hold it now. */
    public const string HOLDERS = 'holders';

    /**
     * @param  Certifications  $certifications  Finds the certification.
     * @param  CertificationPermissions  $permissions  How many hold it now.
     * @param  PersonRepository  $people  Finds the person who changed it.
     * @param  IntegrationKeyService  $keys  Finds the key that changed it.
     * @param  RoleGrantReader  $holdings  Who holds the global admin permission.
     * @param  NoticeValues  $values  The values every notice carries.
     */
    public function __construct(
        private Certifications $certifications,
        private CertificationPermissions $permissions,
        private PersonRepository $people,
        private IntegrationKeyService $keys,
        private RoleGrantReader $holdings,
        private NoticeValues $values,
    ) {}

    /**
     * Every system admin, at every address they have.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $certificationId = $hook->ids['certificationId'] ?? null;
        $certification = $certificationId === null ? null : $this->certifications->record($certificationId);
        if ($certification === null) {
            return [];
        }
        $values = [
            self::BY => $this->byOf($hook),
            self::CERTIFICATION => $certification->name,
            self::HOLDERS => (string) $this->permissions->holdersNow($certification),
        ];
        $targets = [];
        foreach ($this->holdings->holders(Permission::SystemGlobalAdmin) as $holding) {
            $targets[$holding->person->id] ??= new NotificationTarget(Recipient::person($holding->person), [...$this->values->of($holding->person, $hook), ...$values]);
        }

        return array_values($targets);
    }

    /**
     * Who changed it, as the notice names them: the person's name, the integration key's, or the system.
     *
     * @param  HookAnnouncement  $hook  The hook.
     */
    private function byOf(HookAnnouncement $hook): string
    {
        $personId = $hook->ids['changedByPersonId'] ?? null;
        $person = $personId === null ? null : $this->people->find($personId);
        if ($person !== null) {
            return $person->display_name;
        }
        $keyId = $hook->ids['changedByIntegrationKeyId'] ?? null;
        $key = $keyId === null ? null : $this->keys->find($keyId);

        return $key === null ? 'The system' : 'The integration key '.$key->name;
    }
}
