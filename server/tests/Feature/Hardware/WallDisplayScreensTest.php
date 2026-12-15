<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Sessions\SetUpForSessions;

/**
 * A wall display's screen and what its key holds (docs/design.md HW-9, HW-14, SEC-67, EVT-2), with the
 * clock stopped: its key reads who is in the building only while its screen is `whosHere`, and on
 * `upcomingSessions`, on no screen and once its screen is changed away it is refused exactly as a key
 * without the permission is, at the very next call; on every screen it reads the calendar as a visitor
 * does; what its key says it holds follows its screen, Sign an agreement giving it the making of a signature
 * request and a web page nothing; setHardwareScreen takes each of its layouts, a web page address or none,
 * refuses another name, any words, and an address that is not a whole https one, while a reader keeps any name
 * and words as before and takes no address.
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
        $maker = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));
        $without = $this->makeKey($maker['headers'], ['access.access.check', 'access.toolSession.end']);
        $refused = $this->roster($this->withKey($without['key']))->assertStatus(403);

        $this->roster($this->withKey($display['key']))->assertStatus(403);
        $this->assertSame($refused->json('error'), $this->roster($this->withKey($display['key']))->json('error'), 'With no screen it is refused as a key without the permission is.');
        $this->setScreen($display['id'], 'whosHere', $admin['headers'])->assertStatus(200);
        $this->roster($this->withKey($display['key']))->assertStatus(200);
        $this->setScreen($display['id'], 'upcomingSessions', $admin['headers'])->assertStatus(200);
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

        foreach ([
            'none' => ['', null, []],
            'whosHere' => ['whosHere', null, ['access.presence.view']],
            'upcomingSessions' => ['upcomingSessions', null, []],
            'signAgreement' => ['signAgreement', null, ['events.signatureRequest.create']],
            'a web page' => ['', 'https://example.org/news', []],
        ] as $case => [$layout, $url, $held]) {
            $this->setScreen($display['id'], $layout, $admin['headers'], url: $url)->assertStatus(200);
            $current = $this->current($display['key'])->assertStatus(200);
            $this->assertSame([$held, $layout, $url, 'wallDisplay'], [$current->json('grantedPermissions'), $current->json('hardware.screen.layout'), $current->json('hardware.screen.url'), $current->json('hardware.type')], "On the screen {$case}.");
        }
        $catalogues = (array) json_decode((string) file_get_contents(base_path('../api/openapi.json')), true)['x-catalogues'];
        $this->assertSame(['events.signatureRequest.create'], $catalogues['hardwareLayouts']['signAgreement']['permissions'] ?? null, 'The catalogue lists the layout with its permission.');
        $this->assertContains('signAgreement', $catalogues['hardwareTypes']['wallDisplay']['layouts'] ?? []);
    }

    public function test_a_web_page_is_kept_with_no_layout_and_cleared_by_none(): void
    {
        $admin = $this->manager();
        $display = $this->wallDisplay($admin['headers']);
        $this->setScreen($display['id'], 'whosHere', $admin['headers'])->assertStatus(200);

        $this->setScreen($display['id'], '', $admin['headers'], url: 'https://example.org/news?day=1')->assertStatus(200)
            ->assertJsonPath('screen', ['layout' => '', 'values' => [], 'url' => 'https://example.org/news?day=1']);
        $this->assertSame(['layout' => '', 'values' => [], 'url' => 'https://example.org/news?day=1'], self::withoutTags($this->callOperation('GET', '/api/v1/hardware/'.$display['id'], headers: $admin['headers'])->json('screen')));
        $this->setScreen($display['id'], 'whosHere', $admin['headers'])->assertStatus(200)->assertJsonPath('screen.url', null)->assertJsonPath('screen.layout', 'whosHere');
        $this->setScreen($display['id'], '', $admin['headers'])->assertStatus(200)->assertJsonPath('screen', ['layout' => '', 'values' => [], 'url' => null]);
    }

    public function test_a_web_page_address_is_refused_naming_the_field_where_it_is_not_one_and_a_refusal_changes_nothing(): void
    {
        $admin = $this->manager();
        $display = $this->wallDisplay($admin['headers']);
        $this->setScreen($display['id'], '', $admin['headers'], url: 'https://example.org/')->assertStatus(200);

        foreach ([
            'with a layout' => ['whosHere', 'https://example.org/news', 'Choose a screen or give a web page address, not both.'],
            'plain http' => ['', 'http://example.org/news', 'A web page address begins with https://.'],
            'another scheme' => ['', 'javascript:alert(1)', 'A web page address begins with https://.'],
            'no host' => ['', 'https:///news', 'A web page address is a whole address, such as https://example.org/news.'],
            'not absolute' => ['', '/hardware', 'A web page address is a whole address, such as https://example.org/news.'],
            'a user and password' => ['', 'https://someone:secret@example.org/', 'A web page address carries no user name or password.'],
            'a control character' => ['', "https://example.org/\u{7}", 'A web page address is one line, with no control character.'],
            '2,049 characters' => ['', 'https://example.org/'.str_repeat('a', 2049 - 20), null],
        ] as $case => [$layout, $url, $words]) {
            $refused = $this->setScreen($display['id'], $layout, $admin['headers'], url: $url)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertNotNull($refused->json('error.fields.url'), "The address {$case} is refused naming the field.");
            if ($words !== null) {
                $this->assertSame($words, $refused->json('error.fields.url'), "The address {$case}.");
            }
        }
        $this->setScreen($display['id'], '', $admin['headers'], url: 'https://example.org/'.str_repeat('a', 2048 - 20))->assertStatus(200);
        $reader = $this->reader($admin['headers']);
        $this->setScreen($reader['id'], '', $admin['headers'], url: 'https://example.org/')->assertStatus(400)->assertJsonPath('error.fields.url', 'This type of hardware shows no web page.');
    }

    public function test_on_every_screen_it_reads_the_calendar_as_a_visitor_does(): void
    {
        $admin = $this->manager();
        $display = $this->wallDisplay($admin['headers']);
        $ground = $this->app->make(SetUpForSessions::class);
        $sessions = $this->app->make(SessionFixture::class);
        $area = $ground->area();
        $category = $ground->category();
        $start = CarbonImmutable::now()->utc()->startOfDay()->addDays(3)->setTime(18, 0)->toDateTimeImmutable();
        $forMembers = $sessions->membersClass($area, $category, $ground->membersProgram($sessions->money(1000)), $start);
        $query = '/api/v1/sessions?from='.CarbonImmutable::now()->utc()->format('Y-m-d').'&until='.CarbonImmutable::now()->utc()->addDays(14)->format('Y-m-d');
        $visitor = $this->calendar($query, []);
        $this->assertContains($forMembers->public_id, array_column($visitor, 'id'), 'A visitor sees an event for members in its short form.');

        foreach (['', 'whosHere', 'upcomingSessions'] as $layout) {
            $this->setScreen($display['id'], $layout, $admin['headers'])->assertStatus(200);
            $this->assertSame($visitor, $this->calendar($query, $this->withKey($display['key'])), "On the screen '{$layout}' it reads what a visitor reads.");
        }
    }

    public function test_set_screen_takes_each_of_its_layouts_or_none_and_refuses_another_name_and_any_words(): void
    {
        $admin = $this->manager();
        $display = $this->wallDisplay($admin['headers']);

        foreach (['whosHere', 'upcomingSessions', 'signAgreement', ''] as $layout) {
            $this->setScreen($display['id'], $layout, $admin['headers'])->assertStatus(200)->assertJsonPath('screen.layout', $layout);
        }
        $this->setScreen($display['id'], 'whosHere', $admin['headers'])->assertStatus(200);
        $this->setScreen($display['id'], 'welcome', $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.layout', 'Choose one of this type\'s screens.');
        $this->setScreen($display['id'], 'whosHere', $admin['headers'], ['heading' => 'Welcome'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.values', 'This screen takes no words.');
        $this->assertSame('whosHere', $this->current($display['key'])->json('hardware.screen.layout'), 'A refusal changes nothing.');

        $reader = $this->reader($admin['headers']);
        $this->setScreen($reader['id'], 'upcomingSessions', $admin['headers'], ['heading' => 'Welcome'])->assertStatus(200)->assertJsonPath('screen.values.heading', 'Welcome');
        $this->setScreen($reader['id'], 'welcome', $admin['headers'], ['heading' => 'Welcome'])->assertStatus(200)->assertJsonPath('screen.layout', 'welcome');
        $this->assertSame([Permission::AccessAccessCheck->value, Permission::AccessToolSessionEnd->value], $this->current($reader['key'])->json('grantedPermissions'), 'A reader holds its own shape whatever its screen names.');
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
     * @param  ?string  $url  The web page; left out where null.
     * @return TestResponse<Response>
     */
    private function setScreen(string $id, string $layout, array $as, array $values = [], ?string $url = null): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$id.'/screen', ['layout' => $layout, 'values' => $values === [] ? new \stdClass : $values, ...($url === null ? [] : ['url' => $url])], $as);
    }

    /**
     * Every session of the calendar in a span, read page by page to its end: other tests of the same run leave
     * sessions of their own in the span, so the first page alone need not hold this test's.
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
