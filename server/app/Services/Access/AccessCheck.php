<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\Access\ToolSessionMode;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Tools\Tool;
use App\Services\Events\EventDays;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessCheckOutcome;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AccessWords;
use App\Support\Access\RuleVerdict;
use App\Support\Access\ToolSessionState;
use App\Support\Api\StandardRefusals;
use App\Support\Areas\AreaChain;
use App\Support\PublicId;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The access check made with start (docs/design.md ACC-8, ACC-13, SEC-10, LOG-3): a credential was
 * scanned, and the caller acts on the answer. It has {@see CredentialScan} find whose the credential is,
 * read that person if they still stand and, for a credential that works, use it once, then asks the one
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
 * which names its registration (EVT-37), whether the waiver was not asked (MIG-24), and the plugin's rule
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
 */
final readonly class AccessCheck
{
    /**
     * @param  CredentialScan  $scan  Whose a credential is, and its use.
     * @param  AccessDecision  $decision  The one decider.
     * @param  IntegrationKeyService  $keys  The key that asked, by its id.
     * @param  HardwareService  $hardware  The hardware the key stands for, and its demonstration.
     * @param  ClockInterface  $clock  The moment of the check.
     * @param  LoggerInterface  $log  Where each answer is logged.
     * @param  EventDays  $days  The moment of the check on the organization's clock, for the words.
     * @param  WaiverNotAskedColumn  $waiverColumn  Whether the record keeps whether the waiver was not asked yet.
     * @param  ToolSessions  $sessions  The sessions at a tool.
     */
    public function __construct(
        private CredentialScan $scan,
        private AccessDecision $decision,
        private IntegrationKeyService $keys,
        private HardwareService $hardware,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private EventDays $days,
        private WaiverNotAskedColumn $waiverColumn,
        private ToolSessions $sessions,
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

        $record = new AccessRecord([
            'integration_key_id' => $key instanceof IntegrationKey ? $key->id : null,
            'person_id' => $person?->id,
            'credential_type' => $type,
            'allowed' => $answer->allowed,
            'reason' => $answer->allowed ? null : $answer->reason(),
            'checked_at' => $at,
            'tool_id' => $place instanceof Tool ? $place->id : null,
            'area_id' => $place instanceof Area ? $place->id : null,
            'class_pass_id' => $type === AccessCredentialType::ClassPass ? $credentialKey : null,
            ...($this->waiverColumn->isThere() ? ['waiver_not_asked' => $answer->waiverNotAsked] : []),
            'rule_plugin' => $answer->firstRuleRefusal()?->plugin,
            'rule_code' => $answer->firstRuleRefusal()?->code(),
        ]);
        $record->save();

        $this->log->info('Access checked', [
            'integrationKeyId' => $integrationKeyId?->value,
            'allowed' => $answer->allowed,
            'reason' => $answer->reason()->value,
            ...($person === null ? [] : ['personId' => $person->public_id]),
            ...($answer->ruleRefusals === [] ? [] : ['ruleRefusals' => array_map(static fn (RuleVerdict $refusal): array => ['plugin' => $refusal->plugin, 'code' => $refusal->code(), 'words' => $refusal->words()], $answer->ruleRefusals)]),
        ]);

        if ($scanOff && $lockedTool !== null) {
            $ended = $this->sessions->scanOff($session, $lockedTool, $key, $person, $record, $at);

            return new AccessCheckOutcome($answer, AccessWords::sessionEnded(ToolSessionState::of($ended, $at)->seconds), $ended->public_id);
        }
        $lines = AccessWords::of($answer, $person === null ? '' : $person->display_name, $mark->out_of_service_reason ?? '', $notice, $this->days->local($at));
        if ($lockedTool === null || $person === null || ! $answer->allowed) {
            return new AccessCheckOutcome($answer, $lines);
        }
        if ($session === null) {
            $opened = $this->sessions->open($lockedTool, $person, $key, $record, $at);

            return new AccessCheckOutcome($answer, $lines, $opened->public_id, $lockedTool->sessionSeconds());
        }
        $this->sessions->extend($session, $lockedTool, $key, $person, $at);

        return new AccessCheckOutcome($answer, $lines, $session->public_id, $lockedTool->sessionSeconds());
    }
}
