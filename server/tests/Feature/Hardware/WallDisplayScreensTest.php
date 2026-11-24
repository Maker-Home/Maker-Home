<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Events\SetUpForEvents;

/**
 * A wall display's screen and what its key holds (docs/design.md HW-9, HW-14, SEC-67, EVT-2), with the
 * clock stopped: its key reads who is in the building only while its screen is `whosHere`, and on
 * `upcomingEvents`, on no screen and once its screen is changed away it is refused exactly as a key
 * without the permission is, at the very next call; on every screen it reads the calendar as a visitor
 * does; what its key says it holds follows its screen; and setHardwareScreen takes each of its layouts or
 * none, and refuses another name and any words, while a reader keeps any name and words as before.
 */
final class WallDisplayScreensTest extends HardwareTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_its_key_reads_the_roster_only_while_its_screen_is_whos_here(): void
    {
        $admin = $this->manager();
        $display = $this->wallDisplay($admin['headers']);
        $maker = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $without = $this->makeKey($maker['headers'], ['access.access.check', 'access.toolSession.end']);
        $refused = $this->roster($this->withKey($without['key']))->assertStatus(403);

        $this->roster($this->withKey($display['key']))->assertStatus(403);
        $this->assertSame($refused->json('error'), $this->roster($this->withKey($display['key']))->json('error'), 'With no screen it is refused as a key without the permission is.');
        $this->setScreen($display['id'], 'whosHere', $admin['headers'])->assertStatus(200);
        $this->roster($this->withKey($display['key']))->assertStatus(200);
        $this->setScreen($display['id'], 'upcomingEvents', $admin['headers'])->assertStatus(200);
        $this->assertSame([403, $refused->json('error')], $this->refusalOf($this->roster($this->withKey($display['key']))), 'On upcoming events it is refused at the next call.');
        $this->setScreen($display['id'], 'whosHere', $admin['headers'])->assertStatus(200);
        $this->roster($this->withKey($display['key']))->assertStatus(200);
        $this->setScreen($display['id'], '', $admin['headers'])->assertStatus(200);
        $this->assertSame([403, $refused->json('error')], $this->refusalOf($this->roster($this->withKey($display['key']))), 'Changed to no screen, it is refused at the next call.');
    }

    public function test_what_its_key_holds_follows_its_screen(): void
    {
        $admin = $this->manager();
        $display = $this->wallDisplay($admin['headers']);

        foreach (['' => [], 'whosHere' => ['access.presence.view'], 'upcomingEvents' => []] as $layout => $held) {
            $this->setScreen($display['id'], $layout, $admin['headers'])->assertStatus(200);
            $current = $this->current($display['key'])->assertStatus(200);
            $this->assertSame([$held, $layout, 'wallDisplay'], [$current->json('permissionsHeld'), $current->json('hardware.screen.layout'), $current->json('hardware.type')], "On the screen '{$layout}'.");
        }
    }

    public function test_on_every_screen_it_reads_the_calendar_as_a_visitor_does(): void
    {
        $admin = $this->manager();
        $display = $this->wallDisplay($admin['headers']);
        $ground = $this->app->make(SetUpForEvents::class);
        $events = $this->app->make(EventFixture::class);
        $area = $ground->area();
        $category = $ground->category();
        $start = CarbonImmutable::now()->utc()->startOfDay()->addDays(3)->setTime(18, 0)->toDateTimeImmutable();
        $forMembers = $events->membersClass($area, $category, $ground->membersCourse($events->money(1000)), $start);
        $query = '/api/v1/events?from='.CarbonImmutable::now()->utc()->format('Y-m-d').'&until='.CarbonImmutable::now()->utc()->addDays(14)->format('Y-m-d');
        $visitor = $this->calendar($query, []);
        $this->assertContains($forMembers->public_id, array_column($visitor, 'id'), 'A visitor sees an event for members in its short form.');

        foreach (['', 'whosHere', 'upcomingEvents'] as $layout) {
            $this->setScreen($display['id'], $layout, $admin['headers'])->assertStatus(200);
            $this->assertSame($visitor, $this->calendar($query, $this->withKey($display['key'])), "On the screen '{$layout}' it reads what a visitor reads.");
        }
    }

    public function test_set_screen_takes_each_of_its_layouts_or_none_and_refuses_another_name_and_any_words(): void
    {
        $admin = $this->manager();
        $display = $this->wallDisplay($admin['headers']);

        foreach (['whosHere', 'upcomingEvents', ''] as $layout) {
            $this->setScreen($display['id'], $layout, $admin['headers'])->assertStatus(200)->assertJsonPath('screen.layout', $layout);
        }
        $this->setScreen($display['id'], 'whosHere', $admin['headers'])->assertStatus(200);
        $this->setScreen($display['id'], 'welcome', $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields.layout', 'Choose one of this type\'s screens.');
        $this->setScreen($display['id'], 'whosHere', $admin['headers'], ['heading' => 'Welcome'])->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields.values', 'This screen takes no words.');
        $this->assertSame('whosHere', $this->current($display['key'])->json('hardware.screen.layout'), 'A refusal changes nothing.');

        $reader = $this->reader($admin['headers']);
        $this->setScreen($reader['id'], 'upcomingEvents', $admin['headers'], ['heading' => 'Welcome'])->assertStatus(200)->assertJsonPath('screen.values.heading', 'Welcome');
        $this->setScreen($reader['id'], 'welcome', $admin['headers'], ['heading' => 'Welcome'])->assertStatus(200)->assertJsonPath('screen.layout', 'welcome');
        $this->assertSame([Permission::AccessAccessCheck, Permission::AccessToolSessionEnd->value], $this->current($reader['key'])->json('permissionsHeld'), 'A reader holds its own shape whatever its screen names.');
    }

    /**
     * A wall display added and set up through the operations, with no screen set: its id and its key.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @return array{id: string, key: string}
     */
    private function wallDisplay(array $as): array
    {
        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Wall display '.$this->ids->next()->value, 'type' => 'wallDisplay'], $as)->assertStatus(201);
        $key = $this->keyFor((string) $added->json('id'));

        return ['id' => (string) $added->json('id'), 'key' => $key];
    }

    /**
     * Set a piece's screen.
     *
     * @param  string  $id  The piece's id.
     * @param  string  $layout  The layout; empty for none.
     * @param  array<string, string>  $as  The admin's headers.
     * @param  array<string, string>  $values  The words; none where none are given.
     * @return TestResponse<Response>
     */
    private function setScreen(string $id, string $layout, array $as, array $values = []): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$id.'/screen', ['layout' => $layout, 'values' => $values === [] ? new \stdClass : $values], $as);
    }

    /**
     * Every event of the calendar in a span, read page by page to its end: other tests of the same run leave
     * events of their own in the span, so the first page alone need not hold this test's.
     *
     * @param  string  $query  The calendar's path with its span.
     * @param  array<string, string>  $headers  Who calls; none for a visitor.
     * @return list<mixed>
     */
    private function calendar(string $query, array $headers): array
    {
        $items = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $query.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            $items = [...$items, ...array_values((array) $page->json('items'))];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $items;
    }

    /**
     * Read who is in the building.
     *
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function roster(array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/presences', headers: $headers);
    }

    /**
     * A refusal's status and its error.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @return array{0: int, 1: mixed}
     */
    private function refusalOf(TestResponse $response): array
    {
        return [$response->status(), $response->json('error')];
    }
}
