<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Notifications\NotificationReceivers;
use App\Services\Notifications\NoticeValues;
use App\Support\FrontendPaths;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * The person 18 or older the hook `agreement.signAgainDue` names, told to sign the new version of an
 * agreement by a day (docs/design.md AGR-3, NTF-1, NTF-4): with the agreement's name, the day in words
 * and a link to sign the version that is current when the notice is sent. Its reason is checked again
 * first ({@see SignAgainDueAsked}). A person under 18 and their guardians are told by notices of their
 * own ({@see PersonUnder18OfSignAgainDue}, {@see GuardiansOfSignAgainDue}).
 */
final readonly class SignerOfSignAgainDue implements NotificationReceivers
{
    /** The parameter that names the agreement. */
    public const string AGREEMENT = 'agreement';

    /** The parameter that gives the day to sign by, in words. */
    public const string SIGN_AGAIN_BY = 'signAgainBy';

    /** The parameter that links to the page that signs the current version. */
    public const string SIGN_LINK = 'signLink';

    /** The path of the portal's agreements on the frontend, before the agreement's key. */
    public const string SIGN_PATH = FrontendPaths::PORTAL_AGREEMENT;

    /**
     * @param  SignAgainDueAsked  $asked  Whether the person is still asked, and by which day.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     */
    public function __construct(
        private SignAgainDueAsked $asked,
        private NoticeValues $values,
    ) {}

    /**
     * The person, where they are 18 or older and still asked to sign the agreement by the hook's day.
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
            self::AGREEMENT => $asked['title'],
            self::SIGN_AGAIN_BY => $asked['signAgainBy'],
            self::SIGN_LINK => $this->asked->link(self::SIGN_PATH.$asked['agreement']->public_id.'/versions/'.$asked['currentNumber']),
        ])];
    }
}
