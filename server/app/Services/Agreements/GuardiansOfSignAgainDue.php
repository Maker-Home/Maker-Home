<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\GuardianshipRepository;
use App\Enums\Agreements\AgreementSigner;
use App\Services\Notifications\NoticeValues;
use App\Support\FrontendPaths;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Each guardian on record of the person under 18 the hook `agreement.signAgainDue` names, told to sign
 * the new version of an agreement for them by a day (docs/design.md AGR-3, AGR-8, NTF-4): only while the
 * guardian's part is still to sign again, checked again as the notice is sent
 * ({@see SignAgainDueAsked}), so a guardian's part signed of the new version tells no guardian. The link
 * opens the page on which the guardian signs the version current now for that child.
 */
final readonly class GuardiansOfSignAgainDue implements NotificationReceivers
{
    /** The parameter that names the child. */
    public const string CHILD = 'child';

    /** The path of a child's page of the portal, before the child's id. */
    public const string CHILD_PATH = FrontendPaths::PORTAL_CHILD;

    /**
     * @param  SignAgainDueAsked  $asked  Whether the person is still asked, and by which day.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     * @param  GuardianshipRepository  $guardianships  The guardians on record.
     */
    public function __construct(
        private SignAgainDueAsked $asked,
        private NoticeValues $values,
        private GuardianshipRepository $guardianships,
    ) {}

    /**
     * Each guardian on record, where the person is under 18 and the guardian's part is still to sign
     * again by the hook's day.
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
        if ($asked === null || ! $asked['under18'] || ! in_array(AgreementSigner::Guardian, $asked['toSignAgain'], true)) {
            return [];
        }
        $child = $asked['person'];
        $link = $this->asked->link(self::CHILD_PATH.$child->public_id.'/agreements/'.$asked['agreement']->public_id.'/versions/'.$asked['currentNumber']);
        $targets = [];
        foreach ($this->guardianships->getGuardians($child) as $guardian) {
            $targets[] = new NotificationTarget(Recipient::person($guardian), [
                ...$this->values->of($guardian, $hook),
                self::CHILD => $child->display_name,
                SignerOfSignAgainDue::AGREEMENT => $asked['title'],
                SignerOfSignAgainDue::SIGN_AGAIN_BY => $asked['signAgainBy'],
                SignerOfSignAgainDue::SIGN_LINK => $link,
            ]);
        }

        return $targets;
    }
}
