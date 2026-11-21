<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\Permissions\StartingRoles;

/**
 * The roles part's notices (docs/design.md PRM-7, NTF-5): the board and every other system admin are told
 * when a system admin's role keeps working past a certification it needs, at once on a revocation and
 * each day until it counts again. It may not be switched off, since a lapse must never leave nobody able
 * to act without anyone knowing.
 */
final class RoleNotices
{
    /** The board and the system admins are told a system admin's role keeps working past a needed certification. */
    public const string NEEDED_CERTIFICATION_STOPPED = 'roles.neededCertificationStopped';

    /**
     * Every notice of the part.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $body = "Hello {name}. {person}'s role {role} needs {certification}, which {standing}. The role carries the global admin permission, so it keeps working.";

        return [new NotificationEntry(
            key: self::NEEDED_CERTIFICATION_STOPPED,
            hook: HookName::RoleNeededCertificationStopped,
            receivers: NeededCertificationStoppedReceivers::class,
            audience: Audience::Role,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('A system admin\'s role lacks a certification it needs', $body), Wording::short($body)],
            samples: [
                ...NoticeValues::SAMPLES,
                NeededCertificationStoppedReceivers::PERSON => 'Another Person',
                NeededCertificationStoppedReceivers::CERTIFICATION => 'Sample certification',
                NeededCertificationStoppedReceivers::ROLE => 'Sample role',
                NeededCertificationStoppedReceivers::STANDING => 'has run out',
            ],
            startingRoleKeys: [StartingRoles::keyOf(StartingRoles::BOARD) ?? throw new \LogicException('The board is a starting role with a key.')],
            typedParameters: [...NoticeValues::TYPED, NeededCertificationStoppedReceivers::PERSON => 'Someone'],
        )];
    }
}
