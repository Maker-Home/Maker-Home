<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\GuardianshipRepository;
use App\Enums\Agreements\AgreementSigner;
use App\Services\Notifications\Destinations;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * The person under 18 the hook `agreement.signAgainDue` names, told to sign the new version of an
 * agreement with a parent or guardian by a day (docs/design.md AGR-3, AGR-8, NTF-4): only while their
 * own part is still to sign again, checked again as the notice is sent ({@see SignAgainDueAsked}), and
 * only where they have an address the notice can go to. The link opens their own page that signs the
 * version current now. Where no guardian is on record for them, the notice adds how one signs with
 * them.
 */
final readonly class PersonUnder18OfSignAgainDue implements NotificationReceivers
{
    /** The parameter that says how a parent or guardian signs where none is on record; empty otherwise. */
    public const string NO_GUARDIAN = 'noGuardian';

    /** What it says where no guardian is on record, after the sentence before it. */
    public const string NO_GUARDIAN_WORDS = ' A parent or guardian signs it with you. If you have none on record, ask an admin to add one, or sign together at your next class.';

    /**
     * @param  SignAgainDueAsked  $asked  Whether the person is still asked, and by which day.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     * @param  GuardianshipRepository  $guardianships  Whether a guardian is on record for them.
     * @param  Destinations  $destinations  Whether they have an address on a channel of the notice.
     */
    public function __construct(
        private SignAgainDueAsked $asked,
        private NoticeValues $values,
        private GuardianshipRepository $guardianships,
        private Destinations $destinations,
    ) {}

    /**
     * The person, where they are under 18, their own part is still to sign again by the hook's day, and
     * they have an address on a channel of the notice.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no person, agreement or day.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $asked = $this->asked->of($hook);
        if ($asked === null || ! $asked['under18'] || ! in_array(AgreementSigner::Person, $asked['toSignAgain'], true)) {
            return [];
        }
        $person = $asked['person'];
        $recipient = Recipient::person($person);
        $reached = false;
        foreach ($entry->channels as $channel) {
            $reached = $reached || $this->destinations->for($channel, $recipient) !== null;
        }
        if (! $reached) {
            return [];
        }

        return [new NotificationTarget($recipient, [
            ...$this->values->of($person, $hook),
            SignerOfSignAgainDue::AGREEMENT => $asked['title'],
            SignerOfSignAgainDue::SIGN_AGAIN_BY => $asked['signAgainBy'],
            SignerOfSignAgainDue::SIGN_LINK => $this->asked->link(SignerOfSignAgainDue::SIGN_PATH.$asked['agreement']->public_id.'/versions/'.$asked['currentNumber']),
            self::NO_GUARDIAN => $this->guardianships->getGuardians($person) === [] ? self::NO_GUARDIAN_WORDS : '',
        ])];
    }
}
