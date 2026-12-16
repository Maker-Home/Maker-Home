<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\Access\ToolSessionEndReason;
use App\Models\Access\AccessRecord;
use App\Models\Access\ToolSession;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Support\Access\ToolSessionState;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\People\PersonMerge;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The tool sessions (docs/design.md ACC-9, ACC-8, ACC-24, P5, P6): the one writer of `tool_sessions`. It
 * opens a session, extends one and ends one, and reads the open session of a tool and of a key, and pages
 * of sessions. Only the access check opens or extends a session, on the one decider's yes, and ends one
 * by a scan off; a reader ends its own by {@see end()}; a reader's open session ends as stopped when its
 * key is revoked, or the reader is moved, taken from its place, retired or set up again
 * ({@see stopOpenedBy()}), and a tool's when the tool is retired ({@see stopAt()}); a loader of past
 * records writes ended ones ({@see writeEnded()}). Nothing else writes one,
 * and no job ends one: a session not ended by its limit ended then, as {@see ToolSessionState}
 * reads it.
 *
 * A session is open while no end is heard and its limit has not come, as SQL in {@see OPEN_SQL}, the one
 * place every look-up of an open session takes it from. Every write but a past session's takes the tool's
 * row for update first and the session's row after it, in the caller's transaction: the credential's claim, then the
 * tool's row, then a session's row, everywhere, so two scans at one tool take turns and never both find
 * it free, and a scan off and a reader's end of one session end it once.
 *
 * Each open, extension and end logs one line with the session's, the tool's, the key's and the person's
 * public ids, and never the credential. No audit entry is written beyond the row's own: a session is a
 * record of activity, as the access record is.
 *
 * Each open announces `toolSession.started`, and each end heard announces `toolSession.ended` once, in the
 * transaction that writes it ({@see ToolSessionAnnouncements}); an extension and a past session a loader
 * writes announce nothing. A hook is told after the fact and changes nothing of it.
 */
final readonly class ToolSessions
{
    /** A session open at a moment, as SQL over `tool_sessions`, taking the moment once. */
    public const string OPEN_SQL = '(tool_sessions.ended_at IS NULL AND tool_sessions.ends_by > ?::timestamptz)';

    /** The area a session belongs to, as SQL over `tool_sessions`: its tool's area now. */
    public const string AREA_SQL = '(SELECT tools.area_id FROM tools WHERE tools.id = tool_sessions.tool_id)';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of a reader's end and a stop. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  The moment of an end that a reader reports.
     * @param  LoggerInterface  $log  Where each open, extension and end is logged.
     * @param  CursorPager  $pager  Pages the list.
     * @param  ToolSessionsTable  $table  Whether the table is there yet.
     * @param  ToolSessionAnnouncements  $announcements  Announces each open and each end heard.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private CursorPager $pager,
        private ToolSessionsTable $table,
        private ToolSessionAnnouncements $announcements,
    ) {}

    /**
     * Whether sessions are kept yet: false while the migration that adds them is pending, when no session
     * is opened, read or ended.
     */
    public function kept(): bool
    {
        return $this->table->isThere();
    }

    /**
     * Keep a query of sessions to those open at a moment.
     *
     * @param  Builder<ToolSession>  $query  The query; changed in place.
     * @param  \DateTimeInterface  $at  The moment.
     * @param  bool  $open  True for those open, false for those ended.
     */
    public static function whereOpen(Builder $query, \DateTimeInterface $at, bool $open = true): void
    {
        $query->whereRaw(($open ? '' : 'NOT ').self::OPEN_SQL, [$at->format(IntegrationKey::MOMENT_FORMAT)]);
    }

    /**
     * A tool's row read again and taken for update until the caller's transaction ends: the second lock of
     * every write of a session, after the credential's claim.
     *
     * @param  Tool  $tool  The tool.
     * @return Tool The tool as it now stands.
     *
     * @throws \LogicException When the tool is gone, which a tool never is.
     */
    public function lockTool(Tool $tool): Tool
    {
        return Tool::query()->whereKey($tool->id)->lockForUpdate()->first() ?? throw new \LogicException('A tool is never deleted.');
    }

    /**
     * The session open at a tool at a moment, taken for update until the caller's transaction ends; null
     * where it is free. The caller holds the tool's row already.
     *
     * @param  Tool  $tool  The tool, locked.
     * @param  \DateTimeInterface  $at  The moment.
     */
    public function openAtTool(Tool $tool, \DateTimeInterface $at): ?ToolSession
    {
        $query = ToolSession::query()->where('tool_id', $tool->id);
        self::whereOpen($query, $at);

        return $query->orderBy('id')->lockForUpdate()->first();
    }

    /**
     * Who holds each of some tools at a moment: for each tool with an open session, the person it is for,
     * in one statement for them all.
     *
     * @param  list<int>  $toolKeys  The tools, by row key.
     * @param  \DateTimeInterface  $at  The moment.
     * @return array<int, int> By the tool's row key, the row key of the person its open session is for; a free tool is left out.
     */
    public function holders(array $toolKeys, \DateTimeInterface $at): array
    {
        if ($toolKeys === [] || ! $this->kept()) {
            return [];
        }
        $query = ToolSession::query()->whereIn('tool_id', array_values(array_unique($toolKeys)));
        self::whereOpen($query, $at);
        $holders = [];
        foreach ($query->orderBy('id')->get(['tool_id', 'person_id']) as $session) {
            $holders[$session->tool_id] ??= $session->person_id;
        }

        return $holders;
    }

    /**
     * The session each of some keys opened that is open at a moment, in one statement for them all.
     *
     * @param  list<int>  $keyIds  The keys, by row key.
     * @param  \DateTimeInterface  $at  The moment.
     * @return array<int, ToolSession> By the key's row key; a key with no open session is left out.
     */
    public function openOfKeys(array $keyIds, \DateTimeInterface $at): array
    {
        if ($keyIds === [] || ! $this->kept()) {
            return [];
        }
        $query = ToolSession::query()->whereIn('integration_key_id', array_values(array_unique($keyIds)));
        self::whereOpen($query, $at);
        $open = [];
        foreach ($query->orderBy('id')->get() as $session) {
            $open[$session->integration_key_id] ??= $session;
        }

        return $open;
    }

    /**
     * Open a session at a tool, on an allowed check, in the caller's transaction, which holds the tool's
     * row: the tool's mode, from the moment, to the moment and the tool's time, announced as started. The
     * caller has its actor set.
     *
     * @param  Tool  $tool  The tool, locked.
     * @param  Person  $person  Whom the check allowed.
     * @param  IntegrationKey  $key  The hardware's key that asked.
     * @param  AccessRecord  $record  The check, saved and allowed.
     * @param  \DateTimeImmutable  $at  The moment of the check.
     */
    public function open(Tool $tool, Person $person, IntegrationKey $key, AccessRecord $record, \DateTimeImmutable $at): ToolSession
    {
        $session = new ToolSession([
            'tool_id' => $tool->id,
            'person_id' => $person->id,
            'integration_key_id' => $key->id,
            'opened_by_access_record_id' => $record->id,
            'mode' => $tool->sessionMode(),
            'started_at' => $at,
            'ends_by' => $at->modify('+'.$tool->sessionSeconds().' seconds'),
            'ended_at' => null,
            'end_reason' => null,
            'end_reported_at' => null,
            'ended_by_access_record_id' => null,
        ]);
        $session->save();
        $this->logged('Tool session opened', $session, $tool->public_id, $key->public_id, $person->public_id);
        $this->announcements->started($session, $tool->public_id, $person->public_id, $this->hardwareOf($key->id));

        return $session;
    }

    /**
     * Extend a session that runs on only, on its holder's allowed scan at the reader that opened it: it
     * now ends by the moment and the tool's time as it stands. The caller holds the tool's row and the
     * session's, and has its actor set.
     *
     * @param  ToolSession  $session  The session, open and locked.
     * @param  Tool  $tool  Its tool, locked.
     * @param  IntegrationKey  $key  The key that asked.
     * @param  Person  $person  Its holder.
     * @param  \DateTimeImmutable  $at  The moment of the check.
     */
    public function extend(ToolSession $session, Tool $tool, IntegrationKey $key, Person $person, \DateTimeImmutable $at): ToolSession
    {
        $session->ends_by = CarbonImmutable::instance($at->modify('+'.$tool->sessionSeconds().' seconds'));
        $session->save();
        $this->logged('Tool session extended', $session, $tool->public_id, $key->public_id, $person->public_id);

        return $session;
    }

    /**
     * End a session that runs on and off, on its holder's scan at the reader that opened it: it ended at
     * the moment, scanned off, heard then, by that check, its end announced once. The caller holds the
     * tool's row and the session's, and has its actor set.
     *
     * @param  ToolSession  $session  The session, open and locked.
     * @param  Tool  $tool  Its tool, locked.
     * @param  IntegrationKey  $key  The key that asked.
     * @param  Person  $person  Its holder.
     * @param  AccessRecord  $record  The check of the scan, saved.
     * @param  \DateTimeImmutable  $at  The moment of the check.
     */
    public function scanOff(ToolSession $session, Tool $tool, IntegrationKey $key, Person $person, AccessRecord $record, \DateTimeImmutable $at): ToolSession
    {
        $session->ended_at = CarbonImmutable::instance($at);
        $session->end_reason = ToolSessionEndReason::ScannedOff;
        $session->end_reported_at = CarbonImmutable::instance($at);
        $session->ended_by_access_record_id = $record->id;
        $session->save();
        $this->logged('Tool session ended', $session, $tool->public_id, $key->public_id, $person->public_id);
        $this->announcements->ended($session, $tool->public_id, $person->public_id, $this->hardwareOf($key->id), $at);

        return $session;
    }

    /**
     * A session by its public id, open or ended; null for an id that names none.
     *
     * @param  string  $publicId  The id as a path gave it.
     */
    public function find(string $publicId): ?ToolSession
    {
        if (! PublicId::isWellFormed($publicId) || ! $this->kept()) {
            return null;
        }

        return ToolSession::query()->where('public_id', $publicId)->first();
    }

    /**
     * A reader's end of a session it opened (ACC-8, ACC-24): where no end is heard yet, it ended at the
     * moment the reader gives, brought between its start and the earlier of now and its limit, so a
     * reader's clock neither lengthens it nor ends it before it began, for the reason given, heard now.
     * Where an end was heard already, nothing changes, so a repeat is answered as the first. It runs in a
     * transaction of its own, under the tool's row and then the session's. The caller has its actor set,
     * and is the key that opened the session, which the operation asks before anything else.
     *
     * @param  ToolSession  $session  The session the path named.
     * @param  int  $keyId  The row key of the key that calls, the one that opened it.
     * @param  ToolSessionEndReason  $reason  Why it ended, one a reader reports.
     * @param  ?\DateTimeImmutable  $endedAt  When it ended, as the reader says; null for now.
     *
     * @throws \InvalidArgumentException For a scan off, which a reader does not report.
     * @throws \LogicException For a key that did not open the session, which the operation refuses first.
     */
    public function end(ToolSession $session, int $keyId, ToolSessionEndReason $reason, ?\DateTimeImmutable $endedAt): true
    {
        if (! in_array($reason, ToolSessionEndReason::reported(), true)) {
            throw new \InvalidArgumentException('Only the access check ends a session by a scan off.');
        }
        if ($session->integration_key_id !== $keyId) {
            throw new \LogicException('Only the key that opened a session ends it: the operation refuses any other caller first.');
        }

        return $this->connections->connection()->transaction(function () use ($session, $reason, $endedAt): true {
            $tool = Tool::query()->whereKey($session->tool_id)->lockForUpdate()->first() ?? throw new \LogicException('A tool is never deleted.');
            $locked = ToolSession::query()->whereKey($session->id)->lockForUpdate()->first() ?? throw new \LogicException('A session is never deleted.');
            if ($locked->ended_at !== null) {
                return true;
            }
            $this->ended($locked, $tool, $reason, $endedAt);

            return true;
        });
    }

    /**
     * End, now and as stopped, every open session some keys opened: the keys of a reader being revoked,
     * moved, taken from its place, retired or set up again, which can no longer speak for its tool, in the
     * caller's transaction. A session already ended, or past its limit, is left as it is. The caller has
     * its actor set.
     *
     * The tools are taken for update first, in the order of their row keys: each tool a key's hardware is
     * located at now, where a check from that key could be opening a session, and each tool a key has an
     * open session at. A check from one of the keys at such a tool either took the tool's row first, and
     * has committed its session before these locks are given, so the sessions read after them end it too;
     * or takes it after, and then reads the key's row again in share mode and the hardware's place again,
     * so it waits for the caller's transaction to commit and opens no session for a key it revoked or at a
     * tool its reader has left ({@see AccessCheck}). A caller that locks a key's row does so after this, as
     * the check does: the check takes the tool's row and then a share of the key's row, so a revoke that
     * took the key's row first would wait on the tool while the check waited on the key.
     *
     * @param  list<int>  $keyIds  The keys, by row key.
     */
    public function stopOpenedBy(array $keyIds): void
    {
        if ($keyIds === [] || ! $this->kept()) {
            return;
        }
        $keyIds = array_values(array_unique($keyIds));
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $openAt = ToolSession::query()->whereIn('integration_key_id', $keyIds)->select('tool_id');
        self::whereOpen($openAt, $now);
        $tools = Tool::query()
            ->where(static function (Builder $either) use ($keyIds, $openAt): void {
                $either->whereIn('id', Hardware::query()->whereNotNull('hardware.tool_id')
                    ->whereIn('hardware.id', IntegrationKey::query()->whereIn('id', $keyIds)->whereNotNull('hardware_id')->select('hardware_id'))
                    ->select('hardware.tool_id'))
                    ->orWhereIn('id', $openAt);
            })
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $query = ToolSession::query()->whereIn('integration_key_id', $keyIds);
        self::whereOpen($query, $now);
        foreach ($query->orderBy('tool_id')->orderBy('id')->get() as $session) {
            $tool = $tools->get($session->tool_id) ?? Tool::query()->whereKey($session->tool_id)->lockForUpdate()->first() ?? throw new \LogicException('A tool is never deleted.');
            $locked = ToolSession::query()->whereKey($session->id)->lockForUpdate()->first() ?? throw new \LogicException('A session is never deleted.');
            if ($locked->ended_at === null) {
                $this->ended($locked, $tool, ToolSessionEndReason::Stopped, $now);
            }
        }
    }

    /**
     * End, now and as stopped, the session open at a tool being retired, in the caller's transaction,
     * which holds the tool's row. None is left open by then, since a tool is retired only once no hardware
     * is located at it and moving or retiring a reader ends its session; this keeps it so whatever else
     * changes. The caller has its actor set.
     *
     * @param  Tool  $tool  The tool, locked.
     */
    public function stopAt(Tool $tool): void
    {
        if (! $this->kept()) {
            return;
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $query = ToolSession::query()->where('tool_id', $tool->id);
        self::whereOpen($query, $now);
        foreach ($query->orderBy('id')->lockForUpdate()->get() as $session) {
            $this->ended($session, $tool, ToolSessionEndReason::Stopped, $now);
        }
    }

    /**
     * Write a session that was opened and ended in the past, as a loader of past records writes it: the
     * one way a session is written other than by the check, a reader's end and a stop, and reached by no
     * operation. It is written in the caller's transaction, ended or run to its limit, never open, at the
     * moments the loader gives. The caller has its actor set.
     *
     * @param  Tool  $tool  Its tool, whose mode it takes.
     * @param  Person  $person  Whom it was for.
     * @param  IntegrationKey  $key  The hardware's key that opened it.
     * @param  AccessRecord  $opened  The allowed check that opened it, saved.
     * @param  \DateTimeImmutable  $startedAt  When it started.
     * @param  \DateTimeImmutable  $endsBy  Its limit.
     * @param  ?ToolSessionEndReason  $reason  How it ended; null where no end was heard and its limit ended it.
     * @param  ?\DateTimeImmutable  $endedAt  When it ended, between its start and its limit; null with no reason.
     * @param  ?AccessRecord  $scannedOffBy  The check of the scan that ended it, for a scan off alone.
     *
     * @throws \InvalidArgumentException For a session that would be open now, an end outside its start and
     *                                   its limit, or a check of a scan off with no scan off.
     */
    public function writeEnded(Tool $tool, Person $person, IntegrationKey $key, AccessRecord $opened, \DateTimeImmutable $startedAt, \DateTimeImmutable $endsBy, ?ToolSessionEndReason $reason, ?\DateTimeImmutable $endedAt, ?AccessRecord $scannedOffBy = null): ToolSession
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        if ($startedAt > $endsBy || ($reason === null ? ($endedAt !== null || $endsBy > $now) : ($endedAt === null || $endedAt < $startedAt || $endedAt > $endsBy || $endedAt > $now))) {
            throw new \InvalidArgumentException('A past session ended between its start and its limit, or ran to a limit that has passed.');
        }
        if (($scannedOffBy !== null) !== ($reason === ToolSessionEndReason::ScannedOff)) {
            throw new \InvalidArgumentException('A session scanned off names the check of that scan, and no other does.');
        }
        $session = new ToolSession([
            'tool_id' => $tool->id,
            'person_id' => $person->id,
            'integration_key_id' => $key->id,
            'opened_by_access_record_id' => $opened->id,
            'mode' => $tool->sessionMode(),
            'started_at' => $startedAt,
            'ends_by' => $endsBy,
            'ended_at' => $endedAt,
            'end_reason' => $reason,
            'end_reported_at' => $endedAt,
            'ended_by_access_record_id' => $scannedOffBy?->id,
        ]);
        $session->save();

        return $session;
    }

    /**
     * One page of the sessions, newest first by their start, then by public id compared byte by byte.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ToolSessionFilters  $filters  Which sessions are kept.
     * @return Page<ToolSession>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ToolSessionFilters $filters): Page|Refusal
    {
        $query = ToolSession::query();
        AccessRecords::keepToAreasBy($query, $filters->within, self::AREA_SQL);
        if ($filters->person !== null) {
            $query->where('person_id', $filters->person->id);
        }
        if ($filters->tool !== null) {
            $query->where('tool_id', $filters->tool->id);
        }
        if ($filters->open !== null) {
            self::whereOpen($query, $this->clock->now(), $filters->open);
        }
        if ($filters->startedAtFrom !== null) {
            $query->where('started_at', '>=', $filters->startedAtFrom->format(IntegrationKey::MOMENT_FORMAT));
        }
        if ($filters->startedAtBefore !== null) {
            $query->where('started_at', '<', $filters->startedAtBefore->format(IntegrationKey::MOMENT_FORMAT));
        }
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $query->orderByDesc('started_at')->orderByDesc('public_id');

        /** @var Page<ToolSession>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * Move every session a person merged into another held to the person kept, through the audit path.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveReferences(PersonMerge $merge): void
    {
        if (! $this->kept()) {
            return;
        }
        foreach (ToolSession::personColumns() as $column) {
            foreach (ToolSession::query()->where($column, $merge->from->id)->orderBy('id')->get() as $session) {
                $session->movePersonReference($column, $merge);
            }
        }
    }

    /**
     * Write a reader's end, or a stop, of a session no end was heard for: at the moment given, or now,
     * brought between its start and the earlier of now and its limit, heard now, its end announced once.
     *
     * @param  ToolSession  $session  The session, locked, with no end heard.
     * @param  Tool  $tool  Its tool, locked.
     * @param  ToolSessionEndReason  $reason  Why it ended.
     * @param  ?\DateTimeImmutable  $endedAt  When it ended, as given; null for now.
     */
    private function ended(ToolSession $session, Tool $tool, ToolSessionEndReason $reason, ?\DateTimeImmutable $endedAt): void
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $latest = min($now, $session->ends_by->toDateTimeImmutable());
        $at = max($session->started_at->toDateTimeImmutable(), min($endedAt ?? $now, $latest));
        $session->ended_at = CarbonImmutable::instance($at);
        $session->end_reason = $reason;
        $session->end_reported_at = CarbonImmutable::instance($now);
        $session->ended_by_access_record_id = null;
        $session->save();
        $key = IntegrationKey::query()->whereKey($session->integration_key_id)->value('public_id');
        $person = Person::query()->whereKey($session->person_id)->value('public_id');
        $this->logged('Tool session ended', $session, $tool->public_id, is_string($key) ? $key : '', is_string($person) ? $person : '');
        $this->announcements->ended($session, $tool->public_id, is_string($person) ? $person : '', $this->hardwareOf($session->integration_key_id), $now);
    }

    /**
     * The public id of the hardware a key was made for; null for a key made for none.
     *
     * @param  int  $keyId  The key's row key.
     */
    private function hardwareOf(int $keyId): ?string
    {
        $hardwareId = Hardware::query()->join('integration_keys', 'integration_keys.hardware_id', '=', 'hardware.id')
            ->where('integration_keys.id', $keyId)->value('hardware.public_id');

        return is_string($hardwareId) ? $hardwareId : null;
    }

    /**
     * Log one line of a session's open, extension or end: its, its tool's, its key's and its person's public
     * ids, its end's reason where it has one, and nothing of the credential.
     *
     * @param  string  $message  What happened.
     * @param  ToolSession  $session  The session, saved.
     * @param  string  $toolId  Its tool's public id.
     * @param  string  $keyId  Its key's public id.
     * @param  string  $personId  Its person's public id.
     */
    private function logged(string $message, ToolSession $session, string $toolId, string $keyId, string $personId): void
    {
        $this->log->info($message, [
            'toolSessionId' => $session->public_id,
            'toolId' => $toolId,
            'integrationKeyId' => $keyId,
            'personId' => $personId,
            ...($session->end_reason === null ? [] : ['endReason' => $session->end_reason->value]),
        ]);
    }
}
