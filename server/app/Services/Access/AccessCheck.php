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
use App\Services\Events\EventDays;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessCheckOutcome;
use App\Support\Access\AccessQuestion;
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
 * The access check (docs/design.md ACC-8, ACC-13, ACC-14, SEC-10, LOG-3). Made with start, a credential
 * was scanned, and the caller acts on the answer; made with ask ({@see ask()}), the same decision is made
 * and recorded and nothing else happens. What follows is the start. It has {@see CredentialScan} find
 * whose the credential is, read that person if they still stand and, for a credential that works, use it
 * once, then asks the one
 * decider, writes the record, logs the answer and words it. It decides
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
 * The scan reads the types of credential the hardware's record says it reads (ACC-24); a caller with no
 * hardware, a person's token or a key made for no hardware, reads the codes a camera reads
 * ({@see AccessCredentialType::codes()}), so no card's number is read but from a reader whose record says it
 * reads cards, and a card's number shown as a QR code opens nothing.
 *
 * Nobody's is one answer. Text that is no credential, a credential nobody holds, a credential of a type
 * the hardware does not read and a credential of a person no longer on record (one merged into another)
 * each leave by the same path: the scan does the same work for each, and the same record, the same log
 * line and the same answer follow, with no person and no type.
 *
 * The hardware's location is asked whether it is in service, and a place out of service refuses after a
 * suspension and before a membership is looked at (ACC-12). A place is out of service by its own mark or
 * by a mark of an area above it, its tool's area among them, and the nearest mark gives the reason the
 * reader shows (D285). The decider is asked at that place, with the type of the credential and, for a
 * class pass, the pass, which the decider reads its registration by. The record keeps the tool or the
 * area the hardware was located at then, so a later move changes no row, and for a class pass the pass,
 * which names its registration (EVT-37), whether the agreements were not asked (MIG-24), and the plugin's rule
 * that refused it first with the rule's own code (ACC-2 step 8). The line in the log names each rule that
 * refused, its plugin, its code and its words. A pass refused before its window is worded with when the next
 * opens on the organization's clock.
 *
 * At a tool, a scan opens, extends or ends a session (ACC-9, {@see ToolSessions}). Where the hardware that
 * asks is located at a tool and is not in a demonstration, once the scan has found whose the credential is
 * (so the credential's claim is taken first), the tool's row is taken for update in the caller's
 * transaction and its open session read, so two scans at one tool take turns and never both find it free.
 * The key's row is then read again and held in share mode, and the hardware's place read again, both
 * after the tool's row, since a revoke of the key or a move of the reader takes that row first: a key
 * revoked while the check decided is answered as a revoked key's call is, `noCredential`, and nothing of
 * the check is kept; a reader moved meanwhile is asked about where it is now, as any check of a reader
 * there is, its tool locked and read again in turn, so no session opens at a tool it has left. A tool
 * with no open session is asked about free, and an allowed check opens a session in the tool's mode for
 * the tool's time, answered with its id and its seconds. A session opened by the calling key for
 * the person whose credential it is, with no refusal of the credential, is that person's scan again: on
 * and off, it is a scan off, which asks no decider since ending opens nothing, and so is never allowed:
 * it is answered `sessionEnded`, not allowed, with its id, no seconds and how long it ran, is recorded with
 * that reason, and ends the session, whoever the person now is. A reader that holds the session switches
 * its tool off on that answer; one that does not leaves it as it is, so nothing switches a tool on but the
 * decider's yes. It is no failure of the key and changes nobody's standing. On only, the decider is asked
 * with the tool free, and an allowed check extends it by the tool's time as it stands now, while a refusal
 * leaves it to run to its own end. Any other open session, another person's or this person's at another
 * reader of the tool, makes the tool in use, which the decider refuses naming nobody. Hardware at an area
 * or nowhere, a key with no hardware and a person's token open no session and lock no tool.
 *
 * The scanned text is a secret: it is passed as a sensitive parameter, and no record, session, log line,
 * job or answer holds it or anything worked out from it. The record is written in the caller's
 * transaction, by whoever is acting, as every record is.
 *
 * The read of a reader's own state ({@see stateRead()}, EVT-39, HW-7) asks the decider's second question:
 * whether the area the hardware is located at is kept unlocked by itself now, and until when, at the read's
 * own moment. Only a key that holds the access check (`access.access.check`, which a reader's preset gives)
 * is told: a key without it (a wall display at the same area, a reader whose key lost it) is answered
 * locked, so only a key whose read writes the entry is ever told to hold a latch. The access record's
 * unlock entry is written once for each key, area, event and moment the door is kept unlocked until. The
 * entry is looked for first, and where it is there nothing is locked or written. Where it is not, the
 * named lock `access.unlock.{key's row key}` is tried for the read's transaction without waiting, taken
 * alone: a read that does not get it answers as decided and writes nothing, since the read that holds it
 * writes the entry, and a read that gets it looks again and writes the entry only where none is. A read
 * never waits, so its answer is never older than the read. A read run again whole, its first try rolled
 * back, writes it again in its own transaction, so it is written once. A span that grows has a new end,
 * another event or a reader moved to another door another entry. Nobody who comes in is recorded.
 */
final readonly class AccessCheck
{
    /** The named lock that lets one state read of a key at a time write its unlock entry, before the key's row key. */
    private const string UNLOCK_LOCK = 'access.unlock.';

    /**
     * @param  CredentialScan  $scan  Whose a credential is, and its use.
     * @param  AccessDecision  $decision  The one decider.
     * @param  IntegrationKeyService  $keys  The key that asked, by its id.
     * @param  HardwareService  $hardware  The hardware the key stands for, and its demonstration.
     * @param  ClockInterface  $clock  The moment of the check.
     * @param  LoggerInterface  $log  Where each answer is logged.
     * @param  EventDays  $days  The moment of the check on the organization's clock, for the words.
     * @param  ToolSessions  $sessions  The sessions at a tool.
     * @param  NamedLock  $locks  Puts two state reads of one key one after the other.
     * @param  ConnectionResolverInterface  $connections  The connection whose transaction holds that lock. Its default connection is asked at each call.
     */
    public function __construct(
        private CredentialScan $scan,
        private AccessDecision $decision,
        private IntegrationKeyService $keys,
        private HardwareService $hardware,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private EventDays $days,
        private ToolSessions $sessions,
        private NamedLock $locks,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Check a scanned credential now, record the check and answer it.
     *
     * @param  string  $presented  The text as it was scanned, from 1 character, a secret.
     * @param  ?PublicId  $integrationKeyId  The key that asked; null where a signed-in admin asked.
     * @return AccessCheckOutcome|Refusal The outcome, or a refusal with code `noCredential` for a key
     *                                    revoked while the check was deciding, answered as a revoked key's
     *                                    call is, so the caller's transaction is rolled back and nothing of
     *                                    the check is kept.
     *
     * @throws \InvalidArgumentException When no text is given, or the hardware's demonstration holds what
     *                                   no setting of it writes.
     * @throws \LogicException When the key that asked is not on file, which the API layer has made sure it is.
     */
    public function start(#[\SensitiveParameter] string $presented, ?PublicId $integrationKeyId): AccessCheckOutcome|Refusal
    {
        $at = \DateTimeImmutable::createFromInterface($this->clock->now());
        $key = null;
        if ($integrationKeyId !== null) {
            $key = $this->keys->find($integrationKeyId->value) ?? throw new \LogicException('The key that asked is on file.');
        }
        $person = null;
        $type = null;
        $notice = null;
        $credentialKey = null;
        $hardware = $key instanceof IntegrationKey ? $this->hardware->ofKey($key) : null;
        $place = $hardware === null ? null : $this->hardware->locationOf($hardware);
        $mark = null;
        $session = null;
        $scanOff = false;
        $lockedTool = null;
        if ($hardware?->demonstrationAt($at) !== null) {
            $answer = AccessAnswer::refused(AccessReason::KeyInDemonstration);
        } else {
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
            $answer = $scanOff
                ? AccessAnswer::refused(AccessReason::SessionEnded)
                : $this->decision->decide(new AccessQuestion($person, $at, $mark === null, $scanned->refusal, $type, $credentialKey, $place, $chain, $session !== null && ! $holders));
            if (! $holders) {
                $session = null;
            }
        }

        $record = $this->record(AccessAction::Start, $key, $person, $type, $answer, $at, $place, $credentialKey, $integrationKeyId);

        if ($scanOff && $lockedTool !== null) {
            $ended = $this->sessions->scanOff($session, $lockedTool, $key, $person, $record, $at);

            return new AccessCheckOutcome($answer, AccessWords::sessionEnded(ToolSessionState::of($ended, $at)->seconds), $ended->public_id, 0, $hardware?->typeOf());
        }
        $lines = AccessWords::of($answer, $person === null ? '' : $person->display_name, $mark->out_of_service_reason ?? '', $notice, $this->days->local($at));
        if ($lockedTool === null || $person === null || ! $answer->allowed) {
            return new AccessCheckOutcome($answer, $lines, hardwareType: $hardware?->typeOf());
        }
        if ($session === null) {
            $opened = $this->sessions->open($lockedTool, $person, $key, $record, $at);

            return new AccessCheckOutcome($answer, $lines, $opened->public_id, $lockedTool->sessionSeconds(), $hardware?->typeOf());
        }
        $this->sessions->extend($session, $lockedTool, $key, $person, $at);

        return new AccessCheckOutcome($answer, $lines, $session->public_id, $lockedTool->sessionSeconds(), $hardware?->typeOf());
    }

    /**
     * The refusal of an ask that names a place, where the key that asks is a piece of hardware's, which asks at its own
     * location; null for any other caller. The operation asks it before it takes the place it names, so a place of
     * none and a real place are refused alike.
     *
     * @param  ?PublicId  $integrationKeyId  The key that asks; null for a caller that is no key.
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

        // A key tied to a piece of hardware names it; its row is read only where the check needs its location.
        return $key->hardware_id !== null ? self::placeNamedByHardware($field) : null;
    }

    /**
     * The refusal of a place hardware's key names.
     *
     * @param  string  $field  The field that named it: `toolId` or `areaId`.
     */
    private static function placeNamedByHardware(string $field): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'This reader asks where it is located. Send no tool or area.', 'Hardware asks at its own location; toolId and areaId are sent by other callers alone.', [$field => 'Hardware names no place.']);
    }

    /**
     * Ask the check now, acting on nothing (ACC-14): decide, record the check as an ask and answer it. It
     * is asked by a credential, which is resolved and never used, or by a person. Hardware asks at its own
     * location, and any other caller at the place it names, or at no place. A key whose hardware is in a
     * demonstration is refused as at a start. No session at a tool is opened, extended or ended, no tool
     * is locked and nothing is announced: a tool whose open session is another person's is asked about in
     * use, and one whose session is the person's own as free, as a tool's `yours` is. The answer is what a
     * start at the same place answers, but for the session: it never carries one.
     *
     * @param  ?string  $presented  The text as it was scanned, from 1 character, a secret; null where a person is asked about.
     * @param  ?Person  $asked  The person asked about, who stands and whom the caller may see; null where a credential is asked about.
     * @param  Tool|Area|null  $named  The tool or the area the caller named, not retired; null for none.
     * @param  ?PublicId  $integrationKeyId  The key that asked; null where a signed-in person asked.
     * @return AccessCheckOutcome|Refusal The outcome, or a refusal with code `unknownReference` where the
     *                                    key that asked is hardware's and a place was named.
     *
     * @throws \InvalidArgumentException When both a credential and a person are given, or neither, or the
     *                                   demonstration holds what no setting of it writes.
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
        $person = null;
        $type = null;
        $credentialKey = null;
        $mark = null;
        if ($hardware?->demonstrationAt($at) !== null) {
            $answer = AccessAnswer::refused(AccessReason::KeyInDemonstration);
        } else {
            $found = $presented === null ? null : $this->scan->resolve($presented, $at, $hardware === null ? AccessCredentialType::codes() : $hardware->credentialTypes());
            $person = $found === null ? $asked : $found->person;
            $type = $found?->type;
            $credentialKey = $found?->credentialKey;
            $chainStart = $place instanceof Tool ? ($place->area_id === null ? null : $place->area) : $place;
            $chain = $chainStart === null ? new AreaChain([]) : $chainStart->chain();
            $mark = $place === null ? null : $chain->markAt($place);
            $holder = $place instanceof Tool ? $this->sessions->holders([$place->id], $at)[$place->id] ?? null : null;
            $answer = $this->decision->decide(AccessQuestion::atPlace($person, $at, $place, $chain, $holder, $found?->refusal, $type, $credentialKey));
        }
        $this->record(AccessAction::Ask, $key, $person, $type, $answer, $at, $place, $credentialKey, $integrationKeyId);

        return new AccessCheckOutcome($answer, AccessWords::of($answer, $person === null ? '' : $person->display_name, $mark->out_of_service_reason ?? '', null, $this->days->local($at)), hardwareType: $hardware?->typeOf());
    }

    /**
     * The read of a piece of hardware's own state by its key (HW-7): whether the area or the tool it is
     * located at is kept unlocked by itself at the moment, and until when, as the one decider answers it at
     * that moment, for an event or by an admin's unlock of the piece (EVT-39, HW-16), for a key that holds
     * the access check; and, where it is, the access record's unlock entry written once for the key, the
     * place, what keeps it unlocked and that end, in the caller's transaction.
     *
     * @param  IntegrationKey  $key  The key reading its own state, tied to the hardware.
     * @param  Hardware  $hardware  The hardware the key stands for.
     * @param  \DateTimeImmutable  $at  The moment of the read.
     * @return ?AccessUnlock Null where the place is locked, for hardware located nowhere, and for a key that
     *                       does not hold the access check.
     *
     * @throws \LogicException When no transaction is open, which the API layer opens around every operation.
     */
    public function stateRead(IntegrationKey $key, Hardware $hardware, \DateTimeImmutable $at): ?AccessUnlock
    {
        $place = $this->hardware->locationOf($hardware);
        if ($place === null || ! in_array(Permission::AccessAccessCheck, $this->keys->standingOf($key)->held, true)) {
            // Only a place is ever unlocked, and only a key that writes the entry is told to hold a latch.
            return null;
        }
        $chainStart = $place instanceof Tool ? ($place->area_id === null ? null : $place->area) : $place;
        $chain = $chainStart === null ? new AreaChain([]) : $chainStart->chain();
        $unlock = $this->decision->unlocked(UnlockQuestion::atPlace($place, $chain, $at, $hardware->demonstrationAt($at) !== null, HandUnlock::of($hardware, $at)));
        if ($unlock !== null) {
            $this->recordUnlock($key, $place, $unlock, $at);
        }

        return $unlock;
    }

    /**
     * Write the access record's unlock entry of a key, a place, what keeps it unlocked and an end, where
     * none is written yet: looked for first, and where it is not, written under the key's named lock, tried
     * without waiting and taken alone, after a second look. Where another read holds the lock, nothing is
     * written, since that read writes it.
     *
     * @param  IntegrationKey  $key  The key that read its state.
     * @param  Tool|Area  $place  The place the hardware was located at.
     * @param  AccessUnlock  $unlock  Until when, and for which event or admin's unlock.
     * @param  \DateTimeImmutable  $at  The moment of the read.
     */
    private function recordUnlock(IntegrationKey $key, Tool|Area $place, AccessUnlock $unlock, \DateTimeImmutable $at): void
    {
        $until = $unlock->until->setTimezone(new \DateTimeZone('UTC'))->format(IntegrationKey::MOMENT_FORMAT);
        $entry = [
            'integration_key_id' => $key->id,
            'tool_id' => $place instanceof Tool ? $place->id : null,
            'area_id' => $place instanceof Area ? $place->id : null,
            'event_id' => $unlock->eventKey,
            'unlocked_by_person_id' => $unlock->byHand?->personKey,
            'unlocked_by_integration_key_id' => $unlock->byHand?->integrationKeyKey,
        ];
        if (self::unlockWritten($entry, $until)) {
            return;
        }
        if (! $this->locks->takeForTransaction(self::UNLOCK_LOCK.$key->id, 0.0, $this->connections->connection())) {
            $this->log->info('A place kept unlocked is recorded by another read of the same key', ['integrationKeyId' => $key->public_id, 'unlockedUntil' => $until]);

            return;
        }
        // Another read may have written it, and let go of the lock, since the first look.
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
            'class_pass_id' => null,
            'agreements_not_asked' => false,
            'rule_plugin' => null,
            'rule_code' => null,
            'unlocked_until' => $unlock->until,
        ]))->save();
        $this->log->info('Place kept unlocked', ['integrationKeyId' => $key->public_id, 'unlockedUntil' => $until, 'byHand' => $unlock->byHand !== null]);
    }

    /**
     * Whether the access record holds the unlock entry of a key, a place, what keeps it unlocked and an end:
     * one statement.
     *
     * @param  array<string, ?int>  $entry  The entry's key, place and what keeps it unlocked, by column.
     * @param  string  $until  The end, in UTC, as the column is compared.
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
     * Write the record of a check and its line in the log, in the caller's transaction, holding nothing
     * of what was scanned.
     *
     * @param  AccessAction  $action  What the caller was doing.
     * @param  ?IntegrationKey  $key  The key that asked; null where a signed-in person asked.
     * @param  ?Person  $person  The person the credential belongs to, or the person asked about; null for nobody.
     * @param  ?AccessCredentialType  $type  The type of credential shown; null where none is known.
     * @param  AccessAnswer  $answer  The answer.
     * @param  \DateTimeImmutable  $at  The moment of the check.
     * @param  Tool|Area|null  $place  Where it was asked; null for nowhere.
     * @param  ?int  $credentialKey  The row key of the credential's record; null where its type keeps none.
     * @param  ?PublicId  $integrationKeyId  The key that asked, by its id, for the log.
     */
    private function record(AccessAction $action, ?IntegrationKey $key, ?Person $person, ?AccessCredentialType $type, AccessAnswer $answer, \DateTimeImmutable $at, Tool|Area|null $place, ?int $credentialKey, ?PublicId $integrationKeyId): AccessRecord
    {
        $record = new AccessRecord([
            'integration_key_id' => $key?->id,
            'action' => $action,
            'person_id' => $person?->id,
            'credential_type' => $type,
            'allowed' => $answer->allowed,
            'reason' => $answer->allowed ? null : $answer->reason(),
            'checked_at' => $at,
            'tool_id' => $place instanceof Tool ? $place->id : null,
            'area_id' => $place instanceof Area ? $place->id : null,
            'class_pass_id' => $type === AccessCredentialType::ClassPass ? $credentialKey : null,
            'agreements_not_asked' => $answer->agreementsNotAsked,
            'rule_plugin' => $answer->firstRuleRefusal()?->plugin,
            'rule_code' => $answer->firstRuleRefusal()?->code(),
        ]);
        $record->save();

        $this->log->info('Access checked', [
            'integrationKeyId' => $integrationKeyId?->value,
            'action' => $action->value,
            'allowed' => $answer->allowed,
            'reason' => $answer->reason()->value,
            ...($person === null ? [] : ['personId' => $person->public_id]),
            ...($answer->ruleRefusals === [] ? [] : ['ruleRefusals' => array_map(static fn (RuleVerdict $refusal): array => ['plugin' => $refusal->plugin, 'code' => $refusal->code(), 'words' => $refusal->words()], $answer->ruleRefusals)]),
        ]);

        return $record;
    }
}
