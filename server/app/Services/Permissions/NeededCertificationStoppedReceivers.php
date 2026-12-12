<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRepository;
use App\Contracts\Permissions\CertificationGrantSources;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\NotificationRoles;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Who is told that a system admin's role keeps working past a certification it needs (docs/design.md
 * PRM-7, NTF-5): every holder of the board's role and every system admin, each once, and never the holder
 * the hook is about, so a lapse is seen by someone who can act on it. The holder is told of the
 * certification by its own warnings.
 */
final readonly class NeededCertificationStoppedReceivers implements NotificationReceivers
{
    /** The parameter that names the holder. */
    public const string PERSON = 'person';

    /** The parameter that names the certification. */
    public const string CERTIFICATION = 'certification';

    /** The parameter that names the role. */
    public const string ROLE = 'role';

    /** The parameter that says what became of the certification, after "which": it was revoked, it has expired, or they do not hold it. */
    public const string STANDING = 'standing';

    /**
     * @param  NotificationRoles  $roles  Who holds the board's role, and the system admins.
     * @param  PersonRepository  $people  The holder the hook is about.
     * @param  RoleService  $roleRecords  The role the hook names.
     * @param  NoticeValues  $values  The values every notice carries.
     * @param  CertificationGrantSources  $certifications  Where the holder's holding of the certification stands.
     */
    public function __construct(
        private NotificationRoles $roles,
        private PersonRepository $people,
        private RoleService $roleRecords,
        private NoticeValues $values,
        private CertificationGrantSources $certifications,
    ) {}

    /**
     * The board's holders and the system admins but the holder, while the role and the certification are
     * there to name, with words chosen by where the holder's holding of it stands.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $holder = $this->people->find($hook->ids['personId'] ?? '');
        $role = $this->roleRecords->find($hook->ids['roleId'] ?? '');
        $certification = Certification::query()->where('public_id', $hook->ids['certificationId'] ?? '')->first();
        if ($holder === null || $role === null || $certification === null) {
            return [];
        }
        $values = [
            self::PERSON => $holder->display_name,
            self::CERTIFICATION => $certification->name,
            self::ROLE => $role->name,
            self::STANDING => $this->standingWords($holder, $certification),
        ];
        $targets = [];
        foreach ([...$this->roles->holdersOf($entry), ...$this->roles->systemAdmins()] as $person) {
            if ($person->id !== $holder->id) {
                $targets[$person->id] ??= new NotificationTarget(Recipient::person($person), [...$this->values->of($person, $hook), ...$values]);
            }
        }

        return array_values($targets);
    }

    /**
     * What became of the holder's certification, as words that follow "which".
     *
     * @param  Person  $holder  The holder.
     * @param  Certification  $certification  The certification.
     */
    private function standingWords(Person $holder, Certification $certification): string
    {
        $standing = $this->certifications->getNeededStandings([$holder->id], [$certification->id])[$holder->id][$certification->id] ?? null;

        return match (true) {
            $standing === null => 'they do not hold',
            $standing->revoked => 'was revoked',
            default => 'has expired',
        };
    }
}
