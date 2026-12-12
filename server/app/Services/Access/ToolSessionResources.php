<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Http\Resources\Access\ToolSession as ToolSessionResource;
use App\Http\Resources\Reference;
use App\Models\Access\ToolSession;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Support\Access\ToolSessionState;
use Psr\Clock\ClockInterface;

/**
 * The answers for tool sessions (docs/design.md ACC-9, ACC-13, R129): the one place a session's
 * answer is put together for a caller, each fact read once for a whole page, so a page costs a fixed
 * number of statements whatever its size. Where a session stands is worked out at the moment of the read
 * by {@see ToolSessionState}. Each record a session names, the person, the tool and the hardware, is a
 * reference, given with the session to whoever its own permission gives it.
 */
final readonly class ToolSessionResources
{
    /**
     * @param  ClockInterface  $clock  The moment each session is read at.
     */
    public function __construct(
        private ClockInterface $clock,
    ) {}

    /**
     * The answers for some sessions, in their order.
     *
     * @param  list<ToolSession>  $sessions  The sessions, saved.
     * @return list<ToolSessionResource>
     */
    public function of(array $sessions): array
    {
        $people = AccessRecords::byKey(Person::query(), array_map(static fn (ToolSession $session): int => $session->person_id, $sessions));
        $tools = AccessRecords::byKey(Tool::query(), array_map(static fn (ToolSession $session): int => $session->tool_id, $sessions));
        $keys = AccessRecords::byKey(IntegrationKey::query(), array_map(static fn (ToolSession $session): int => $session->integration_key_id, $sessions));
        $hardware = AccessRecords::byKey(Hardware::query(), array_map(static fn (IntegrationKey $key): ?int => $key->hardware_id, array_values($keys)));
        $now = $this->clock->now();
        $resources = [];
        foreach ($sessions as $session) {
            $person = $people[$session->person_id] ?? null;
            $tool = $tools[$session->tool_id] ?? null;
            $key = $keys[$session->integration_key_id] ?? null;
            $piece = $key?->hardware_id === null ? null : $hardware[$key->hardware_id] ?? null;
            $state = ToolSessionState::of($session, $now);
            $resources[] = new ToolSessionResource(
                $session->publicId(),
                $tool === null ? null : Reference::of($tool),
                $person === null ? null : Reference::of($person),
                $piece === null ? null : Reference::of($piece),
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

        return $resources;
    }
}
