<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\WorkingTable;
use App\Models\Access\ToolSession;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Audit\WorkingStore;
use App\Support\Access\ToolSessionState;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The hooks of a tool session (ACC-9, docs/design.md section 6.3, P6): `toolSession.started` when an allowed
 * check opens one, and `toolSession.ended` once for each session, whatever ended it. A hook is told after the
 * fact and changes nothing of it: no session starts, stops or lasts longer because one was announced.
 *
 * A heard end (a scan off, the reader's end, a stop) is announced in the transaction that writes it. A
 * session that nothing ended ended at its limit, as {@see ToolSessionState} reads it, and that moment comes
 * with the clock: {@see announceUnended()}, run every minute by a scheduled job, announces it, and writes
 * nothing on the session. The job takes a session only once its limit is {@see GRACE} seconds past, longer
 * than any request's transaction, so an end heard at the limit has committed with its claim before the job
 * can see the session; and it skips a session another transaction holds, so it never waits on a check or a
 * stop and is never waited on by one. It looks back {@see LOOK_BACK} seconds and no further, so it reads one
 * day's range of the index and never all of history: a session whose limit passed while the scheduler was
 * stopped for longer than that is never announced by the job, though its reader's late end still announces
 * it. Each announced end is claimed in `tool_session_end_announcements` in the
 * transaction that announces the hook, and only the claim that was written announces, so whichever path
 * comes first announces the end and every later one, a reader's late end or a second run of the job,
 * announces nothing.
 *
 * Each hook carries the session's, the tool's, the person's and the hardware's public ids, and plain facts
 * as the session's own answer gives them, moments written as the API writes a moment. It never carries
 * anything of the credential. A subscription that carries no personal data is sent the ids alone, by the
 * announcer's own rule.
 *
 * History is history: a session whose limit had already passed when its row was written, as a loader of
 * past records writes one, is never announced.
 */
final readonly class ToolSessionAnnouncements
{
    /** How many sessions past their limit one transaction of the job claims and announces. */
    public const int CHUNK = 200;

    /** How many seconds past its limit a session must be before the job takes it: longer than any request's transaction. */
    public const int GRACE = 60;

    /** How many seconds back from now the job looks for a limit that passed: one day. */
    public const int LOOK_BACK = 86400;

    /** How the API writes a moment. */
    private const string API_MOMENT = 'Y-m-d\TH:i:s\Z';

    /** How a moment is given to the database. */
    private const string DATABASE_MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each chunk of the job. Its default connection is asked at each call.
     * @param  WorkingStore  $store  The claims.
     * @param  HookAnnouncer  $hooks  Announces each hook.
     * @param  ClockInterface  $clock  The moment of a claim, and of the job's run.
     * @param  int  $chunk  How many sessions one transaction of the job claims; {@see CHUNK} but where a test sets fewer.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private WorkingStore $store,
        private HookAnnouncer $hooks,
        private ClockInterface $clock,
        private int $chunk = self::CHUNK,
    ) {}

    /**
     * Announce that a session started, in the transaction that opened it.
     *
     * @param  ToolSession  $session  The session, saved.
     * @param  string  $toolId  Its tool's public id.
     * @param  string  $personId  Its person's public id.
     * @param  ?string  $hardwareId  The public id of the hardware whose key opened it; null for none.
     */
    public function started(ToolSession $session, string $toolId, string $personId, ?string $hardwareId): void
    {
        $this->hooks->announce(HookName::ToolSessionStarted, [
            ...self::ids($session, $toolId, $personId, $hardwareId),
            'mode' => $session->mode->value,
            'startedAt' => self::moment($session->started_at),
            'endsAt' => self::moment($session->ends_by),
        ]);
    }

    /**
     * Claim a session's end and announce it, in the transaction that wrote the end, unless its end was
     * announced already or it is history.
     *
     * @param  ToolSession  $session  The session, its end written.
     * @param  string  $toolId  Its tool's public id.
     * @param  string  $personId  Its person's public id.
     * @param  ?string  $hardwareId  The public id of the hardware whose key opened it; null for none.
     * @param  \DateTimeInterface  $at  The moment its state is read at.
     * @return bool Whether it was announced now.
     */
    public function ended(ToolSession $session, string $toolId, string $personId, ?string $hardwareId, \DateTimeInterface $at): bool
    {
        if (self::isHistory($session)) {
            return false;
        }
        $claimed = $this->store->statement(
            WorkingTable::ToolSessionEndAnnouncements,
            'INSERT INTO tool_session_end_announcements (tool_session_id, announced_at) VALUES (?, ?::timestamptz) ON CONFLICT DO NOTHING',
            [$session->id, $this->now()->format(self::DATABASE_MOMENT)],
        );
        if ($claimed !== 1) {
            return false;
        }
        $this->announceEnd($session, $toolId, $personId, $hardwareId, $at);

        return true;
    }

    /**
     * Announce the end of every session whose limit passed with no end heard, from {@see LOOK_BACK} seconds
     * ago to {@see GRACE} seconds ago, and whose end was not announced, each once, a chunk at a time, each chunk in a transaction of its own: claimed in one
     * statement, read in four, and announced. Nothing is written on a session.
     *
     * @return int How many were announced in this run.
     */
    public function announceUnended(): int
    {
        $now = $this->now();
        $announced = 0;
        do {
            $claimed = $this->connections->connection()->transaction(fn (): int => $this->announceChunk($now));
            $announced += $claimed;
        } while ($claimed === $this->chunk);

        return $announced;
    }

    /**
     * Claim and announce one chunk of the sessions past their limit with no end heard.
     *
     * @param  \DateTimeImmutable  $now  The moment of the run.
     * @return int How many were claimed and announced.
     */
    private function announceChunk(\DateTimeImmutable $now): int
    {
        $bindings = [
            $now->format(self::DATABASE_MOMENT),
            $now->modify('-'.self::LOOK_BACK.' seconds')->format(self::DATABASE_MOMENT),
            $now->modify('-'.self::GRACE.' seconds')->format(self::DATABASE_MOMENT),
            $this->chunk,
        ];
        /** @var list<object{tool_session_id: int|string}> $rows */
        $rows = $this->store->write(WorkingTable::ToolSessionEndAnnouncements, static fn (Builder $claims): array => $claims->getConnection()->select(
            'INSERT INTO tool_session_end_announcements (tool_session_id, announced_at) '
            .'SELECT tool_sessions.id, ?::timestamptz FROM tool_sessions '
            .'WHERE tool_sessions.ended_at IS NULL AND tool_sessions.ends_by > ?::timestamptz AND tool_sessions.ends_by <= ?::timestamptz '
            .'AND tool_sessions.ends_by > tool_sessions.created_at '
            .'AND NOT EXISTS (SELECT 1 FROM tool_session_end_announcements AS claimed WHERE claimed.tool_session_id = tool_sessions.id) '
            .'ORDER BY tool_sessions.ends_by, tool_sessions.id LIMIT ? '
            .'FOR UPDATE OF tool_sessions SKIP LOCKED '
            .'ON CONFLICT DO NOTHING RETURNING tool_session_id',
            $bindings,
            false,
        ));
        if ($rows === []) {
            return 0;
        }
        $sessions = ToolSession::query()->whereIn('id', array_map(static fn (object $row): int => (int) $row->tool_session_id, $rows))->orderBy('id')->get();
        $tools = Tool::query()->whereIn('id', $sessions->pluck('tool_id')->unique()->values()->all())->pluck('public_id', 'id');
        $people = Person::query()->whereIn('id', $sessions->pluck('person_id')->unique()->values()->all())->pluck('public_id', 'id');
        $hardware = Hardware::query()->join('integration_keys', 'integration_keys.hardware_id', '=', 'hardware.id')
            ->whereIn('integration_keys.id', $sessions->pluck('integration_key_id')->unique()->values()->all())
            ->pluck('hardware.public_id', 'integration_keys.id');
        foreach ($sessions as $session) {
            $toolId = $tools->get($session->tool_id);
            $personId = $people->get($session->person_id);
            $hardwareId = $hardware->get($session->integration_key_id);
            $this->announceEnd($session, is_string($toolId) ? $toolId : '', is_string($personId) ? $personId : '', is_string($hardwareId) ? $hardwareId : null, $now);
        }

        return count($rows);
    }

    /**
     * Announce a session's end, claimed already, as it stands at a moment.
     *
     * @param  ToolSession  $session  The session.
     * @param  string  $toolId  Its tool's public id.
     * @param  string  $personId  Its person's public id.
     * @param  ?string  $hardwareId  The public id of the hardware whose key opened it; null for none.
     * @param  \DateTimeInterface  $at  The moment its state is read at.
     */
    private function announceEnd(ToolSession $session, string $toolId, string $personId, ?string $hardwareId, \DateTimeInterface $at): void
    {
        $state = ToolSessionState::of($session, $at);
        $this->hooks->announce(HookName::ToolSessionEnded, [
            ...self::ids($session, $toolId, $personId, $hardwareId),
            'endedAt' => $state->endedAt === null ? null : self::moment($state->endedAt),
            'endReason' => $state->endReason?->value,
            'endReported' => $state->endReported,
            'seconds' => $state->seconds,
        ]);
    }

    /**
     * The ids a session's hooks carry. An id that is empty, for a record that is gone, is left out.
     *
     * @param  ToolSession  $session  The session.
     * @param  string  $toolId  Its tool's public id.
     * @param  string  $personId  Its person's public id.
     * @param  ?string  $hardwareId  The public id of the hardware whose key opened it; null for none.
     * @return array<string, ?string>
     */
    private static function ids(ToolSession $session, string $toolId, string $personId, ?string $hardwareId): array
    {
        return [
            'toolSessionId' => $session->public_id,
            'toolId' => $toolId === '' ? null : $toolId,
            'personId' => $personId === '' ? null : $personId,
            'hardwareId' => $hardwareId === '' ? null : $hardwareId,
        ];
    }

    /**
     * Whether a session is history: its limit had passed when its row was written, as a loader of past
     * records writes one. A session an allowed check opens always ends after it was written.
     *
     * @param  ToolSession  $session  The session, saved.
     */
    private static function isHistory(ToolSession $session): bool
    {
        return $session->ends_by->lessThanOrEqualTo($session->created_at);
    }

    /**
     * A moment as the API writes it, in UTC to the second.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private static function moment(\DateTimeInterface $moment): string
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format(self::API_MOMENT);
    }

    /**
     * The moment now, from the clock.
     */
    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
