<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\GuardianshipRepository;
use App\Enums\NoShows\RegistrationBlockState;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Services\Sessions\SessionDays;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;

/**
 * The notices of a block from registering (docs/design.md EVT-21, MSG-2): that an admin blocked the person
 * until a day, the classes they are registered for staying theirs; and that they can register again,
 * because an admin ended the block early or it ran out. Each goes to the person and, while they are under
 * 18, to each of their guardians of today. Each is sent by a job pushed in the transaction that approved or
 * ended the block, may not be switched off, as it is about the person's own registering (NTF-3), and is
 * sent once for a block: its cause is the block's public id.
 */
final readonly class RegistrationBlockNotices
{
    /** An admin approved a block. */
    public const string BLOCKED = 'events.registrationBlocked';

    /** An approved block ended. */
    public const string ENDED = 'events.registrationBlockEnded';

    /** Why it ended, where an admin ended it early. */
    public const string ENDED_EARLY = 'An admin ended your block early.';

    /** Why it ended, where it ran out. */
    public const string RAN_OUT = 'Your block has ended.';

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  SessionDays  $days  The organization's day a block ends.
     * @param  GuardianshipRepository  $guardianships  The guardians of today of a person under 18.
     */
    public function __construct(
        private Notifier $notifier,
        private SessionDays $days,
        private GuardianshipRepository $guardianships,
    ) {}

    /**
     * The notices, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $blocked = 'An admin blocked you from registering for classes until {day}, because of missed classes. The classes you are registered for are still yours.';
        $ended = '{why} You can register for classes again.';

        return [
            self::entry(self::BLOCKED, Wording::long('You can\'t register for classes until {day}', $blocked), Wording::short($blocked), ['day' => 'Saturday 4 May']),
            self::entry(self::ENDED, Wording::long('You can register for classes again', $ended), Wording::short($ended), ['why' => self::RAN_OUT]),
        ];
    }

    /**
     * Send one of the notices of a block, where it is still approved.
     *
     * @param  string  $key  {@see self::BLOCKED} or {@see self::ENDED}.
     * @param  string  $blockId  The block's public id.
     * @return bool Whether it was handed to the notifier: false for a block gone or not approved.
     */
    public function send(string $key, string $blockId): bool
    {
        $block = RegistrationBlock::query()->where('public_id', $blockId)->first();
        $person = $block === null ? null : Person::query()->whereKey($block->person_id)->first();
        if ($block === null || $person === null || $block->state !== RegistrationBlockState::Approved || $block->ends_at === null) {
            return false;
        }
        $parameters = $key === self::BLOCKED
            ? ['day' => $this->days->local($block->ends_at)->format('l j F')]
            : ['why' => $block->end_reason === null ? self::RAN_OUT : self::ENDED_EARLY];
        foreach ([$person, ...$this->guardianships->getGuardians($person)] as $each) {
            $this->notifier->send($key, new NotificationTarget(Recipient::person($each), $parameters), $key.'.'.$block->public_id);
        }

        return true;
    }

    /**
     * One notice's entry.
     *
     * @param  string  $key  Its key.
     * @param  Wording  $long  Its words for email.
     * @param  Wording  $short  Its words for a direct message.
     * @param  array<string, string>  $samples  The made-up values a preview and a test send are filled with.
     */
    private static function entry(string $key, Wording $long, Wording $short, array $samples): NotificationEntry
    {
        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [$long, $short],
            samples: $samples,
        );
    }
}
