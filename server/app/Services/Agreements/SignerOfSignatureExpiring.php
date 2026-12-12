<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Notifications\NotificationReceivers;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * The person 18 or older the hook `agreement.signatureExpiring` names, told that their signature of an
 * agreement runs out on a day (docs/design.md AGR-10, NTF-1, NTF-4): with the agreement's name, the day in
 * words and a link to sign the version that is current when the notice is sent. Its reason is checked again
 * first ({@see SignatureExpiringAsked}). A person under 18 and their guardians are told by notices of their
 * own ({@see PersonUnder18OfSignatureExpiring}, {@see GuardiansOfSignatureExpiring}).
 */
final readonly class SignerOfSignatureExpiring implements NotificationReceivers
{
    /** The parameter that gives the day the signature runs out, in words. */
    public const string EXPIRES_ON = 'expiresOn';

    /**
     * @param  SignatureExpiringAsked  $asked  Whether the person's signature still runs out, and on which day.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     */
    public function __construct(
        private SignatureExpiringAsked $asked,
        private NoticeValues $values,
    ) {}

    /**
     * The person, where they are 18 or older and their signature still runs out on the hook's day.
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
        if ($asked === null || $asked['under18']) {
            return [];
        }
        $person = $asked['person'];

        return [new NotificationTarget(Recipient::person($person), [
            ...$this->values->of($person, $hook),
            SignerOfSignAgainDue::AGREEMENT => $asked['title'],
            self::EXPIRES_ON => $asked['expiresOn'],
            SignerOfSignAgainDue::SIGN_LINK => $this->asked->link(SignerOfSignAgainDue::SIGN_PATH.$asked['agreement']->public_id.'/versions/'.$asked['currentNumber']),
        ])];
    }
}
