<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\Authorizer;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessReason;
use App\Enums\Access\ScanActivity;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Models\Access\AccessRecord;
use App\Models\Access\ToolSession;
use App\Models\Areas\Area;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Support\Access\ToolSessionState;
use App\Support\Activity\ActivityLine;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\MergedBound;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The scan lines of a person's activity (docs/design.md ADM-2, R525, ACC-13, SEC-8, SEC-59): each check of
 * a credential of theirs at a door or a machine, allowed or refused, read from the access record, made with
 * start: an ask acted on nothing, and is no scan (ACC-14). A
 * holder's scan off at a tool, recorded not allowed with the reason `sessionEnded`, is no refusal: its line
 * says the session ended, with the tool and how long the session ran, in seconds, and no reason. Lines
 * at one moment come by their record's id, the greater first, compared byte by byte.
 *
 * It keeps to what {@see AccessRecords} gives the same caller: a caller whose holding of the access
 * record is limited to areas is given the checks of those areas and of every area inside them alone, and
 * the tool and the area a check names are given only to a caller who may see each, and the key that
 * asked only to a caller who may see integration keys. The person's own
 * entries are found by the person they name, which a merge moves to the person kept (MEM-14). A line
 * holds nothing of what was scanned. Its lines ask a recent reauthentication, and asking it is a reading
 * of the person, which the activity part records.
 */
final readonly class ScanActivitySource implements ActivitySource
{
    /**
     * @param  AccessRecords  $records  What the caller's limits reach.
     * @param  Authorizer  $permissions  Whether the caller may see integration keys.
     * @param  \Closure(): Caller  $caller  Who is calling now: a source is made once and asked in each request.
     */
    public function __construct(
        private AccessRecords $records,
        private Authorizer $permissions,
        private \Closure $caller,
    ) {}

    /**
     * The type of line it gives.
     */
    #[\Override]
    public function type(): ActivityType
    {
        return ActivityType::Scan;
    }

    /**
     * The permission that shows its lines: reading the access record.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessAccessRecordView];
    }

    /**
     * Its lines ask a recent reauthentication, as the access record does (SEC-59).
     */
    #[\Override]
    public function isReauthenticationRequired(): bool
    {
        return true;
    }

    /**
     * The person's scans in the areas the caller reaches, counted in one statement.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function count(Person $person): int
    {
        return CursorPager::cappedCount($this->scans($person));
    }

    /**
     * The person's scans, kept to the areas the caller may read the access record of, in no order.
     *
     * @param  Person  $person  The person.
     * @return Builder<AccessRecord>
     */
    private function scans(Person $person): Builder
    {
        $query = AccessRecord::query()->where('person_id', $person->id)->where('action', AccessAction::Start->value);
        AccessRecords::keepToAreas($query, $this->records->getAuthorization(($this->caller)(), Permission::AccessAccessRecordView));

        return $query;
    }

    /**
     * The person's checks that the bound and the caller's reach let through, in its direction, at most the
     * limit, in a fixed number of statements: the reaches, the checks, then the sessions they ended, their
     * tools, areas and keys.
     *
     * @param  Person  $person  The person.
     * @param  MergedBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     */
    #[\Override]
    public function listLines(Person $person, MergedBound $bound, int $limit): array
    {
        $caller = ($this->caller)();
        $query = $this->scans($person);
        $bound->keep($query, 'checked_at', 'public_id');
        /** @var list<AccessRecord> $records */
        $records = $bound->ordered($query, 'checked_at', 'public_id')->limit($limit)->get()->all();
        if ($records === []) {
            return [];
        }
        $tools = self::byKey(Tool::query(), array_map(static fn (AccessRecord $record): ?int => $record->tool_id, $records));
        $areas = self::byKey(Area::query(), array_map(static fn (AccessRecord $record): ?int => $record->area_id, $records));
        // A key is named only to a caller who may see integration keys, as everywhere a key is named.
        $seesKeys = $this->permissions->checkAllRecords($caller, Permission::SystemIntegrationKeyView) === true;
        $keys = $seesKeys ? self::byKey(IntegrationKey::query(), array_map(static fn (AccessRecord $record): ?int => $record->integration_key_id, $records)) : [];
        $ended = self::sessionsEndedBy($records);
        $toolAuthorization = $this->records->getAuthorization($caller, Permission::AccessToolView);
        $areaAuthorization = $this->records->getAuthorization($caller, Permission::AccessAreaView);
        $lines = [];
        foreach ($records as $record) {
            $facts = [];
            if ($record->credential_type !== null) {
                $facts['credentialType'] = $record->credential_type->value;
            }
            $session = $ended[$record->id] ?? null;
            if ($session === null && ! $record->allowed && $record->reason !== null) {
                $facts['reason'] = $record->reason->value;
            }
            $tool = $record->tool_id === null ? null : $tools[$record->tool_id] ?? null;
            if ($tool !== null && AccessRecords::isAuthorized($toolAuthorization, $tool->area_id)) {
                $facts['toolId'] = $tool->public_id;
                $facts['tool'] = $tool->name;
            }
            if ($session !== null) {
                $facts['seconds'] = (string) ToolSessionState::of($session, $record->checked_at->toDateTimeImmutable())->seconds;
            }
            $area = $record->area_id === null ? null : $areas[$record->area_id] ?? null;
            $place = null;
            if ($area !== null && AccessRecords::isAuthorized($areaAuthorization, $area->id)) {
                $facts['areaId'] = $area->public_id;
                $facts['area'] = $area->name;
                $place = $area->publicId();
            }
            $key = $record->integration_key_id === null ? null : $keys[$record->integration_key_id] ?? null;
            $lines[] = new ActivityLine(
                match (true) {
                    $record->allowed => ScanActivity::Allowed,
                    $session !== null => ScanActivity::SessionEnded,
                    default => ScanActivity::Refused,
                },
                $record->checked_at->toDateTimeImmutable(),
                $record->publicId(),
                $facts,
                $place,
                $key?->publicId(),
            );
        }

        return $lines;
    }

    /**
     * The sessions some checks ended, each a holder's scan off, read in one statement and only where a
     * check of them is one: a check is recorded with that reason only once sessions are kept.
     *
     * @param  list<AccessRecord>  $records  The checks.
     * @return array<int, ToolSession> By the row key of the check that ended it.
     */
    private static function sessionsEndedBy(array $records): array
    {
        $scansOff = [];
        foreach ($records as $record) {
            if ($record->reason === AccessReason::SessionEnded) {
                $scansOff[] = $record->id;
            }
        }
        if ($scansOff === []) {
            return [];
        }
        $ended = [];
        foreach (ToolSession::query()->whereIn('ended_by_access_record_id', $scansOff)->get() as $session) {
            if ($session->ended_by_access_record_id !== null) {
                $ended[$session->ended_by_access_record_id] = $session;
            }
        }

        return $ended;
    }

    /**
     * Some records by their row keys, read in one statement; a key left null is skipped.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  The query of the records.
     * @param  list<?int>  $keys  The row keys.
     * @return array<int, TModel>
     */
    private static function byKey(Builder $query, array $keys): array
    {
        $wanted = array_values(array_unique(array_filter($keys, static fn (?int $key): bool => $key !== null)));
        if ($wanted === []) {
            return [];
        }
        $found = [];
        foreach ($query->whereKey($wanted)->get() as $model) {
            $key = $model->getKey();
            $found[is_int($key) ? $key : (int) (is_numeric($key) ? $key : 0)] = $model;
        }

        return $found;
    }
}
