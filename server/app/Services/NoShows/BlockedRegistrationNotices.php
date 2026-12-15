<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\NoShows\RegistrationBlocks;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\AddressOnFile;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\People\Person;
use App\Services\Sessions\SessionDays;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;

/**
 * The email to an address that a caller nobody signed in typed to register, where the address is on file
 * for a person blocked from registering (docs/design.md EVT-4, EVT-21): the page refused it in words that
 * give no reason, and this says to the owner of the address that they cannot register for classes, until
 * when, and that what they are registered for stays theirs. It goes by email alone, to that address, to
 * each person of it a block holds for when it is sent, may not be switched off, as it is about the
 * person's own registering (NTF-3), and carries nothing that was typed. Its cause is the block's id with
 * the organization's day, so one is sent a day however often the address is typed.
 */
final readonly class BlockedRegistrationNotices
{
    /** A registration refused for a block. */
    public const string REFUSED = 'events.blockedRegistrationRefused';

    /** How the day a block ends is written. */
    private const string DAY_WORDS = 'l, F j';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['day' => 'Friday, December 18'];

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  AddressOnFile  $onFile  The records the address is on file for.
     * @param  RegistrationBlocks  $blocks  The blocks that hold now.
     * @param  SessionDays  $days  The organization's day, now and of a block's end.
     */
    public function __construct(
        private Notifier $notifier,
        private AddressOnFile $onFile,
        private RegistrationBlocks $blocks,
        private SessionDays $days,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = 'You can\'t register for classes until {day}';
        $body = 'You can\'t register for classes until {day}, because of missed classes. The classes you are registered for are still yours.';

        return [new NotificationEntry(
            key: self::REFUSED,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::ClassesAndEvents,
            channels: [Channel::Email],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body)],
            samples: self::SAMPLES,
        )];
    }

    /**
     * Send it to each person of an address that a block holds for now, at that address in lower case.
     *
     * @param  string  $email  The address typed.
     * @return int How many people it was handed to the notifier for: none where no block holds now.
     */
    public function send(string $email): int
    {
        // An address is on file ignoring case, so it is written to in lower case.
        $email = mb_strtolower(trim($email));
        $records = $this->onFile->listByEmail($email);
        $holding = $records === [] ? [] : $this->blocks->getActiveAt(array_map(static fn (Person $person): int => $person->id, $records), $this->days->now());
        $today = $this->days->dayOf($this->days->now());
        $sent = 0;
        foreach ($records as $person) {
            $block = $holding[$person->id] ?? null;
            $endsAt = $block?->ends_at;
            if ($block === null || $endsAt === null) {
                continue;
            }
            $this->notifier->send(self::REFUSED, new NotificationTarget(Recipient::personAt($person, $email), ['day' => $this->days->local($endsAt)->format(self::DAY_WORDS)]), self::REFUSED.'.'.$block->public_id.'.'.$today);
            $sent++;
        }

        return $sent;
    }
}
