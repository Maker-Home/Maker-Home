<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\People\PersonRecords;
use App\Enums\Access\AccessReason;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Tools\Tool;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessCheckOutcome;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AccessWords;
use App\Support\Areas\AreaChain;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The access check made with start (docs/design.md ACC-8, ACC-13, SEC-10, LOG-3): a credential was
 * scanned, and the caller acts on the answer. It asks the registry whose the credential is, then the
 * people part for that person if they still stand, then, for a credential that works, has the registry
 * use it once, then asks the one decider, writes the record, logs the answer and words it. It decides
 * nothing itself: a credential that is a person's and does not work now (a badge's code too old, used
 * already, or from a revoked phone) is a reason the decider answers at the first step of ACC-2.
 *
 * Using a credential is done in the caller's transaction, before the decider is asked, so a badge's code
 * is used whatever the decision, and of two checks of one code at the same moment the second waits on
 * the first's claim and is refused as used once that commits. What using it also tells, such as a phone
 * newly enrolled, is put in the second line of an answer that allows.
 *
 * A key whose hardware is in a demonstration is refused before anything is asked (R576, D240): the
 * hardware plays the demonstration by itself, so no credential it sends is looked up and the decider is
 * not asked, and no made-up answer comes from it. The check is recorded and logged as any is, with no person and no
 * type, and the reason `keyInDemonstration`. A demonstration past its end is none, from the clock.
 *
 * Nobody's is one answer. Text that is no credential, a credential nobody holds and a credential of a
 * person no longer on record (one merged into another) each leave by the same path: the registry is
 * asked, the people part is asked for a person by an id, which for nobody's text is a fresh random id
 * that names nobody, so the same read is made, and the same record, the same log line and the same
 * answer follow, with no person and no type.
 *
 * The hardware's location is asked whether it is in service, and a place out of service refuses after a
 * suspension and before a membership is looked at (ACC-12). A place is out of service by its own mark or
 * by a mark of an area above it, its tool's area among them, and the nearest mark gives the reason the
 * reader shows (D285). The record keeps the tool or the area the
 * hardware was located at then, so a later move changes no row.
 *
 * The scanned text is a secret: it is passed as a sensitive parameter, and no record, log line, job or
 * answer holds it or anything worked out from it. The record is written in the caller's transaction, by
 * whoever is acting, as every record is.
 */
final readonly class AccessCheck
{
    /**
     * @param  CredentialResolvers  $resolvers  Whose a credential is.
     * @param  PersonRecords  $people  A person who stands, by their id.
     * @param  AccessDecision  $decision  The one decider.
     * @param  IntegrationKeyService  $keys  The key that asked, by its id.
     * @param  HardwareService  $hardware  The hardware the key stands for, and its demonstration.
     * @param  PublicIdGenerator  $ids  The id asked for where a credential belongs to nobody.
     * @param  ClockInterface  $clock  The moment of the check.
     * @param  LoggerInterface  $log  Where each answer is logged.
     */
    public function __construct(
        private CredentialResolvers $resolvers,
        private PersonRecords $people,
        private AccessDecision $decision,
        private IntegrationKeyService $keys,
        private HardwareService $hardware,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Check a scanned credential now, record the check and answer it.
     *
     * @param  string  $presented  The text as it was scanned, from 1 character, a secret.
     * @param  ?PublicId  $integrationKeyId  The key that asked; null where a signed-in admin asked.
     *
     * @throws \InvalidArgumentException When no text is given, or the hardware's demonstration holds what
     *                                   no setting of it writes.
     * @throws \LogicException When the key that asked is not on file, which the API layer has made sure it is.
     */
    public function start(#[\SensitiveParameter] string $presented, ?PublicId $integrationKeyId): AccessCheckOutcome
    {
        $at = \DateTimeImmutable::createFromInterface($this->clock->now());
        $key = null;
        if ($integrationKeyId !== null) {
            $key = $this->keys->find($integrationKeyId->value) ?? throw new \LogicException('The key that asked is on file.');
        }
        $person = null;
        $type = null;
        $notice = null;
        $hardware = $key instanceof IntegrationKey ? $this->hardware->ofKey($key) : null;
        $place = $hardware === null ? null : $this->hardware->locationOf($hardware);
        $chainStart = $place instanceof Tool ? ($place->area_id === null ? null : $place->area) : $place;
        $mark = $place === null ? null : ($chainStart === null ? new AreaChain([]) : $chainStart->chain())->markAt($place);
        if ($hardware?->demonstrationAt($at) !== null) {
            $answer = AccessAnswer::refused(AccessReason::KeyInDemonstration);
        } else {
            $resolved = $this->resolvers->resolve($presented, $at);
            $person = $this->people->find(($resolved === null ? $this->ids->next() : $resolved->personId)->value);
            $type = $person === null ? null : $resolved?->type;
            $refusal = $person === null ? null : $resolved?->refusal;
            if ($person !== null && $resolved !== null && $refusal === null) {
                $use = $this->resolvers->useOnce($resolved, $at);
                $refusal = $use->refusal;
                $notice = $use->notice;
            }
            $answer = $this->decision->decide(new AccessQuestion($person, $at, $mark === null, $refusal));
        }

        $record = new AccessRecord([
            'integration_key_id' => $key instanceof IntegrationKey ? $key->id : null,
            'person_id' => $person?->id,
            'credential_type' => $type,
            'allowed' => $answer->allowed,
            'reason' => $answer->allowed ? null : $answer->reason(),
            'checked_at' => $at,
            'tool_id' => $place instanceof Tool ? $place->id : null,
            'area_id' => $place instanceof Area ? $place->id : null,
        ]);
        $record->save();

        $this->log->info('Access checked', [
            'integrationKeyId' => $integrationKeyId?->value,
            'allowed' => $answer->allowed,
            'reason' => $answer->reason()->value,
            ...($person === null ? [] : ['personId' => $person->public_id]),
        ]);

        return new AccessCheckOutcome($answer, AccessWords::of($answer, $person === null ? '' : $person->name, $mark->out_of_service_reason ?? '', $notice));
    }
}
