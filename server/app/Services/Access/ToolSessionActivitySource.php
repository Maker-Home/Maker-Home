<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Activity\SensitiveActivitySource;
use App\Contracts\PermissionAnswer;
use App\Enums\Access\ToolSessionActivity;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Models\Access\ToolSession;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Support\Access\ToolSessionState;
use App\Support\Activity\ActivityBound;
use App\Support\Activity\ActivityLine;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;

/**
 * The tool session lines of a person's activity (docs/design.md ADM-2, ACC-9, ACC-13, SEC-59): each
 * session of theirs at a tool, at the moment it started, open or ended, with how long it ran so far and,
 * for one ended, why. Where it stands is worked out at the read ({@see ToolSessionState}). Lines at one
 * moment come by their session's id, the greater first, compared byte by byte.
 *
 * It keeps to what the access record's reading gives the same caller: a caller whose holding of the access
 * record is limited to areas is given the sessions at the tools of those areas and of every area inside
 * them alone; the tool is given only to a caller who may see it, and the key that opened the session only
 * to a caller who may see integration keys. The person's own sessions are found by the person they name,
 * which a merge moves to the person kept (MEM-14). A line holds nothing of what was scanned. Its lines ask
 * a recent reauthentication, and asking it is a reading of the person, which the activity part records.
 */
final readonly class ToolSessionActivitySource implements SensitiveActivitySource
{
    /**
     * @param  AccessRecords  $records  What the caller's limits reach.
     * @param  ToolSessionsTable  $table  Whether sessions are kept yet.
     * @param  PermissionAnswer  $permissions  Whether the caller may see integration keys.
     * @param  \Closure(): Caller  $caller  Who is calling now: a source is made once and asked in each request.
     * @param  ClockInterface  $clock  The moment each session is read at.
     */
    public function __construct(
        private AccessRecords $records,
        private ToolSessionsTable $table,
        private PermissionAnswer $permissions,
        private \Closure $caller,
        private ClockInterface $clock,
    ) {}

    /**
     * The type of line it gives.
     */
    #[\Override]
    public function type(): ActivityType
    {
        return ActivityType::ToolSession;
    }

    /**
     * The permission that shows its lines: reading the access record.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessToolSessionView];
    }

    /**
     * Its lines ask a recent reauthentication, as the access record does (SEC-59).
     */
    #[\Override]
    public function asksReauthentication(): bool
    {
        return true;
    }

    /**
     * The person's tool sessions in the areas the caller reaches, counted in one statement; none before their table is there, as no line is given.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function count(Person $person): int
    {
        return $this->table->isThere() ? CursorPager::cappedCount($this->sessions($person)) : 0;
    }

    /**
     * The person's tool sessions, kept to the areas the caller may read them in, in no order.
     *
     * @param  Person  $person  The person.
     * @return Builder<ToolSession>
     */
    private function sessions(Person $person): Builder
    {
        $query = ToolSession::query()->where('person_id', $person->id);
        AccessRecords::keepToAreasBy($query, $this->records->reach(($this->caller)(), Permission::AccessToolSessionView), ToolSessions::AREA_SQL);

        return $query;
    }

    /**
     * The person's sessions that the bound and the caller's reach let through, newest first, at most the
     * limit, in a fixed number of statements: the reaches, the sessions, then their tools and keys.
     *
     * @param  Person  $person  The person.
     * @param  ActivityBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     */
    #[\Override]
    public function lines(Person $person, ActivityBound $bound, int $limit): array
    {
        if (! $this->table->isThere()) {
            return [];
        }
        $caller = ($this->caller)();
        $query = $this->sessions($person);
        self::bounded($query, $bound);
        /** @var list<ToolSession> $sessions */
        $sessions = $query->orderByDesc('started_at')->orderByRaw('public_id COLLATE "C" DESC')->limit($limit)->get()->all();
        if ($sessions === []) {
            return [];
        }
        $tools = AccessRecords::byKey(Tool::query(), array_map(static fn (ToolSession $session): int => $session->tool_id, $sessions));
        // A key is named only to a caller who may see integration keys, as everywhere a key is named.
        $seesKeys = $this->permissions->holdsForEveryRecord($caller, Permission::SystemIntegrationKeyView) === true;
        $keys = $seesKeys ? AccessRecords::byKey(IntegrationKey::query(), array_map(static fn (ToolSession $session): int => $session->integration_key_id, $sessions)) : [];
        $toolReach = $this->records->reach($caller, Permission::AccessToolView);
        $now = $this->clock->now();
        $lines = [];
        foreach ($sessions as $session) {
            $state = ToolSessionState::of($session, $now);
            $facts = [];
            $tool = $tools[$session->tool_id] ?? null;
            if ($tool !== null && AccessRecords::reaches($toolReach, $tool->area_id)) {
                $facts['toolId'] = $tool->public_id;
                $facts['tool'] = $tool->name;
            }
            $facts['seconds'] = (string) $state->seconds;
            if ($state->endReason !== null) {
                $facts['endReason'] = $state->endReason->value;
            }
            $key = $keys[$session->integration_key_id] ?? null;
            $lines[] = new ActivityLine(
                $state->open ? ToolSessionActivity::Open : ToolSessionActivity::Ended,
                $session->started_at->toDateTimeImmutable(),
                $session->publicId(),
                $facts,
                null,
                $key?->publicId(),
            );
        }

        return $lines;
    }

    /**
     * Keep the query to the sessions a bound lets through.
     *
     * @param  Builder<ToolSession>  $query  The query; changed in place.
     * @param  ActivityBound  $bound  Where the lines begin.
     */
    private static function bounded(Builder $query, ActivityBound $bound): void
    {
        if ($bound->moment === null) {
            return;
        }
        $moment = $bound->moment->format(IntegrationKey::MOMENT_FORMAT);
        if ($bound->afterRecordId === null) {
            $query->where('started_at', $bound->momentIncluded ? '<=' : '<', $moment);

            return;
        }
        $after = $bound->afterRecordId->value;
        $query->where(static fn (Builder $older): Builder => $older->where('started_at', '<', $moment)->orWhere(static fn (Builder $same): Builder => $same->where('started_at', '=', $moment)->whereRaw('public_id COLLATE "C" < ?', [$after])));
    }
}
