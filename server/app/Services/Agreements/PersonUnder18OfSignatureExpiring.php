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
 * The person under 18 the hook `agreement.signatureExpiring` names, told that their signature of an
 * agreement runs out on a day and that they and a parent or guardian sign it again (docs/design.md AGR-10,
 * AGR-8, NTF-4): only while their own part runs out, checked again as the notice is sent
 * ({@see SignatureExpiringAsked}), and only where they have an address the notice can go to. The link opens
 * their own page that signs the version current now. Where no guardian is on record for them, the notice
 * adds how one signs with them, in the words of the notice of signing again.
 */
final readonly class PersonUnder18OfSignatureExpiring implements NotificationReceivers
{
    /**
     * @param  SignatureExpiringAsked  $asked  Whether the person's signature still runs out, and on which day.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     * @param  GuardianshipRepository  $guardianships  Whether a guardian is on record for them.
     * @param  Destinations  $destinations  Whether they have an address on a channel of the notice.
     */
    public function __construct(
        private SignatureExpiringAsked $asked,
        private NoticeValues $values,
        private GuardianshipRepository $guardianships,
        private Destinations $destinations,
    ) {}

    /**
     * The person, where they are under 18, their own part still runs out, and they have an address on a channel of the notice.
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
        if ($asked === null || ! $asked['under18'] || ! in_array(AgreementSigner::Person, $asked['toSign'], true)) {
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
            SignerOfSignatureExpiring::EXPIRES_ON => $asked['expiresOn'],
            SignerOfSignAgainDue::SIGN_LINK => $this->asked->link(SignerOfSignAgainDue::SIGN_PATH.$asked['agreement']->public_id.'/versions/'.$asked['currentNumber']),
            PersonUnder18OfSignAgainDue::NO_GUARDIAN => $this->guardianships->getGuardians($person) === [] ? PersonUnder18OfSignAgainDue::NO_GUARDIAN_WORDS : '',
        ])];
    }
}
