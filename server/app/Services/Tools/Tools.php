<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Enums\Access\ToolSessionMode;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\PlaceAgeLines;
use App\Services\Access\ToolSessions;
use App\Services\Access\ToolSessionsTable;
use App\Services\Hardware\HardwareChanges;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Areas\AreaTreeSql;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Tools\ToolChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;

/**
 * The tools (docs/design.md ACC-29, ACC-12, R598): the one place a tool is made, changed, retired,
 * marked out of service and returned to it, found and listed. Who may do so is the permission
 * function's; each change is audited.
 *
 * A tool is a name an admin types, with the area it belongs to or none (D284). The area a change names
 * is the caller's to find and lock first, so it is not retired while the tool is given it. A tool is out
 * of service by its own mark or by a mark of its area or of an area above it, worked out when asked. A tool is retired and never deleted, and is not retired while hardware
 * that is not retired is located at it. A retired tool is still read, listed by the list's filter of the retired, and takes no change.
 * Each change takes the tool's row for update, so two changes of one tool take turns, and writes nothing
 * where nothing changes.
 */
final readonly class Tools
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  The moment of a mark or a retirement.
     * @param  KeyColumns  $keyColumns  Writes who marks it out of service, the integration key's column once it is there.
     * @param  PlaceAgeLines  $ageLines  Gives a new tool each band's default line.
     * @param  ToolSessionsTable  $sessionsTable  Whether a tool keeps how its sessions run yet.
     * @param  ToolSessions  $sessions  Ends the session open at a tool retired.
     * @param  HardwareChanges  $hardwareChanges  Tells the hardware located at a tool of its new name or mark (HW-7).
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private KeyColumns $keyColumns,
        private PlaceAgeLines $ageLines,
        private ToolSessionsTable $sessionsTable,
        private ToolSessions $sessions,
        private HardwareChanges $hardwareChanges,
    ) {}

    /**
     * Make a tool, in service, with each band's default line (AGE-3), its sessions on and off for four
     * hours where nothing else is given (ACC-9). The caller has its actor set.
     *
     * @param  string  $name  Its name, 1 to 100 characters.
     * @param  ?Area  $area  The area it belongs to, not retired and locked; null for none.
     * @param  ?ToolSessionMode  $sessionMode  How its sessions run; null for on and off.
     * @param  ?int  $sessionSeconds  How long a session runs, 60 to 86400 seconds; null for {@see Tool::SESSION_SECONDS}.
     */
    public function create(string $name, ?Area $area, ?ToolSessionMode $sessionMode = null, ?int $sessionSeconds = null): Tool
    {
        return $this->connections->connection()->transaction(function () use ($name, $area, $sessionMode, $sessionSeconds): Tool {
            $tool = new Tool([
                'name' => $name,
                'area_id' => $area?->id,
                'out_of_service_reason' => null,
                'out_of_service_since' => null,
                'out_of_service_by_person_id' => null,
                'retired_at' => null,
                ...($this->sessionsTable->isThere() ? [
                    'session_mode' => $sessionMode ?? ToolSessionMode::OnAndOff,
                    'session_seconds' => $sessionSeconds ?? Tool::SESSION_SECONDS,
                ] : []),
            ]);
            $tool->save();
            $this->ageLines->startTool($tool);

            return $tool;
        });
    }

    /**
     * Change a tool's name, its area, or how its sessions run and for how long. A change changes no session
     * open at it: a session keeps the mode and the limit it has, and only an on-only extension takes the
     * new time. The caller has its actor set.
     *
     * @param  Tool  $tool  The tool the path named.
     * @param  ToolChange  $change  What changes.
     * @return Tool|Refusal The tool as it now stands, or a refusal with code `notFound` for one retired.
     */
    public function change(Tool $tool, ToolChange $change): Tool|Refusal
    {
        $sessionsKept = $this->sessionsTable->isThere();

        return $this->act($tool, function (Tool $locked) use ($change, $sessionsKept): Tool {
            if ($change->name !== null) {
                $locked->name = $change->name;
                if ($locked->isDirty('name')) {
                    $this->hardwareChanges->announceAt($locked, false, ['location']);
                }
            }
            if ($change->changesArea) {
                $locked->area_id = $change->area?->id;
            }
            if ($sessionsKept && $change->sessionMode !== null) {
                $locked->session_mode = $change->sessionMode;
            }
            if ($sessionsKept && $change->sessionSeconds !== null) {
                $locked->session_seconds = $change->sessionSeconds;
            }

            return $locked;
        });
    }

    /**
     * Mark a tool out of service, or give its mark a new reason. The caller has its actor set.
     *
     * @param  Tool  $tool  The tool the path named.
     * @param  string  $reason  The reason, one line of 1 to 200 characters.
     * @param  ActedBy  $by  Who marks it: a person, an integration key, or the system.
     * @return Tool|Refusal The tool as it now stands, or a refusal with code `notFound` for one retired.
     */
    public function takeOutOfService(Tool $tool, string $reason, ActedBy $by): Tool|Refusal
    {
        $now = $this->now();
        $columns = $this->keyColumns->columns($by, 'tools', 'out_of_service');

        return $this->act($tool, function (Tool $locked) use ($reason, $columns, $now): Tool {
            $locked->markOutOfService($reason, $now, $columns);
            $this->markChanged($locked);

            return $locked;
        });
    }

    /**
     * Lift a tool's own mark. One without a mark is left as it is, and a mark of its area stays. The caller has its actor set.
     *
     * @param  Tool  $tool  The tool the path named.
     * @return Tool|Refusal The tool as it now stands, or a refusal with code `notFound` for one retired.
     */
    public function returnToService(Tool $tool): Tool|Refusal
    {
        $nobody = $this->keyColumns->columns(ActedBy::system(), 'tools', 'out_of_service');

        return $this->act($tool, function (Tool $locked) use ($nobody): Tool {
            $locked->returnToService($nobody);
            $this->markChanged($locked);

            return $locked;
        });
    }

    /**
     * Tell the hardware located at a tool that its mark changed, where it did (HW-7).
     *
     * @param  Tool  $locked  The tool, changed and not saved yet.
     */
    private function markChanged(Tool $locked): void
    {
        if ($locked->isDirty(['out_of_service_since', 'out_of_service_reason'])) {
            $this->hardwareChanges->announceAt($locked, false, ['inService', 'outOfServiceReason', 'unlockedUntil', 'cannotUnlockReason']);
        }
    }

    /**
     * Retire a tool now. One retired already is left as it is. A session open at it ends now, as stopped
     * (ACC-9). The caller has its actor set.
     *
     * @param  Tool  $tool  The tool the path named.
     * @return Tool|Refusal The tool as it now stands, or a refusal with code `stillInUse` while hardware
     *                      that is not retired is located at it.
     */
    public function retire(Tool $tool): Tool|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($tool): Tool|Refusal {
            $stored = $this->locked($tool->id) ?? throw new \LogicException('A tool is never deleted.');
            if ($stored->retired_at !== null) {
                return $stored;
            }
            if (Hardware::query()->where('tool_id', $stored->id)->whereNull('retired_at')->exists()) {
                return new Refusal(
                    RefusalCode::StillInUse,
                    'Hardware is still located at this tool. Move it or delete it first.',
                    'Hardware that is not retired is located at the tool.',
                );
            }
            $this->sessions->stopAt($stored);
            $stored->retired_at = $this->now();
            $stored->save();

            return $stored;
        });
    }

    /**
     * A tool by its public id, retired or not.
     *
     * @param  string  $publicId  The public id as it arrived.
     */
    public function record(string $publicId): ?Tool
    {
        return PublicId::isWellFormed($publicId) ? Tool::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * The first tool by a name that is not retired; null for none. For the samples, which make their tools
     * once.
     *
     * @param  string  $name  The name.
     */
    public function named(string $name): ?Tool
    {
        return Tool::query()->where('name', $name)->whereNull('retired_at')->orderBy('id')->first();
    }

    /**
     * A tool that is not retired, by its public id, taken for update until the caller's transaction
     * ends, so it is not retired while hardware is located at it.
     *
     * @param  string  $publicId  The public id as it arrived.
     * @return ?Tool Null for an id that names no tool, or one retired.
     */
    public function inUseForUpdate(string $publicId): ?Tool
    {
        $tool = $this->record($publicId);
        $locked = $tool === null ? null : $this->locked($tool->id);

        return $locked !== null && $locked->retired_at === null ? $locked : null;
    }

    /**
     * The query of every tool the list's filters keep, those not retired or the retired ones alone, by name and then by row key,
     * so the order is total. The list as a caller is given it is built on it ({@see ToolList}), and the
     * tools' report reads its rows through it (docs/design.md REP-3), so a view of the list keeps to what the
     * list does.
     *
     * @param  ?list<int>  $within  Only tools in these areas, by row key; null for every tool.
     * @param  ?list<int>  $inAreas  Only tools in these areas, by row key, an area and every area inside it; null for any.
     * @param  ?bool  $inService  Only tools in service, or only those out of it, each read up the tree; null for both.
     * @param  bool  $retired  Only the tools retired; false for only those not retired.
     * @return Builder<Tool>
     */
    public function listQuery(?array $within, ?array $inAreas, ?bool $inService, bool $retired = false): Builder
    {
        $query = $retired ? Tool::query()->whereNotNull('tools.retired_at') : Tool::query()->whereNull('tools.retired_at');
        foreach ([$within, $inAreas] as $keys) {
            if ($keys !== null) {
                $keys === [] ? $query->whereRaw('false') : $query->whereIn('area_id', $keys);
            }
        }
        if ($inService !== null) {
            $marked = '(tools.out_of_service_since IS NOT NULL OR '.AreaTreeSql::markedFrom('tools.area_id').')';
            $query->whereRaw(($inService ? 'NOT ' : '').$marked);
        }

        return $query->orderBy('name')->orderBy('id');
    }

    /**
     * Move every mark a person merged into another made to the person kept, through the audit path.
     *
     * @param  Person  $from  The person merged.
     * @param  Person  $to  The person kept.
     */
    public function moveReferences(Person $from, Person $to): void
    {
        foreach (Tool::query()->where('out_of_service_by_person_id', $from->id)->orderBy('id')->lockForUpdate()->get() as $tool) {
            $tool->out_of_service_by_person_id = $to->id;
            $tool->save();
        }
    }

    /**
     * Change a tool that is not retired, under a lock, saving it where the change changed anything.
     *
     * @param  Tool  $tool  The tool, read before the transaction.
     * @param  \Closure(Tool): Tool  $change  The change, on the locked copy.
     */
    private function act(Tool $tool, \Closure $change): Tool|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($tool, $change): Tool|Refusal {
            $locked = $this->locked($tool->id);
            if ($locked === null || $locked->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            $changed = $change($locked);
            if ($changed->isDirty()) {
                $changed->save();
            }

            return $changed;
        });
    }

    /**
     * A tool read again inside the transaction, locked until it ends; null when it is gone.
     *
     * @param  int  $key  Its row key.
     */
    private function locked(int $key): ?Tool
    {
        return Tool::query()->whereKey($key)->lockForUpdate()->first();
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
