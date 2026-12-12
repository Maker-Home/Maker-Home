<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\GuardianshipRepository;
use App\Enums\Agreements\AgreementSigner;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Each guardian on record of the person under 18 the hook `agreement.signatureExpiring` names, told that
 * the signature of an agreement for them runs out on a day (docs/design.md AGR-10, AGR-8, NTF-4): only
 * while the guardian's part runs out, checked again as the notice is sent ({@see SignatureExpiringAsked}),
 * so a guardian's part that still counts tells no guardian. The link opens the page on which the guardian
 * signs the version current now for that child.
 */
final readonly class GuardiansOfSignatureExpiring implements NotificationReceivers
{
    /**
     * @param  SignatureExpiringAsked  $asked  Whether the person's signature still runs out, and on which day.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     * @param  GuardianshipRepository  $guardianships  The guardians on record.
     */
    public function __construct(
        private SignatureExpiringAsked $asked,
        private NoticeValues $values,
        private GuardianshipRepository $guardianships,
    ) {}

    /**
     * Each guardian on record, where the person is under 18 and the guardian's part still runs out.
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
        if ($asked === null || ! $asked['under18'] || ! in_array(AgreementSigner::Guardian, $asked['toSign'], true)) {
            return [];
        }
        $child = $asked['person'];
        $link = $this->asked->link(GuardiansOfSignAgainDue::CHILD_PATH.$child->public_id.'/agreements/'.$asked['agreement']->public_id.'/versions/'.$asked['currentNumber']);
        $targets = [];
        foreach ($this->guardianships->getGuardians($child) as $guardian) {
            $targets[] = new NotificationTarget(Recipient::person($guardian), [
                ...$this->values->of($guardian, $hook),
                GuardiansOfSignAgainDue::CHILD => $child->display_name,
                SignerOfSignAgainDue::AGREEMENT => $asked['title'],
                SignerOfSignatureExpiring::EXPIRES_ON => $asked['expiresOn'],
                SignerOfSignAgainDue::SIGN_LINK => $link,
            ]);
        }

        return $targets;
    }
}
