<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionRegistration;
use Database\Fixtures\SessionFixture;

/**
 * A role at the level view in sessions reads and never writes (docs/design.md PRM-2, PRM-3): it calls every
 * read of categories, programs, sessions and the calendar, and is refused every write of them.
 */
final class SessionsViewLevelTest extends SessionsTestCase
{
    public function test_a_role_at_view_in_events_calls_every_read_and_is_refused_every_write(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramView, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $area = $this->ground->area();
        $category = $this->ground->category();
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $session = $this->sessions->event('Listed', [$category], SessionFixture::area($area), $this->at(2), ['registration' => SessionRegistration::None]);
        $span = 'from='.$this->at(0)->format('Y-m-d').'&until='.$this->at(10)->format('Y-m-d');

        foreach ([
            '/api/v1/categories',
            '/api/v1/programs',
            "/api/v1/programs/{$program->id}",
            '/api/v1/sessions?state=draft,published,private,canceled',
            "/api/v1/sessions/{$session->public_id}/neighbors",
            '/api/v1/sessions?'.$span,
            "/api/v1/sessions/{$session->public_id}",
        ] as $read) {
            $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        }

        $key = fn (): array => [...$as, 'Idempotency-Key' => 'view-'.$this->unknownId()->value];
        foreach ([
            ['POST', '/api/v1/areas', ['name' => 'Area two']],
            ['PATCH', "/api/v1/areas/{$area->id}", ['name' => 'Area three']],
            ['DELETE', "/api/v1/areas/{$area->id}", null],
            ['POST', '/api/v1/categories', ['name' => 'Second category']],
            ['PATCH', "/api/v1/categories/{$category->id}", ['name' => 'Third category']],
            ['DELETE', "/api/v1/categories/{$category->id}", null],
            ['POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Safety class two']],
            ['PATCH', "/api/v1/programs/{$program->id}", ['name' => 'Safety class three']],
            ['DELETE', "/api/v1/programs/{$program->id}", null],
            ['POST', $this->sessionsOf('Refused', [$category->id]), [...$this->timesBody()]],
            ['PATCH', "/api/v1/sessions/{$session->public_id}", ['title' => 'Refused']],
            ['PATCH', "/api/v1/sessions/{$session->public_id}", ['startsAt' => self::iso($this->at(3)), 'areas' => [['areaId' => $area->id]], 'place' => ['type' => 'area'], 'reason' => 'Moved.']],
            ['POST', "/api/v1/sessions/{$session->public_id}/publish", null],
            ['POST', "/api/v1/sessions/{$session->public_id}/cancel", ['reason' => 'Gone.']],
            ['POST', "/api/v1/sessions/{$session->public_id}/repeat", ['recurrence' => ['frequency' => 'weekly', 'count' => 3]]],
        ] as [$method, $path, $body]) {
            $this->callOperation($method, $path, $body, $key())->assertStatus(403);
        }
    }
}
