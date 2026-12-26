<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\NamedLock;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\Access\ToolSessionMode;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Sessions\SessionDays;
use App\Support\Access\AccessCheckOutcome;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AccessResult;
use App\Support\Access\AccessUnlock;
use App\Support\Access\AccessWords;
use App\Support\Access\HandUnlock;
use App\Support\Access\RuleVerdict;
use App\Support\Access\ToolSessionState;
use App\Support\Access\UnlockQuestion;
use App\Support\Api\StandardRefusals;
use App\Support\Areas\AreaChain;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The access check (ACC-8, ACC-13, ACC-14): finds whose a scanned credential is, asks the one decider,
 * records the check and words the answer; it decides nothing itself.
 *
 * A start uses the credential in the caller's transaction before the decider is asked, so a badge's code
 * is used whatever the decision and the second of two checks of one code waits on the first's claim; an
 * ask resolves the credential and uses nothing. Nobody's is one answer: text that is no credential, a
 * credential nobody holds, one of a type the hardware does not read (ACC-24) and one of a person merged
 * away leave by the same path, with the same record, log line and words. At a tool the credential's
 * claim is taken first, then the tool's row for update, and only then the key's row in share mode and
 * the hardware's place read again, since a revoke of the key or a move of the reader takes that row
 * first: a key revoked meanwhile is answered as a revoked key's call and nothing of the check is kept,
 * and a reader moved meanwhile is decided where it is now, so no tool session opens at a tool it has
 * left (ACC-9). A scan off asks no decider, since ending opens nothing, so nothing switches a tool on but
 * the decider's yes. The scanned text is a secret: no record, log line, job or answer holds it or anything
 * worked out from it (LOG-3). The read of a reader's own state (EVT-39, HW-7) asks the decider's second
 * question, tells only a key that holds the access check's permission, and writes nothing. An unlock asks
 * the same question for a reader that holds a latch, and writes the access record's one unlock entry for
 * each key, place, cause and end under a named lock that no ask waits for, so an answer is never older
 * than the ask and the entry is written once: the reader holds its latch on that answer alone.
 */
final readonly class AccessCheck
{
    /** The named lock that lets one unlock ask of a key at a time write its unlock entry, before the key's row key. */
    private const string UNLOCK_LOCK = 'access.unlock.';

    /**
     * @param  CredentialScan  $scan  Whose a credential is, and its use.
     * @param  AccessDecision  $decision  The one decider.
     * @param  IntegrationKeyService  $keys  The key that asked, by its id.
     * @param  HardwareService  $hardware  The hardware the key stands for.
     * @param  ClockInterface  $clock  The moment of the check.
     * @param  LoggerInterface  $log  Where each answer is logged.
     * @param  SessionDays  $days  The moment of the check on the organization's clock, for the words.
     * @param  ToolSessions  $sessions  The sessions at a tool.
     * @param  NamedLock  $locks  Puts two unlock asks of one key one after the other.
     * @param  ConnectionResolverInterface  $connections  The connection whose transaction holds that lock. Its default connection is asked at each call.
     */
    public function __construct(
        private CredentialScan $scan,
        private AccessDecision $decision,
        private IntegrationKeyService $keys,
        private HardwareService $hardware,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private SessionDays $days,
        private ToolSessions $sessions,
        private NamedLock $locks,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Check a scanned credential now, act on the answer at a tool, record the check and word it.
     *
     * @param  string  $presented  The text as scanned, from 1 character, a secret.
     * @param  ?PublicId  $integrationKeyId  Null where a signed-in admin asked.
     * @return AccessCheckOutcome|Refusal A refusal with code `noCredential` for a key revoked while the
     *                                    check was deciding, so the caller's transaction is rolled back and
     *                                    nothing of the check is kept.
     *
     * @throws \InvalidArgumentException When no text is given.
     * @throws \LogicException When the key that asked is not on file, which the API layer has made sure it is.
     */
    public function start(#[\SensitiveParameter] string $presented, ?PublicId $integrationKeyId): AccessCheckOutcome|Refusal
    {
        $at = \DateTimeImmutable::createFromInterface($this->clock->now());
        $key = null;
        if ($integrationKeyId !== null) {
            $key = $this->keys->find($integrationKeyId->value) ?? throw new \LogicException('The key that asked is on file.');
        }
        $hardware = $key instanceof IntegrationKey ? $this->hardware->ofKey($key) : null;
        $place = $hardware === null ? null : $this->hardware->locationOf($hardware);
        $session = null;
        $lockedTool = null;
        $scanned = $this->scan->scan($presented, $at, true, $hardware === null ? AccessCredentialType::codes() : $hardware->credentialTypes());
        $person = $scanned->person;
        $type = $scanned->type;
        $notice = $scanned->notice;
        $credentialKey = $scanned->credentialKey;
        while ($key instanceof IntegrationKey && $place instanceof Tool && $this->sessions->kept()) {
            $lockedTool = $this->sessions->lockTool($place);
            $session = $this->sessions->openAtTool($lockedTool, $at);
            if ($this->keys->isRevokedForShare($key)) {
                return StandardRefusals::noCredential();
            }
            $now = $this->hardware->ofKey($key);
            $place = $now === null ? null : $this->hardware->locationOf($now);
            if ($place instanceof Tool && $place->id === $lockedTool->id) {
                $place = $lockedTool;

                break;
            }
            $lockedTool = null;
            $session = null;
        }
        $chainStart = $place instanceof Tool ? ($place->area_id === null ? null : $place->area) : $place;
        $chain = $chainStart === null ? new AreaChain([]) : $chainStart->chain();
        $mark = $place === null ? null : $chain->markAt($place);
        $holders = $session !== null && $person !== null && $scanned->refusal === null
            && $session->integration_key_id === $key->id && $session->person_id === $person->id;
        $scanOff = $holders && $session->mode === ToolSessionMode::OnAndOff;
        $result = $scanOff
            ? AccessResult::refused(AccessReason::SessionEnded)
            : $this->decision->decide(new AccessQuestion($person, $at, $mark === null, $scanned->refusal, $type, $credentialKey, $place, $chain, $session !== null && ! $holders));
        if (! $holders) {
            $session = null;
        }

        $record = $this->record(AccessAction::Start, $key, $person, $type, $result, $at, $place, $credentialKey, $integrationKeyId);

        if ($scanOff) {
            $ended = $this->sessions->scanOff($session, $lockedTool, $key, $person, $record, $at);

            return new AccessCheckOutcome($result, AccessWords::sessionEnded(ToolSessionState::of($ended, $at)->seconds), $ended->public_id, 0, $hardware->typeOf());
        }
        $lines = AccessWords::of($result, $person === null ? '' : $person->display_name, $mark->out_of_service_reason ?? '', $notice, $this->days->local($at));
        if ($lockedTool === null || $person === null || ! $result->allowed) {
            return new AccessCheckOutcome($result, $lines, hardwareType: $hardware?->typeOf());
        }
        if ($session === null) {
            $opened = $this->sessions->open($lockedTool, $person, $key, $record, $at);

            return new AccessCheckOutcome($result, $lines, $opened->public_id, $lockedTool->sessionSeconds(), $hardware->typeOf());
        }
        $this->sessions->extend($session, $lockedTool, $key, $person, $at);

        return new AccessCheckOutcome($result, $lines, $session->public_id, $lockedTool->sessionSeconds(), $hardware->typeOf());
    }

    /**
     * The refusal of an ask that names a place where the key that asks is hardware's, which asks at its own
     * location; null for any other caller. It is asked before the named place is read, so a place of none
     * and a real place are refused alike.
     *
     * @param  ?PublicId  $integrationKeyId  Null for a caller that is no key.
     * @param  string  $field  The field that named the place: `toolId` or `areaId`.
     *
     * @throws \LogicException When the key that asked is not on file, which the API layer has made sure it is.
     */
    public function refusalOfPlaceNamedBy(?PublicId $integrationKeyId, string $field): ?Refusal
    {
        if ($integrationKeyId === null) {
            return null;
        }
        $key = $this->keys->find($integrationKeyId->value) ?? throw new \LogicException('The key that asked is on file.');

        return $key->hardware_id !== null ? self::placeNamedByHardware($field) : null;
    }

    /** The refusal of a place that hardware's key names, by the field that named it. */
    private static function placeNamedByHardware(string $field): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'This reader asks where it is located. Send no tool or area.', 'Hardware asks at its own location; toolId and areaId are sent by other callers alone.', [$field => 'Hardware names no place.']);
    }

    /**
     * Ask the check now, acting on nothing (ACC-14): decide, record the check as an ask and word it. No tool
     * is locked and nothing is announced; a tool whose open session is another person's is asked about in
     * use, and one whose session is the person's own as free.
     *
     * @param  ?string  $presented  The text as scanned, a secret; null where a person is asked about.
     * @param  ?Person  $asked  The person asked about, who stands and whom the caller may see; null where a credential is.
     * @param  Tool|Area|null  $named  The place the caller named, not retired; null for none, or for hardware, which asks at its own location.
     * @param  ?PublicId  $integrationKeyId  Null where a signed-in person asked.
     * @return AccessCheckOutcome|Refusal A refusal with code `unknownReference` where hardware's key named a place.
     *
     * @throws \InvalidArgumentException When both a credential and a person are given, or neither.
     * @throws \LogicException When the key that asked is not on file, which the API layer has made sure it is.
     */
    public function ask(#[\SensitiveParameter] ?string $presented, ?Person $asked, Tool|Area|null $named, ?PublicId $integrationKeyId): AccessCheckOutcome|Refusal
    {
        if (($presented === null) === ($asked === null)) {
            throw new \InvalidArgumentException('An ask is made by a credential or by a person, one of the two.');
        }
        $at = \DateTimeImmutable::createFromInterface($this->clock->now());
        $key = null;
        if ($integrationKeyId !== null) {
            $key = $this->keys->find($integrationKeyId->value) ?? throw new \LogicException('The key that asked is on file.');
        }
        $hardware = $key instanceof IntegrationKey ? $this->hardware->ofKey($key) : null;
        if ($hardware !== null && $named !== null) {
            return self::placeNamedByHardware($named instanceof Tool ? 'toolId' : 'areaId');
        }
        $place = $hardware === null ? $named : $this->hardware->locationOf($hardware);
        $found = $presented === null ? null : $this->scan->resolve($presented, $at, $hardware === null ? AccessCredentialType::codes() : $hardware->credentialTypes());
        $person = $found === null ? $asked : $found->person;
        $type = $found?->type;
        $credentialKey = $found?->credentialKey;
        $chainStart = $place instanceof Tool ? ($place->area_id === null ? null : $place->area) : $place;
        $chain = $chainStart === null ? new AreaChain([]) : $chainStart->chain();
        $mark = $place === null ? null : $chain->markAt($place);
        $holder = $place instanceof Tool ? $this->sessions->holders([$place->id], $at)[$place->id] ?? null : null;
        $result = $this->decision->decide(AccessQuestion::atPlace($person, $at, $place, $chain, $holder, $found?->refusal, $type, $credentialKey));
        $this->record(AccessAction::Ask, $key, $person, $type, $result, $at, $place, $credentialKey, $integrationKeyId);

        return new AccessCheckOutcome($result, AccessWords::of($result, $person === null ? '' : $person->display_name, $mark->out_of_service_reason ?? '', null, $this->days->local($at)), hardwareType: $hardware?->typeOf());
    }

    /**
     * The read of a piece of hardware's own state by its key (HW-7): whether its place is kept unlocked by
     * itself at the moment and until when (EVT-39, HW-16), which tells the reader to ask by an unlock. It
     * writes nothing.
     *
     * @return ?AccessUnlock Null where the place is locked, for hardware located nowhere, and for a key that
     *                       does not hold the access check's permission, which could not ask.
     */
    public function stateRead(IntegrationKey $key, Hardware $hardware, \DateTimeImmutable $at): ?AccessUnlock
    {
        $place = $this->hardware->locationOf($hardware);
        if ($place === null || ! in_array(Permission::AccessAccessCheck, $this->keys->getStatus($key)->granted, true)) {
            return null;
        }

        return $this->unlockAt($place, $hardware, $at);
    }

    /**
     * Ask whether the caller's own place is kept unlocked now, and until when (EVT-39, HW-16), and write the
     * access record's unlock entry where it is, in the caller's transaction: the line that proves the server
     * told that reader to hold. Only a key of hardware whose type holds a latch, located at a place, is told;
     * any other caller is answered locked, and nothing is written for a locked answer. The same ask sent twice
     * writes the entry once.
     *
     * @param  ?PublicId  $integrationKeyId  Null where a signed-in person asked.
     * @return ?AccessUnlock Null where the place is locked, and for a caller that is no such hardware.
     *
     * @throws \LogicException When the key that asked is not on file, which the API layer has made sure it is,
     *                         or when no transaction is open, which the API layer opens around every operation.
     */
    public function unlock(?PublicId $integrationKeyId): ?AccessUnlock
    {
        if ($integrationKeyId === null) {
            return null;
        }
        $key = $this->keys->find($integrationKeyId->value) ?? throw new \LogicException('The key that asked is on file.');
        $hardware = $this->hardware->ofKey($key);
        $place = $hardware === null || ! $hardware->typeOf()->hasLatch() ? null : $this->hardware->locationOf($hardware);
        if ($hardware === null || $place === null) {
            return null;
        }
        $at = \DateTimeImmutable::createFromInterface($this->clock->now());
        $unlock = $this->unlockAt($place, $hardware, $at);
        if ($unlock !== null) {
            $this->recordUnlock($key, $place, $unlock, $at);
        }

        return $unlock;
    }

    /**
     * The decider's second question for a piece's place: whether it is kept unlocked at a moment, and until when.
     */
    private function unlockAt(Tool|Area $place, Hardware $hardware, \DateTimeImmutable $at): ?AccessUnlock
    {
        $chainStart = $place instanceof Tool ? ($place->area_id === null ? null : $place->area) : $place;
        $chain = $chainStart === null ? new AreaChain([]) : $chainStart->chain();

        return $this->decision->unlocked(UnlockQuestion::atPlace($place, $chain, $at, HandUnlock::of($hardware, $at)));
    }

    /**
     * Write the access record's unlock entry of a key, a place, its cause and an end where none is written
     * yet, under the key's named lock, tried without waiting: an ask that finds the lock held writes nothing,
     * since the ask that holds it writes the entry.
     */
    private function recordUnlock(IntegrationKey $key, Tool|Area $place, AccessUnlock $unlock, \DateTimeImmutable $at): void
    {
        $until = $unlock->until->setTimezone(new \DateTimeZone('UTC'))->format(IntegrationKey::MOMENT_FORMAT);
        $entry = [
            'integration_key_id' => $key->id,
            'tool_id' => $place instanceof Tool ? $place->id : null,
            'area_id' => $place instanceof Area ? $place->id : null,
            'session_id' => $unlock->sessionKey,
            'unlocked_by_person_id' => $unlock->byHand?->personKey,
            'unlocked_by_integration_key_id' => $unlock->byHand?->integrationKeyKey,
        ];
        if (self::unlockWritten($entry, $until)) {
            return;
        }
        if (! $this->locks->acquireForTransaction(self::UNLOCK_LOCK.$key->id, 0.0, $this->connections->connection())) {
            $this->log->info('A place kept unlocked is recorded by another ask of the same key', ['integrationKeyId' => $key->public_id, 'unlockedUntil' => $until]);

            return;
        }
        // The lock was free, so an ask that held it may have written the entry since the first look.
        if (self::unlockWritten($entry, $until)) {
            return;
        }
        (new AccessRecord([
            ...$entry,
            'action' => AccessAction::Unlock,
            'person_id' => null,
            'credential_type' => null,
            'allowed' => true,
            'reason' => null,
            'checked_at' => $at,
            'session_pass_id' => null,
            'agreements_not_asked' => false,
            'rule_plugin' => null,
            'rule_code' => null,
            'unlocked_until' => $unlock->until,
        ]))->save();
        $this->log->info('Place kept unlocked', ['integrationKeyId' => $key->public_id, 'unlockedUntil' => $until, 'byHand' => $unlock->byHand !== null]);
    }

    /**
     * Whether the access record holds the unlock entry of a key, a place, its cause and an end.
     *
     * @param  array<string, ?int>  $entry  By column.
     * @param  string  $until  In UTC, as the column is compared.
     *
     * @phpstan-impure
     */
    private static function unlockWritten(array $entry, string $until): bool
    {
        $query = AccessRecord::query()->where('action', AccessAction::Unlock->value)->where('unlocked_until', $until);
        foreach ($entry as $column => $value) {
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }

        return $query->exists();
    }

    /**
     * Write the record of a check and its line in the log (ACC-13), in the caller's transaction, holding
     * nothing of what was scanned.
     *
     * @param  ?int  $credentialKey  The row key of the credential's record; null where its type keeps none.
     */
    private function record(AccessAction $action, ?IntegrationKey $key, ?Person $person, ?AccessCredentialType $type, AccessResult $result, \DateTimeImmutable $at, Tool|Area|null $place, ?int $credentialKey, ?PublicId $integrationKeyId): AccessRecord
    {
        $record = new AccessRecord([
            'integration_key_id' => $key?->id,
            'action' => $action,
            'person_id' => $person?->id,
            'credential_type' => $type,
            'allowed' => $result->allowed,
            'reason' => $result->allowed ? null : $result->reason(),
            'checked_at' => $at,
            'tool_id' => $place instanceof Tool ? $place->id : null,
            'area_id' => $place instanceof Area ? $place->id : null,
            'session_pass_id' => $type === AccessCredentialType::SessionPass ? $credentialKey : null,
            'agreements_not_asked' => $result->agreementsNotAsked,
            'rule_plugin' => $result->firstRuleRefusal()?->plugin,
            'rule_code' => $result->firstRuleRefusal()?->code(),
        ]);
        $record->save();

        $this->log->info('Access checked', [
            'integrationKeyId' => $integrationKeyId?->value,
            'action' => $action->value,
            'allowed' => $result->allowed,
            'reason' => $result->reason()->value,
            ...($person === null ? [] : ['personId' => $person->public_id]),
            ...($result->ruleRefusals === [] ? [] : ['ruleRefusals' => array_map(static fn (RuleVerdict $refusal): array => ['plugin' => $refusal->plugin, 'code' => $refusal->code(), 'words' => $refusal->words()], $result->ruleRefusals)]),
        ]);

        return $record;
    }
}
