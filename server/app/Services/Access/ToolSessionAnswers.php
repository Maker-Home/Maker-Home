<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Access\HardwareSummary;
use App\Http\Resources\Access\ToolSession as ToolSessionAnswer;
use App\Http\Resources\Roles\PersonSummary;
use App\Http\Resources\Tools\ToolSummary;
use App\Models\Access\ToolSession;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Audit\AuditPath;
use App\Support\Access\ToolSessionState;
use App\Support\Api\Caller;
use Psr\Clock\ClockInterface;

/**
 * The answers for tool sessions (docs/design.md ACC-9, ACC-13, AUD-2, R129): the one place a session's
 * answer is put together for a caller, each fact read once for a whole page, so a page costs a fixed
 * number of statements whatever its size. Where a session stands is worked out at the moment of the read
 * by {@see ToolSessionState}. Each record a session names is given only to a caller who may be given it:
 * the person to a caller who may see their name, the tool and the hardware each to a caller who may see
 * it, under the caller's limits. Looking up who used a tool is recorded: one sensitive read on each person
 * a page names, and on the person a filter looked up, but for the caller themselves, in the request's
 * transaction.
 */
final readonly class ToolSessionAnswers
{
    /**
     * @param  AccessRecords  $records  What the caller's limits reach.
     * @param  VisibleClassesOfMany  $visible  Whose names the caller may see.
     * @param  AuditPath  $audit  Records the reading.
     * @param  ClockInterface  $clock  The moment each session is read at.
     */
    public function __construct(
        private AccessRecords $records,
        private VisibleClassesOfMany $visible,
        private AuditPath $audit,
        private ClockInterface $clock,
    ) {}

    /**
     * The answers for some sessions, in their order, and one sensitive read recorded on each person they
     * name to the caller, and on the person a filter looked up whatever the page holds, but for the caller
     * themselves (AUD-2).
     *
     * @param  list<ToolSession>  $sessions  The sessions, saved.
     * @param  Caller  $caller  Who is asking.
     * @param  ?Person  $lookedUp  The person a filter named, whose name the caller may see; null where none was named.
     * @return list<ToolSessionAnswer>
     */
    public function of(array $sessions, Caller $caller, ?Person $lookedUp = null): array
    {
        $people = AccessRecords::byKey(Person::query(), array_map(static fn (ToolSession $session): int => $session->person_id, $sessions));
        $named = $this->visible->visibleClassesOfMany($caller, array_values($people));
        $tools = AccessRecords::byKey(Tool::query(), array_map(static fn (ToolSession $session): int => $session->tool_id, $sessions));
        $keys = AccessRecords::byKey(IntegrationKey::query(), array_map(static fn (ToolSession $session): int => $session->integration_key_id, $sessions));
        $hardware = AccessRecords::byKey(Hardware::query()->with('tool'), array_map(static fn (IntegrationKey $key): ?int => $key->hardware_id, array_values($keys)));
        $toolReach = $this->records->reach($caller, Permission::AccessToolView);
        $hardwareReach = $this->records->reach($caller, Permission::AccessHardwareView);
        $now = $this->clock->now();
        $shown = $lookedUp === null ? [] : [$lookedUp->id => $lookedUp];
        $answers = [];
        foreach ($sessions as $session) {
            $person = $people[$session->person_id] ?? null;
            if ($person !== null && ! in_array(VisibilityClass::Name, $named[$person->public_id] ?? [], true)) {
                $person = null;
            }
            if ($person !== null) {
                $shown[$person->id] = $person;
            }
            $tool = $tools[$session->tool_id] ?? null;
            $key = $keys[$session->integration_key_id] ?? null;
            $piece = $key?->hardware_id === null ? null : $hardware[$key->hardware_id] ?? null;
            $state = ToolSessionState::of($session, $now);
            $answers[] = new ToolSessionAnswer(
                $session->publicId(),
                $tool !== null && AccessRecords::reaches($toolReach, $tool->area_id) ? ToolSummary::of($tool) : null,
                $person === null ? null : PersonSummary::of($person),
                $piece !== null && AccessRecords::reaches($hardwareReach, $piece->tool_id !== null ? $piece->tool?->area_id : $piece->area_id) ? HardwareSummary::of($piece) : null,
                $session->mode,
                $session->started_at,
                $session->ends_by,
                $state->endedAt,
                $state->endReason,
                $state->endReported,
                $state->open,
                $state->seconds,
            );
        }
        foreach ($shown as $person) {
            if ($caller->personId?->value !== $person->public_id) {
                $this->audit->recordSensitiveRead($person);
            }
        }

        return $answers;
    }
}
