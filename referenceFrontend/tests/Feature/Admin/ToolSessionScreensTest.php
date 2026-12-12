<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Places\ToolSessions;
use App\Services\Admin\Reauthentications;
use Carbon\CarbonImmutable;
use Tests\Feature\Admin\PlaceScreensTest as P;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The screens of a tool's sessions (docs/design.md ACC-9, ACC-13), with the client faked: the tool's form
 * with its Session and Time limit, sent as the operation takes them, and an area's form without them;
 * the tool's Facts with In use or Free and how its sessions run; its Sessions card, its pages, its wait
 * for the person to confirm it is them, and the card for a person who may not read the access record;
 * and the hardware's "In use until".
 */
final class ToolSessionScreensTest extends AdminScreenTestCase
{
    private const string TOOL = '/api/v1/tools/laserxxxxxxxxxxxxxxxxx';

    private const string PAGE = 'http://localhost/admin/tools/laserxxxxxxxxxxxxxxxxx';

    private const string SESSIONS = '/api/v1/toolSessions';

    public function test_a_new_tools_form_starts_at_on_and_off_and_four_hours_and_sends_both_as_the_operation_takes_them(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([]));

        $form = $this->get('/admin/tools/new');

        $form->assertSeeInOrder(['Area', 'Session', 'value="onAndOff" checked', 'On and off', 'value="onOnly"', 'On only', 'Time limit', 'value="240"', 'minutes',
            'On and off: the member scans off or presses Done. On only: it switches off by itself; scanning again starts the time over.'], false);
        $this->api->respond('POST', '/api/v1/tools', 201, P::tool('laser', 'Laser engraver'));
        $this->post('/admin/tools', ['name' => 'Laser engraver', 'areaId' => '', 'sessionMode' => 'onOnly', 'sessionMinutes' => '30', 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::PAGE);
        $this->assertSame(['name' => 'Laser engraver', 'areaId' => null, 'sessionMode' => 'onOnly', 'sessionSeconds' => 1800], $this->api->callsTo('POST', '/api/v1/tools')[0]['body']);
    }

    public function test_an_edited_tools_form_starts_at_what_it_holds_and_sends_both(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.view']);
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->respond('GET', self::TOOL, 200, ['sessionMode' => 'onOnly', 'sessionSeconds' => 5400] + P::tool('laser', 'Laser engraver'));

        $form = $this->get(self::PAGE);

        $form->assertSee('value="onOnly" checked', false)->assertDontSee('value="onAndOff" checked', false)->assertSee('value="90"', false);
        $this->api->respond('PATCH', self::TOOL, 200, P::tool('laser', 'Laser engraver'));
        $this->patch('/admin/tools/'.A::id('laser'), ['name' => 'Laser engraver', 'areaId' => '', 'sessionMode' => 'onAndOff', 'sessionMinutes' => '240', 'etag' => '"rd36b7b3110816836da70cca8c8386b79"'])->assertRedirect('/admin/tools/'.A::id('laser'));
        $this->assertSame(['name' => 'Laser engraver', 'areaId' => null, 'sessionMode' => 'onAndOff', 'sessionSeconds' => 14400], $this->api->callsTo('PATCH', self::TOOL)[0]['body']);
    }

    public function test_a_refused_time_limit_is_drawn_beside_its_field_in_the_servers_words(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit']);
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->respond('POST', '/api/v1/tools', 400, A::refusal('invalidArgument', 'Check the time limit.', ['sessionSeconds' => 'A session runs from 1 minute to 24 hours.']));

        $response = $this->from('/admin/tools/new')->post('/admin/tools', ['name' => 'Laser engraver', 'areaId' => '', 'sessionMode' => 'onOnly', 'sessionMinutes' => '2000', 'idempotencyKey' => str_repeat('b', 32)]);

        $response->assertRedirect('/admin/tools/new');
        $form = $this->get('/admin/tools/new');
        $form->assertSee('Check the time limit.')->assertSee('id="placeSessionMinutes-error">A session runs from 1 minute to 24 hours.</div>', false)->assertSee('value="2000"', false);
        $this->assertMatchesRegularExpression('/<input[^>]*class="[^"]*is-invalid[^"]*"[^>]*id="placeSessionMinutes"/', (string) $form->getContent());
    }

    public function test_an_areas_form_has_no_session(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit']);
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([]));

        $this->get('/admin/areas/new')->assertOk()->assertDontSee('Time limit')->assertDontSee('name="sessionMode"', false);
    }

    public function test_a_tools_page_says_in_use_or_free_and_draws_how_its_sessions_run_as_its_fields(): void
    {
        $this->signInHolding(['access.tool.view']);
        $this->api->respond('GET', self::TOOL, 200, ['inUse' => true] + P::tool('laser', 'Laser engraver'));
        $this->api->respond('GET', self::TOOL, 200, ['sessionMode' => 'onOnly', 'sessionSeconds' => 1800] + P::tool('laser', 'Laser engraver'));

        $this->get(self::PAGE)->assertSeeInOrder(['Status', 'In service', 'In use', 'Session', 'value="onAndOff" checked', 'Time limit', 'value="240"'], false);
        $this->get(self::PAGE)->assertSeeInOrder(['Status', 'In service', 'Free', 'Session', 'value="onOnly" checked', 'Time limit', 'value="30"'], false);
    }

    public function test_the_sessions_card_lists_each_ending_and_an_open_session_and_older_redraws_it(): void
    {
        $this->signInHolding(['access.tool.view', 'access.accessRecord.view', 'access.toolSession.view']);
        $this->api->fallback('GET', self::TOOL, 200, ['hardware' => []] + P::tool('laser', 'Laser engraver'));
        $this->api->respond('GET', self::SESSIONS, 200, A::list([
            self::toolSession('open', true, null, false, 125, 'Pat Member'),
            self::toolSession('done', false, 'done', true, 4320),
            self::toolSession('off', false, 'scannedOff', true, 1800),
            self::toolSession('upHeard', false, 'timeUp', true, 3600),
            self::toolSession('upLost', false, 'timeUp', false, 3600),
            self::toolSession('idle', false, 'idle', true, 40),
            self::toolSession('stopped', false, 'stopped', true, 600, null),
        ], 'NextCursorNextCursor01'));
        $this->api->respond('GET', self::SESSIONS, 200, A::list([self::toolSession('older', false, 'done', true, 60)]));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ToolSessions::PART);

        $this->assertSame(['toolId' => A::id('laser'), 'limit' => '20', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::SESSIONS)[0]['query']);
        $this->assertSame(7, substr_count($card, 'data-testid="placeSession"'));
        foreach (['Person', 'Started', 'Ended', 'Length', 'How it ended', 'Pat Member', 'In use', '2 min',
            '1 h 12 min', 'Done', '30 min', 'Scanned off', '1 h', 'Time up', 'Time up (not reported)', 'Under 1 min', 'Idle', '10 min', 'Stopped'] as $words) {
            $this->assertStringContainsString($words, $card);
        }
        $this->assertMatchesRegularExpression('#data-testid="placeSessionPerson"[^>]*>—</td>#', $card, 'A person the server gave as null is not shown.');
        $older = self::PAGE.'?'.ToolSessions::CURSOR.'=NextCursorNextCursor01';
        $this->assertStringContainsString('href="'.url($older).'" rel="next" data-testid="nextPage" data-mh-target="'.ToolSessions::PART.'">Next page</a>', $card);

        $next = InPlace::part((string) $this->get($older, InPlace::read(ToolSessions::PART))->assertOk()->getContent(), ToolSessions::PART);
        $this->assertSame(['toolId' => A::id('laser'), 'cursor' => 'NextCursorNextCursor01', 'limit' => '20', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::SESSIONS)[1]['query']);
        $this->assertStringContainsString('data-id="'.A::id('older').'"', $next);
        $this->assertStringNotContainsString('rel="next"', $next);
    }

    public function test_the_sessions_card_with_no_rows_says_nobody_has_used_the_tool(): void
    {
        $this->signInHolding(['access.tool.view', 'access.accessRecord.view', 'access.toolSession.view']);
        $this->api->respond('GET', self::TOOL, 200, P::tool('laser', 'Laser engraver'));
        $this->api->respond('GET', self::SESSIONS, 200, A::list([]));

        $this->assertStringContainsString('Nobody has used this tool yet.', InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ToolSessions::PART));
    }

    public function test_the_sessions_card_waits_for_the_person_to_confirm_it_is_them_and_asks_only_when_they_press(): void
    {
        $this->signInHolding(['access.tool.view', 'access.accessRecord.view', 'access.toolSession.view']);
        $this->api->fallback('GET', self::TOOL, 200, P::tool('laser', 'Laser engraver'));
        $this->api->respond('GET', self::SESSIONS, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('GET', self::SESSIONS, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ToolSessions::PART);

        $this->assertStringContainsString('Sessions are shown once you confirm it is you.', $card);
        $this->assertMatchesRegularExpression('#href="'.preg_quote(self::PAGE.'?'.ToolSessions::SHOW.'=1#placeSessions', '#').'" data-mh-page(="")? data-testid="placeSessionsConfirm">Confirm it\'s you</a>#', $card);
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'Opening the page asks no dialog.');

        $this->get(self::PAGE.'?'.ToolSessions::SHOW.'=1')->assertOk()->assertSee('data-testid="confirmDialog"', false);
        $begun = $this->api->callsTo('POST', '/api/v1/frontendReauthentications');
        $this->assertCount(1, $begun);
        $this->assertSame(['operationId' => ToolSessions::OPERATION, 'pathParameters' => []], $begun[0]['body']);
        $this->assertIsArray(session(Reauthentications::DIALOG_KEY));
    }

    public function test_the_sessions_card_for_a_person_who_may_not_read_the_access_record_says_so_and_reads_nothing(): void
    {
        $this->signInHolding(['access.tool.view']);
        $this->api->respond('GET', self::TOOL, 200, P::tool('laser', 'Laser engraver'));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ToolSessions::PART);

        $this->assertStringContainsString('Sessions', $card);
        $this->assertStringContainsString("You can't see who used this tool.", $card);
        $this->assertStringNotContainsString('data-testid="placeSession"', $card);
        $this->assertSame([], $this->api->callsTo('GET', self::SESSIONS), 'Nothing is read.');
    }

    public function test_a_piece_holding_a_session_says_in_use_until_its_end_on_the_tools_page_and_the_hardware_page(): void
    {
        $zone = 'America/Chicago';
        $endsAt = CarbonImmutable::now('UTC')->addHour()->startOfMinute();
        $until = 'In use until '.$endsAt->setTimezone($zone)->format('g:i A');
        $piece = ['session' => ['id' => A::id('open'), 'etag' => '"r0a1b2c3d4e5f60718293a4b5c6d7e8f9"', 'startedAt' => P::moment(), 'endsAt' => $endsAt->format('Y-m-d\TH:i:s\Z')]] + self::piece('front', 'Laser reader');
        $this->signInHolding(['access.tool.view', 'access.hardware.view', 'access.hardwareRelease.view'], $zone);
        $this->api->respond('GET', self::TOOL, 200, ['hardware' => [$piece, self::piece('spare', 'Spare reader')]] + P::tool('laser', 'Laser engraver'));
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([$piece, self::piece('spare', 'Spare reader')]));
        $this->api->respond('GET', '/api/v1/hardwareReleases', 200, A::list([]));

        $tool = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $list = (string) $this->get('/admin/hardware')->assertOk()->getContent();

        foreach ([$tool, $list] as $html) {
            $this->assertSame(1, substr_count($html, 'data-testid="hardwareSession">'.$until.'</div>'), 'Only the piece holding a session says so.');
            $this->assertLessThan(strpos($html, $until), strpos($html, 'Online'), 'It stands after the status.');
        }
    }

    /**
     * A tool session at the laser cutter as the API answers it, started an hour ago.
     *
     * @param  string  $word  The word its id is made from.
     * @param  bool  $open  Whether it is open.
     * @param  ?string  $reason  Why it ended; null while open.
     * @param  bool  $reported  Whether its end was heard.
     * @param  int  $seconds  How long it ran.
     * @param  ?string  $person  The person's name; null where the caller may not see it.
     * @return array<string, mixed>
     */
    private static function toolSession(string $word, bool $open, ?string $reason, bool $reported, int $seconds, ?string $person = 'Sample Member'): array
    {
        $started = CarbonImmutable::now('UTC')->subHour()->startOfMinute();

        return [
            'id' => A::id($word), 'etag' => '"r5d41402abc4b2a76b9719d911017c592"',
            'tool' => ['id' => A::id('laser'), 'etag' => '"rcbb6527118201ee9c502da65cfe2f546"', 'name' => 'Laser engraver'],
            'person' => $person === null ? null : A::personSummary('member', $person),
            'hardware' => null, 'mode' => 'onAndOff',
            'startedAt' => $started->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $started->addHours(4)->format('Y-m-d\TH:i:s\Z'),
            'endedAt' => $open ? null : $started->addSeconds($seconds)->format('Y-m-d\TH:i:s\Z'),
            'endReason' => $reason, 'endReported' => $reported, 'open' => $open, 'seconds' => $seconds,
        ];
    }

    /**
     * A reader as the API answers it, online and located at the laser cutter, holding no session.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function piece(string $word, string $name): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"rd36b7b3110816836da70cca8c8386b79"', 'name' => $name, 'createdAt' => P::moment(), 'type' => 'reader', 'credentialTypes' => ['badge'],
            'location' => ['type' => 'tool', 'id' => A::id('laser'), 'etag' => '"rcbb6527118201ee9c502da65cfe2f546"', 'name' => 'Laser engraver'], 'area' => null, 'inService' => true, 'outOfServiceReason' => null,
            'state' => 'online', 'lastSeenAt' => null, 'software' => null, 'release' => null, 'releaseNotTaken' => null, 'faults' => [], 'showing' => null, 'faultsReportedAt' => null,
            'screen' => ['layout' => '', 'values' => new \stdClass, 'url' => null], 'pointedAt' => null, 'session' => null, 'unlockedUntil' => null, 'unlock' => null, 'unlockedFor' => null, 'cannotUnlockReason' => null, 'settings' => new \stdClass, 'webhookSubscription' => null, 'key' => null, 'addedBy' => null,
        ];
    }
}
