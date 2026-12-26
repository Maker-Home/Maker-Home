<?php

declare(strict_types=1);

namespace App\Http\Resources\Access;

use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * One entry of the access record, as the API gives it (ACC-13, ACC-14, SEC-8): one access
 * check, made with start or ask, allowed or refused, with the moment, the action, the answer, the reason, whether the agreements were not asked (MIG-24), the type of credential,
 * and the person, the tool, the area and the hardware it names, and for a session pass the registration it
 * is for, and the plugin's rule that refused it first. An entry made with unlock is no check: a door or a
 * tool was kept unlocked by itself, for a session or by an admin's unlock, and it names the session, or who
 * unlocked it, a person or a key, and until when, and no person who came in (EVT-39, HW-16). It never
 * holds what was scanned. Each
 * record it names is given only to a caller who may be given that record, and is otherwise null, as for
 * none.
 */
#[Example(['id' => 'Bs5kD8tL', 'checkedAt' => '2030-05-04T18:30:00Z', 'action' => 'start', 'allowed' => true, 'reason' => null, 'agreementsNotAsked' => false, 'credentialType' => 'accessCard', 'registrationId' => null, 'unlockedUntil' => null])]
final readonly class AccessRecord
{
    /**
     * @param  PublicId  $id  The entry's id.
     * @param  \DateTimeInterface  $checkedAt  The moment the check was answered for.
     * @param  AccessAction  $action  What the caller was doing: `start`, acting on the answer, or `ask`, acting on nothing; or `unlock`, a door or a tool kept unlocked by itself, for a session or by an admin.
     * @param  bool  $allowed  Whether the check allowed; true for an unlock entry.
     * @param  ?AccessReason  $reason  Why it refused; null when it allowed.
     * @param  bool  $agreementsNotAsked  Whether it let in a member who came from the import without asking the agreements the place requires, before the day they are asked for them (MIG-24); false for every other entry.
     * @param  ?AccessCredentialType  $credentialType  The type of credential shown; null where it belongs to nobody on record, and where a person was asked about.
     * @param  ?Reference  $person  The person the credential belongs to, or the person asked about; null where it belongs to nobody on record, or the caller may not see that person's name.
     * @param  ?Reference  $tool  The tool the hardware that asked was located at then, or the tool an ask named; null where the hardware was at none, or the caller may not see that tool (`access.tool.view`).
     * @param  ?Reference  $area  The area the hardware that asked was located at then, or the area an ask named; null where the hardware was at none, or the caller may not see that area (`access.area.view`).
     * @param  ?Reference  $hardware  The hardware whose key asked; null where the key was made for no hardware, or the caller may not see that hardware (`access.hardware.view`).
     * @param  ?PublicId  $registrationId  The registration whose session pass was shown; null for every other credential, and where the caller may not see that registration.
     * @param  ?AccessRuleRefusal  $ruleRefusal  The plugin's rule that refused the check first, with its own code, none where it could not answer; null where no rule refused it.
     * @param  ?Reference  $session  The session a door was kept unlocked for; null for a check, and where the caller may not read that session.
     * @param  ?\DateTimeInterface  $unlockedUntil  The moment the door stopped, or stops, being kept unlocked; null for a check.
     * @param  ?Reference  $unlockedBy  The person whose unlock by hand kept it unlocked (HW-16); null for a check, for a session's unlock, where a key unlocked it, and where the caller may not see that person's name.
     * @param  ?Reference  $unlockedByIntegrationKey  The integration key whose unlock by hand kept it unlocked, where a key called alone (HW-16); null otherwise.
     */
    public function __construct(
        public PublicId $id,
        public \DateTimeInterface $checkedAt,
        public AccessAction $action,
        public bool $allowed,
        public ?AccessReason $reason,
        public bool $agreementsNotAsked,
        public ?AccessCredentialType $credentialType,
        #[References('person')] public ?Reference $person,
        #[References('tool')] public ?Reference $tool,
        #[References('area')] public ?Reference $area,
        #[References('hardware')] public ?Reference $hardware,
        public ?PublicId $registrationId,
        public ?AccessRuleRefusal $ruleRefusal,
        #[References('session')] public ?Reference $session,
        public ?\DateTimeInterface $unlockedUntil,
        #[References('person')] public ?Reference $unlockedBy,
        #[References('integrationKey')] public ?Reference $unlockedByIntegrationKey,
    ) {}
}
