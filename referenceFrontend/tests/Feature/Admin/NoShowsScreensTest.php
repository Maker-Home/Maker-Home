<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\NoShows\NoShowHistory;
use App\Http\Controllers\Admin\NoShows\ShowBlock;
use App\Http\Middleware\RespondToModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Kit\NoPermission;
use App\Support\SignIn\TokenGrant;
use Dom\HTMLDocument;
use Tests\Feature\Admin\Sessions\SessionsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * The admin's pages of no-shows (docs/design.md EVT-21, QUE-3), with the client faked: the list of blocks
 * with rows and empty, its Status filter and its built-in views; a block's page in each status, with
 * Approve, Decline and End block as the calls they send and a refusal kept on the page; the person's
 * history of no-shows on a block's page, each row's count and what became of it, the block's own row
 * marked, its pager and a refusal of it; Excuse and Clear excuse offered by a row's own state, from a
 * block's page and a person's, each coming back where it was sent from; the No-shows card of a person's
 * page with and without the permission to read blocks, and with a warning alone; the task and where it leads;
 * an admin's registering of a blocked person refused in the server's words; and each control drawn
 * disabled for a person without its permission, the menu's entry among them.
 */
final class NoShowsScreensTest extends SessionsScreenTestCase
{
    /** The block the tests open. */
    private const string BLOCK = 'BlockBlo';

    /** An older block of the same person. */
    private const string OLDER = 'Blocck02';

    /** An appeal of the no-show. */
    private const string APPEAL_ID = 'AppealAp';

    /** The no-show that called for the block. */
    private const string NO_SHOW = 'Registra';

    /** The no-show that called for the older block. */
    private const string OLDER_NO_SHOW = 'Regira02';

    /** The person blocked. */
    private const string PERSON = 'PersPe01';

    /** The page of the block. */
    private const string PAGE = '/admin/no-shows/'.self::BLOCK;

    /** The block at the API. */
    private const string API_BLOCK = '/api/v1/registrationBlocks/'.self::BLOCK;

    /** The person's no-shows at the API. */
    private const string API_NO_SHOWS = '/api/v1/people/'.self::PERSON.'/noShows';

    /** Every permission the pages ask for. */
    private const array EVERY = [PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView, PermissionKey::EventsRegistrationClearNoShowExcuse, PermissionKey::EventsRegistrationExcuseNoShow, PermissionKey::EventsNoShowAppealDecline, PermissionKey::EventsRegistrationBlockApprove, PermissionKey::EventsRegistrationBlockDecline, PermissionKey::EventsRegistrationBlockEnd];

    /**
     * A block as the API answers it: by default one that waits, for two no-shows, 30 days.
     *
     * @param  string  $status  Its status.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function block(string $status = 'pending', array $fields = []): array
    {
        return [
            'id' => self::BLOCK,
            'etag' => '"r69b70e9f7f1b14f647b5510cc5fe7bcb"', 'person' => ['id' => self::PERSON, 'etag' => '"ra2942302386a3451650e3b47cfea6922"', 'name' => 'Sample Blocked'], 'status' => $status,
            'registration' => ['id' => self::NO_SHOW, 'etag' => '"rbce1a29829fc58c9e8e51db1bcd42d90"', 'session' => ['id' => self::EVENT, 'etag' => '"rc692736140cbc9d293c8efd829269f8e"', 'name' => 'Laser basics'], 'endsOn' => self::day('-3 days')],
            'noShowCount' => 2, 'days' => 30, 'startsAt' => null, 'endsAt' => self::at('+30 days'),
            'decidedBy' => null, 'decidedAt' => null, 'declineReason' => null, 'endedBy' => null, 'endReason' => null, ...$fields,
        ];
    }

    /**
     * The older block of the same person: declined.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function older(array $fields = []): array
    {
        return self::block('declined', [
            'id' => self::OLDER, 'registration' => ['id' => self::OLDER_NO_SHOW, 'etag' => '"r14145c22a643ea46a0290b839eb02515"', 'session' => ['id' => self::EVENT, 'etag' => '"rc692736140cbc9d293c8efd829269f8e"', 'name' => 'Welding basics'], 'endsOn' => self::day('-90 days')],
            'startsAt' => null, 'endsAt' => null, 'decidedBy' => A::personSummary('board', 'Sample Board'), 'decidedAt' => self::at('-80 days'), 'declineReason' => 'The class was moved.', ...$fields,
        ]);
    }

    /**
     * A day as the API writes it, some time from today.
     *
     * @param  string  $relative  How far from today, as PHP reads it.
     */
    private static function day(string $relative): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone(self::ZONE)))->modify($relative)->format('Y-m-d');
    }

    /**
     * A moment as a block's page shows it: the day it falls on in the organization's zone.
     *
     * @param  string  $moment  The moment as the API writes it.
     */
    private static function shownDay(string $moment): string
    {
        return (new \DateTimeImmutable($moment))->setTimezone(new \DateTimeZone(self::ZONE))->format('l, F j');
    }

    /**
     * A no-show as the person's history answers it: by default one that counts at step 2 and called for
     * the block the tests open, which waits.
     *
     * @param  string  $registrationId  Its registration.
     * @param  string  $title  Its class's title.
     * @param  string  $endsOn  The day its class ended, as the API writes it.
     * @param  array<string, mixed>  $noShow  Fields of its standing on the ladder in place of the defaults.
     * @param  ?array<string, mixed>  $block  The block it called for; null for none.
     * @param  ?array<string, mixed>  $excuse  Its excuse; null for none.
     * @return array<string, mixed>
     */
    private static function noShow(string $registrationId = self::NO_SHOW, string $title = 'Laser basics', ?string $endsOn = null, array $noShow = [], ?array $block = ['id' => self::BLOCK, 'etag' => '"r69b70e9f7f1b14f647b5510cc5fe7bcb"', 'status' => 'pending'], ?array $excuse = null): array
    {
        return [
            'etag' => '"rb7fe47d67b96c1e6b35b9eebc8bb7524"',
            'registration' => ['id' => $registrationId, 'etag' => '"r933ec5ba96bf9d2f60c456a755f91cfc"', 'session' => ['id' => self::EVENT, 'etag' => '"rc692736140cbc9d293c8efd829269f8e"', 'name' => $title], 'endsOn' => $endsOn ?? self::day('-3 days')],
            'noShow' => ['counts' => true, 'step' => 2, 'acknowledgedAt' => null, 'excusedAt' => null, ...$noShow],
            'noShowExcuse' => $excuse,
            'block' => $block,
        ];
    }

    /**
     * The older no-show of the same person, excused, which called for the older block.
     *
     * @return array<string, mixed>
     */
    private static function excusedNoShow(): array
    {
        return self::noShow(self::OLDER_NO_SHOW, 'Welding basics', self::day('-90 days'), ['counts' => false, 'step' => null, 'excusedAt' => self::at('-80 days')],
            ['id' => self::OLDER, 'etag' => '"r0621a548e7befa3f25aefbfe3a5473fd"', 'status' => 'withdrawn'], ['reason' => 'Their car broke down.', 'excusedBy' => A::personSummary('board', 'Sample Board')]);
    }

    /**
     * Script the block's page: the block, the person's no-shows and the person's blocks.
     *
     * @param  array<string, mixed>  $block  The block.
     * @param  list<array<string, mixed>>  $blocks  The person's blocks; the block and the older one where none are given.
     * @param  ?list<array<string, mixed>>  $noShows  The person's no-shows; the block's and the excused older one where none are given.
     */
    private function scriptBlock(array $block, ?array $blocks = null, ?array $noShows = null): void
    {
        $this->api->respond('GET', self::API_BLOCK, 200, $block);
        $this->api->respond('GET', self::API_NO_SHOWS, 200, A::list($noShows ?? [self::noShow(), self::excusedNoShow()]));
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, A::list($blocks ?? [$block, self::older()]));
    }

    /**
     * Script a person's page, read by one who holds nothing beyond the pages of no-shows.
     *
     * @param  ?list<array<string, mixed>>  $blocks  The person's blocks; null where they are not scripted.
     * @param  list<array<string, mixed>>  $noShows  The person's no-shows.
     */
    private function scriptPerson(?array $blocks, array $noShows = []): void
    {
        $this->api->respond('GET', '/api/v1/people/'.self::PERSON, 200, ['id' => self::PERSON, 'etag' => '"ra2942302386a3451650e3b47cfea6922"', 'displayName' => 'Sample Blocked']);
        if ($blocks !== null) {
            $this->api->respond('GET', self::API_NO_SHOWS, 200, A::list($noShows));
            $this->api->respond('GET', '/api/v1/registrationBlocks', 200, A::list($blocks));
        }
    }

    public function test_the_list_draws_each_block_and_the_menu_offers_it(): void
    {
        $this->holding(...[...self::EVERY, PermissionKey::MembersPersonView]);
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, A::list([
            self::block('active', ['decidedBy' => A::personSummary('board', 'Sample Board'), 'noShowCount' => 3]), self::older(),
        ]));

        $page = $this->get('/admin/no-shows');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'No-shows');
        $page->assertSeeInOrder(['Sample Blocked', 'Laser basics, '.(new \DateTimeImmutable(self::day('-3 days')))->format('l, F j'), '>3<', 'Active', self::shownDay(self::at('+30 days')), 'Sample Board',
            'Welding basics', 'Declined'], false);
        $page->assertSee('href="http://localhost/admin/people/'.self::PERSON.'"', false);
        $page->assertSee('href="http://localhost/admin/no-shows/'.self::BLOCK.'?from=%2Fadmin%2Fno-shows" data-testid="blockLink"', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="blockRow"'));
    }

    public function test_the_list_with_no_block_says_so(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, A::list([]));

        $this->get('/admin/no-shows')->assertOk()->assertSee('data-testid="noBlocks"', false)->assertSeeText('No blocks');
    }

    public function test_the_status_filter_is_asked_of_the_api_and_the_built_in_views_set_it(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, A::list([self::block()]));

        $page = $this->get('/admin/no-shows?status=pending')->assertOk();

        $this->assertSame(['status' => 'pending', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/registrationBlocks')[0]['query']);
        $page->assertSee('href="http://localhost/admin/no-shows?status=pending&amp;view=built-in-waiting"', false)->assertSee('href="http://localhost/admin/no-shows?status=active&amp;view=built-in-active"', false);
        $page->assertSeeInOrder(['Waiting', 'Active'])->assertSee('name="status"', false);
    }

    public function test_a_waiting_block_offers_approve_with_its_day_and_decline(): void
    {
        $this->holding(...self::EVERY);
        $this->scriptBlock(self::block());

        $page = $this->get(self::PAGE);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['No-shows', 'Sample Blocked', 'Approve 30-day block', 'Decline'], false);
        $page->assertSee('data-testid="approveWords">Sample Blocked can\'t register for classes until '.self::shownDay(self::at('+30 days')).'.</p>', false);
        $page->assertSeeInOrder(['Person', 'Sample Blocked', 'No-shows', '2', 'Status', 'Waiting', 'Length', '30 days', 'Until', self::shownDay(self::at('+30 days'))]);
        $page->assertSeeInOrder(['Laser basics', 'Welding basics', 'From', 'Until', 'Status', 'Days', 'Decided by', 'Reason', 'Waiting', 'Declined', 'Sample Board', 'The class was moved.']);
        $page->assertDontSee('data-testid="endBlock"', false);
        $this->assertSame(['personId' => self::PERSON], $this->api->callsTo('GET', '/api/v1/registrationBlocks')[0]['query']);
    }

    public function test_an_active_block_offers_end_block_and_one_decided_offers_nothing(): void
    {
        $this->holding(...self::EVERY);
        $this->scriptBlock(self::block('active'));

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="endBlock"', false)->assertDontSee('data-testid="approveBlock"', false)->assertDontSee('data-testid="declineBlock"', false);

        foreach (['ended', 'declined', 'withdrawn'] as $status) {
            $this->api->forgetResponses();
            $this->holding(...self::EVERY);
            $this->scriptBlock(self::block($status));
            $page = $this->get(self::PAGE)->assertOk();
            foreach (['approveBlock', 'declineBlock', 'endBlock'] as $control) {
                $page->assertDontSee('data-testid="'.$control.'"', false);
            }
        }
    }

    public function test_approve_sends_its_key_and_the_page_says_so(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', self::API_BLOCK.'/approve', 200, self::block('active'));

        $this->from(self::PAGE)->post(self::PAGE.'/approval', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('a', 32), 'registrationBlockId' => self::BLOCK])
            ->assertRedirect('http://localhost'.self::PAGE);

        $this->assertSame(str_repeat('a', 32), $this->api->callsTo('POST', self::API_BLOCK.'/approve')[0]['headers']['Idempotency-Key'] ?? null);
        $this->scriptBlock(self::block('active'));
        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="done"', false);
    }

    public function test_approve_sends_the_tag_of_the_block_as_its_page_read_it_and_a_change_made_since_is_drawn_with_the_block_as_it_stands(): void
    {
        $this->holding(...self::EVERY);
        $drawn = self::block();
        $this->scriptBlock($drawn);
        $this->scriptBlock(self::block('pending', ['etag' => '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"', 'days' => 60]));
        $this->api->respond('POST', self::API_BLOCK.'/approve', 412, self::refused('changedSinceRead', self::CHANGED_SINCE));

        $before = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->from(self::PAGE)->post(self::PAGE.'/approval', ['etag' => $drawn['etag'], 'idempotencyKey' => str_repeat('a', 32), 'registrationBlockId' => self::BLOCK])
            ->assertRedirect('http://localhost'.self::PAGE);
        $after = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $hidden = '<input type="hidden" name="etag" value="'.e($drawn['etag']).'">';
        $this->assertStringContainsString($hidden, $before);
        $this->assertSame($drawn['etag'], $this->api->callsTo('POST', self::API_BLOCK.'/approve')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString(self::CHANGED_SINCE, $after);
        $this->assertStringContainsString($hidden, $after, 'The box keeps the tag it was sent with until the block is opened again.');
        $this->assertStringContainsString('Approve 60-day block', $after, 'The page is drawn from the block as it stands.');
    }

    public function test_decline_sends_the_reason_with_its_key_and_a_refusal_is_kept_on_the_page(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', self::API_BLOCK.'/decline', 200, self::block('declined'));
        $this->api->respond('POST', self::API_BLOCK.'/decline', 409, self::refused('registrationBlockDecided', 'This block was already decided.'));

        $this->post(self::PAGE.'/decline', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('d', 32), 'reason' => 'The class was moved.', 'registrationBlockId' => self::BLOCK])->assertRedirect('http://localhost'.self::PAGE);

        $call = $this->api->callsTo('POST', self::API_BLOCK.'/decline')[0];
        $this->assertSame(['reason' => 'The class was moved.'], $call['body']);
        $this->assertSame(str_repeat('d', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->scriptBlock(self::block('declined'));
        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="done"', false);

        $this->post(self::PAGE.'/decline', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('e', 32), 'reason' => 'Again.', 'registrationBlockId' => self::BLOCK])->assertRedirect('http://localhost'.self::PAGE);
        $this->scriptBlock(self::block('declined'));
        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="noShowRefused"', false)->assertSeeText('This block was already decided.');
    }

    public function test_end_block_sends_the_reason_and_comes_back_to_the_page_it_was_sent_from(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', self::API_BLOCK.'/end', 200, self::block('ended'));
        $this->api->respond('POST', self::API_BLOCK.'/end', 200, self::block('ended'));
        $this->api->respond('POST', self::API_BLOCK.'/end', 409, self::refused('registrationBlockDecided', 'This block has already ended.'));
        $this->scriptPerson([self::block('ended')]);

        $this->put(self::PAGE.'/end', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'reason' => 'Talked it over.', 'registrationBlockId' => self::BLOCK])->assertRedirect('http://localhost'.self::PAGE);
        $this->put(self::PAGE.'/end', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'reason' => 'Talked it over.', 'personId' => self::PERSON])->assertRedirect('http://localhost/admin/people/'.self::PERSON.'#registrations');

        $this->assertSame(['reason' => 'Talked it over.'], $this->api->callsTo('POST', self::API_BLOCK.'/end')[0]['body']);
        $this->get('/admin/people/'.self::PERSON)->assertOk()->assertDontSee('data-testid="done"', false);

        $this->put(self::PAGE.'/end', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'reason' => 'Again.', 'personId' => self::PERSON])->assertRedirect('http://localhost/admin/people/'.self::PERSON.'#registrations');
        $this->get('/admin/people/'.self::PERSON)->assertOk()->assertSee('data-testid="noShowRefused"', false)->assertSeeText('This block has already ended.');
    }

    public function test_a_reason_left_empty_is_refused_on_the_page_and_never_sent(): void
    {
        $this->holding(...self::EVERY);

        $this->put(self::PAGE.'/end', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'reason' => '', 'registrationBlockId' => self::BLOCK])->assertRedirect('http://localhost'.self::PAGE);

        $this->assertSame([], $this->api->callsTo('POST', self::API_BLOCK.'/end'));
        $this->scriptBlock(self::block('active'));
        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="noShowRefused"', false)->assertSeeText('Give the reason.');
    }

    public function test_excuse_sends_the_reason_and_comes_back_to_the_block_or_the_person(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', '/api/v1/registrations/'.self::NO_SHOW.'/excuseNoShow', 200, self::registration());

        $this->put('/admin/no-shows/registrations/'.self::NO_SHOW.'/excuse', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'reason' => 'Their car broke down.', 'registrationBlockId' => self::BLOCK])->assertRedirect('http://localhost'.self::PAGE);
        $this->put('/admin/no-shows/registrations/'.self::NO_SHOW.'/excuse', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'reason' => 'Their car broke down.', 'personId' => self::PERSON])->assertRedirect('http://localhost/admin/people/'.self::PERSON.'#registrations');

        $this->assertSame(['reason' => 'Their car broke down.'], $this->api->callsTo('POST', '/api/v1/registrations/'.self::NO_SHOW.'/excuseNoShow')[0]['body']);
        $this->scriptBlock(self::block('withdrawn', ['noShowCount' => null]), null, [self::noShow(noShow: ['counts' => false, 'step' => null, 'excusedAt' => self::at('-1 hour')], excuse: ['reason' => 'Their car broke down.', 'excusedBy' => null])]);
        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="done"', false)->assertSee('data-testid="clearExcuse"', false)->assertDontSee('data-testid="excuseNoShow"', false);
    }

    public function test_excuse_and_clear_excuse_carry_the_tag_of_the_no_shows_row_and_read_no_registration(): void
    {
        $this->holding(...self::EVERY);
        $this->scriptBlock(self::block('active'), null, [self::noShow(), self::excusedNoShow()]);
        $this->api->respond('POST', '/api/v1/registrations/'.self::NO_SHOW.'/excuseNoShow', 200, self::registration());

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->put('/admin/no-shows/registrations/'.self::NO_SHOW.'/excuse', ['etag' => self::noShow()['etag'], 'reason' => 'Their car broke down.', 'registrationBlockId' => self::BLOCK])->assertRedirect('http://localhost'.self::PAGE);

        $this->assertMatchesRegularExpression('#id="excuse-[^"]*-'.self::NO_SHOW.'".*?<input type="hidden" name="etag" value="'.preg_quote(e(self::noShow()['etag']), '#').'">#s', $html, 'Excuse carries the row\'s own tag, not the registration\'s.');
        $this->assertMatchesRegularExpression('#id="clearExcuse-[^"]*-'.self::OLDER_NO_SHOW.'".*?<input type="hidden" name="etag" value="'.preg_quote(e(self::excusedNoShow()['etag']), '#').'">#s', $html, 'Clear excuse carries the row\'s own tag.');
        $this->assertSame(self::noShow()['etag'], $this->api->callsTo('POST', '/api/v1/registrations/'.self::NO_SHOW.'/excuseNoShow')[0]['headers']['If-Match'] ?? null);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/registrations/'.self::NO_SHOW), 'No registration is read for its tag.');
    }

    public function test_clear_excuse_asks_first_and_comes_back_to_the_block_or_the_person(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', '/api/v1/registrations/'.self::NO_SHOW.'/clearNoShowExcuse', 200, self::registration());
        $this->scriptBlock(self::block());

        $this->get(self::PAGE)->assertOk()->assertSee('Clear the excuse?');
        $this->delete('/admin/no-shows/registrations/'.self::NO_SHOW.'/excuse', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'registrationBlockId' => self::BLOCK])->assertRedirect('http://localhost'.self::PAGE);
        $this->delete('/admin/no-shows/registrations/'.self::NO_SHOW.'/excuse', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'personId' => self::PERSON])->assertRedirect('http://localhost/admin/people/'.self::PERSON.'#registrations');

        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/registrations/'.self::NO_SHOW.'/clearNoShowExcuse'));
        $this->api->forgetResponses();
        $this->holding(...self::EVERY);
        $this->scriptPerson([self::block()], [self::noShow()]);
        $this->get('/admin/people/'.self::PERSON)->assertOk()->assertDontSee('data-testid="done"', false)->assertSee('data-testid="excuseNoShow"', false);
    }

    public function test_the_block_page_draws_each_no_show_with_its_count_and_what_became_of_it(): void
    {
        $this->holding(...self::EVERY);
        $acknowledged = self::at('-20 days');
        $this->scriptBlock(self::block(), null, [
            self::noShow(noShow: ['step' => 3]),
            self::noShow('Regira03', 'Drill basics', self::day('-10 days'), [], ['id' => self::OLDER, 'etag' => '"r0621a548e7befa3f25aefbfe3a5473fd"', 'status' => 'declined']),
            self::noShow('Regira04', 'Lathe basics', self::day('-30 days'), ['step' => 1, 'acknowledgedAt' => $acknowledged], null),
            self::noShow('Regira05', 'Router basics', self::day('-60 days'), ['step' => 1], null),
            self::excusedNoShow(),
        ]);

        $page = $this->get(self::PAGE)->assertOk();
        $html = (string) $page->getContent();

        $page->assertSeeInOrder(['Class', 'Day', 'Counts', 'What became of it',
            'Laser basics', 'This block', 'No-show 3', 'Waiting',
            'Drill basics', 'No-show 2', 'Declined',
            'Lathe basics', 'No-show 1', 'Warning acknowledged', self::shownDay($acknowledged),
            'Router basics', 'No-show 1', 'Warning',
            'Welding basics', (new \DateTimeImmutable(self::day('-90 days')))->format('l, F j'), 'Does not count', 'Excused', 'By Sample Board on '.self::shownDay(self::at('-80 days')), 'Their car broke down.']);
        $this->assertSame(1, substr_count($html, 'data-testid="noShowRow" class="table-active" aria-current="true"'));
        $page->assertSee('href="http://localhost/admin/no-shows/'.self::OLDER.'" data-testid="noShowBlock">Declined</a>', false);
        $this->assertSame(1, substr_count($html, 'data-testid="noShowBlock"'), 'The block\'s own row names its status without a link.');
        $this->assertSame(4, substr_count($html, '<details class="mh-confirm-action" id="excuse-block-'));
        $this->assertSame(1, substr_count($html, '<details class="mh-confirm-action" id="clearExcuse-block-'.self::OLDER_NO_SHOW.'"'));
        $this->assertSame(['returnTotalSize' => 'true'], $this->api->callsTo('GET', self::API_NO_SHOWS)[0]['query']);
    }

    public function test_the_no_shows_are_paged_with_the_kits_pager(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', self::API_BLOCK, 200, self::block());
        $this->api->respond('GET', self::API_NO_SHOWS, 200, A::list([self::noShow()], 'NextNoShows'));
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, A::list([self::block()]));

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="cursorPages"', false)
            ->assertSee('href="http://localhost'.self::PAGE.'?noShowsCursor=NextNoShows" rel="next"', false);

        $this->scriptBlock(self::block());
        $this->api->respondTo('GET', self::API_NO_SHOWS, ['cursor' => 'NextNoShows', 'returnTotalSize' => 'true'], 200, ['previousCursor' => 'PreviousNoShows'] + A::list([self::excusedNoShow()]));
        $this->get(self::PAGE.'?noShowsCursor=NextNoShows')->assertOk()->assertSee('href="http://localhost'.self::PAGE.'" data-mh-target="noShowHistory">First page</a>', false);
        $this->assertSame(['cursor' => 'NextNoShows', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::API_NO_SHOWS)[1]['query']);
    }

    public function test_a_refused_read_of_the_no_shows_is_shown_in_the_tables_place(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', self::API_BLOCK, 200, self::block());
        $this->api->respond('GET', self::API_NO_SHOWS, 503, self::refused('unavailable', 'The history can\'t be read now. Try again in a minute.'));
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, A::list([self::block()]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['Length', '30 days', 'No-shows', 'can&#039;t be read now. Try again in a minute.', 'Blocks', 'Waiting'], false);
        $page->assertSee('data-testid="approveBlock"', false)->assertDontSee('data-testid="noShowRow"', false);
    }

    public function test_the_persons_card_draws_a_warning_with_no_block(): void
    {
        $this->holding(...self::EVERY);
        $this->scriptPerson([], [self::noShow(noShow: ['step' => 1], block: null)]);

        $page = $this->get('/admin/people/'.self::PERSON)->assertOk();

        $page->assertDontSee('data-testid="noNoShows"', false);
        $page->assertSeeInOrder(['data-testid="personNoShows"', 'Laser basics', 'No-show 1', 'Warning', 'data-testid="excuseNoShow"', 'No blocks'], false);
    }

    public function test_the_persons_card_draws_the_two_tables_with_end_block_on_an_active_block(): void
    {
        $this->holding(...self::EVERY);
        $this->scriptPerson([self::block('active'), self::older()], [self::noShow(block: ['id' => self::BLOCK, 'etag' => '"r69b70e9f7f1b14f647b5510cc5fe7bcb"', 'status' => 'active']), self::excusedNoShow()]);

        $page = $this->get('/admin/people/'.self::PERSON)->assertOk();

        $page->assertSee('data-testid="personNoShows"', false);
        $page->assertSeeInOrder(['No-shows', 'Laser basics', 'Excuse', 'Welding basics', 'Blocks', 'Active', 'End block', 'Declined', 'The class was moved.']);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="endBlock"'));
        $this->assertContains('registrationBlocks', explode(',', $this->api->callsTo('GET', '/api/v1/people/'.self::PERSON)[0]['query']['include'] ?? ''), 'The blocks come with the person, as their include.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/registrationBlocks'), 'No list of them is read alone.');
        $page->assertSee('name="personId" value="'.self::PERSON.'"', false);

        $this->api->forgetResponses();
        $this->holding(...self::EVERY);
        $this->scriptPerson([]);
        $this->get('/admin/people/'.self::PERSON)->assertOk()->assertSee('data-testid="noNoShows"', false)->assertSeeText('None');
    }

    public function test_the_persons_page_reads_no_block_without_the_permission_to_read_them(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptPerson(null);

        $this->get('/admin/people/'.self::PERSON)->assertOk()->assertDontSee('data-testid="personNoShows"', false);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/registrationBlocks'));
    }

    public function test_the_task_lists_item_names_a_block_to_approve_and_leads_to_its_page(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/taskLists/noShows/tasks', 200, A::list([
            ['id' => self::OLDER, 'etag' => '"r0621a548e7befa3f25aefbfe3a5473fd"', 'taskListKey' => 'noShows', 'record' => ['type' => 'registrationBlock', 'id' => self::OLDER, 'etag' => '"r0621a548e7befa3f25aefbfe3a5473fd"'], 'person' => null,
                'since' => self::at('-2 days'), 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'accountingPosting' => null, 'violationReview' => null, 'notes' => [], 'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'personEarning' => null, 'sessionListing' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null],
            ['id' => self::BLOCK, 'etag' => '"r69b70e9f7f1b14f647b5510cc5fe7bcb"', 'taskListKey' => 'noShows', 'record' => ['type' => 'registrationBlock', 'id' => self::BLOCK, 'etag' => '"r69b70e9f7f1b14f647b5510cc5fe7bcb"'], 'person' => ['id' => self::PERSON, 'etag' => '"ra2942302386a3451650e3b47cfea6922"', 'name' => 'Sample Blocked'],
                'since' => self::at('-1 day'), 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'accountingPosting' => null, 'violationReview' => null, 'notes' => [], 'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'personEarning' => null, 'sessionListing' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null],
        ]));
        $this->api->respond('GET', '/api/v1/taskLists', 200, A::list([['key' => 'noShows', 'etag' => '"r9e906e8f27ae31e1de4c7e1b02a16d5b"', 'count' => 2, 'oldestSince' => null, 'resolvable' => false, 'yours' => true]]));

        $this->get('/admin/task-lists/noShows')->assertOk()->assertSeeInOrder(['No-shows to confirm',
            'href="http://localhost/admin/no-shows/'.self::OLDER.'" data-testid="itemLeadsTo">A block to approve</a>', 'Sample Blocked',
            'href="http://localhost/admin/no-shows/'.self::BLOCK.'" data-testid="itemLeadsTo">The block</a>'], false);
        $this->get('/admin')->assertOk()->assertSeeText('No-shows to confirm');
    }

    public function test_an_admin_registering_a_blocked_person_is_refused_on_the_form_in_the_servers_words(): void
    {
        $this->holding(PermissionKey::EventsSessionPurchaseDelete, PermissionKey::EventsRegistrationCreate);
        $words = 'Sample Blocked can\'t register for classes until Friday, December 18. End their block first, then register them.';
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/registrations', 422, self::refused('registrationBlocked', $words, ['personId' => $words]));
        $form = '/admin/sessions/'.self::EVENT.'/registrations/new/'.self::PERSON;

        $this->post('/admin/sessions/'.self::EVENT.'/registrations/'.self::PERSON, ['reason' => 'Asked at the desk.', 'idempotencyKey' => str_repeat('r', 32)])->assertRedirect('http://localhost'.$form);

        $this->api->respond('GET', '/api/v1/people/'.self::PERSON, 200, ['id' => self::PERSON, 'etag' => '"ra2942302386a3451650e3b47cfea6922"', 'displayName' => 'Sample Blocked']);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, CalendarAnswers::given(CalendarAnswers::session('event', 'Laser basics', new \DateTimeImmutable('+10 days'))));
        $this->get($form)->assertOk()->assertSee('data-testid="refusal"', false)->assertSee('Sample Blocked can&#039;t register for classes until Friday, December 18. End their block first, then register them.', false);
    }

    public function test_without_the_permission_to_decide_each_act_is_drawn_disabled_with_the_kits_words(): void
    {
        $this->holding(PermissionKey::EventsRegistrationBlockView);
        $this->scriptBlock(self::block());

        $page = $this->get(self::PAGE)->assertOk();

        foreach (['approveBlock', 'declineBlock'] as $testid) {
            InPlace::assertDisabledIn(InPlace::part((string) $page->getContent(), 'blockHead'), $testid);
        }
        foreach (['excuseNoShow' => 'Excuse', 'clearExcuse' => 'Clear excuse'] as $testid => $label) {
            $page->assertSee('title="'.NoPermission::WORDS.'" data-testid="'.$testid.'">'.$label.'<span', false);
        }
        $page->assertDontSee('/approval"', false)->assertDontSee('/excuse"', false)->assertDontSee('<details class="mh-confirm-action"', false);

        $this->api->forgetResponses();
        $this->holding(PermissionKey::EventsRegistrationBlockView);
        $this->scriptPerson([self::block('active')]);
        $this->get('/admin/people/'.self::PERSON)->assertOk()->assertSee('title="'.NoPermission::WORDS.'" data-testid="endBlock">End block<span', false)->assertDontSee('/end"', false);
    }

    public function test_the_block_page_drawn_with_the_view_permission_alone_leaves_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView], function (): void {
            $this->scriptBlock(self::block());
        });
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView], function (): void {
            $this->scriptBlock(self::block('active'));
        });
    }

    public function test_the_menu_entry_is_drawn_disabled_without_the_permission_to_read_blocks(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, A::list([]));

        $page = $this->get('/admin')->assertOk();

        self::assertMenuDisables($page, 'No-shows');
        $page->assertDontSee('href="http://localhost/admin/no-shows"', false);
    }

    public function test_approve_and_decline_act_in_place_redrawing_the_head_the_facts_and_the_history_with_a_refusal_under_the_head(): void
    {
        $this->holding(...self::EVERY);
        $this->scriptBlock(self::block());
        $this->api->respond('POST', self::API_BLOCK.'/approve', 200, self::block('active'));
        $this->scriptBlock(self::block('active'), [self::block('active'), self::older()]);
        $this->api->respond('POST', self::API_BLOCK.'/decline', 409, self::refused('registrationBlockDecided', 'This block was already decided.'));
        $this->scriptBlock(self::block('active'), [self::block('active'), self::older()]);
        $from = 'http://localhost'.self::PAGE;

        $head = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'blockHead');
        $this->call('POST', self::PAGE.'/approval', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('a', 32), 'registrationBlockId' => self::BLOCK], [], [], InPlace::pressed(ShowBlock::WHOLE, $from))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $from);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowBlock::WHOLE))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowBlock::WHOLE);
        $this->call('POST', self::PAGE.'/decline', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('d', 32), 'reason' => 'Late.', 'registrationBlockId' => self::BLOCK], [], [], InPlace::pressed(ShowBlock::WHOLE, $from))
            ->assertRedirect($from);
        $refused = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowBlock::WHOLE))->assertOk()->getContent(), 'blockActs');

        $this->assertSame(2, substr_count($head, 'data-mh-target="'.ShowBlock::WHOLE.'"'), 'Approve and Decline name the head, the notice under it, the facts and the history.');
        $this->assertStringContainsString('data-testid="endBlock"', $parts['blockHead']);
        $this->assertStringContainsString('Active', $parts['blockFacts']);
        $this->assertStringContainsString('data-testid="blockHistoryRow"', $parts[NoShowHistory::PART]);
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertStringContainsString('This block was already decided.', $refused, 'The refusal is drawn under the head, as the page\'s notice.');
        $this->assertStringContainsString('data-mh-notice', $refused);
        $this->assertCount(1, $this->api->callsTo('POST', self::API_BLOCK.'/approve'), 'Approved once.');
        $this->assertCount(1, $this->api->callsTo('POST', self::API_BLOCK.'/decline'), 'Declined once.');
    }

    public function test_end_block_on_the_block_page_acts_in_place(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', self::API_BLOCK.'/end', 200, self::block('ended'));
        $this->scriptBlock(self::block('ended'), [self::block('ended'), self::older()]);
        $from = 'http://localhost'.self::PAGE;

        $this->call('PUT', self::PAGE.'/end', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'reason' => 'Talked it over.', 'registrationBlockId' => self::BLOCK], [], [], InPlace::pressed(ShowBlock::WHOLE, $from))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $from);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowBlock::WHOLE))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowBlock::WHOLE);

        $this->assertStringNotContainsString('data-testid="endBlock"', $parts['blockHead']);
        $this->assertStringContainsString('Ended', $parts['blockFacts']);
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertCount(1, $this->api->callsTo('POST', self::API_BLOCK.'/end'), 'Ended once.');
    }

    public function test_a_rows_excuse_clear_excuse_and_end_block_act_in_place_redrawing_the_history_with_a_refusal_in_it(): void
    {
        $this->holding(...self::EVERY);
        $person = 'http://localhost/admin/people/'.self::PERSON;
        $this->api->respond('POST', '/api/v1/registrations/'.self::NO_SHOW.'/excuseNoShow', 200, self::registration());
        $this->scriptPerson([self::block('active')], [self::noShow(noShow: ['counts' => false, 'step' => null, 'excusedAt' => self::at('-1 hour')], excuse: ['reason' => 'Their car broke down.', 'excusedBy' => null], block: null)]);
        $this->api->respond('POST', '/api/v1/registrations/'.self::NO_SHOW.'/clearNoShowExcuse', 200, self::registration());
        $this->scriptPerson([self::block('active')], [self::noShow(block: null)]);
        $this->api->respond('POST', self::API_BLOCK.'/end', 409, self::refused('registrationBlockDecided', 'This block has already ended.'));
        $this->scriptPerson([self::block('active')], [self::noShow(block: null)]);

        $this->call('PUT', '/admin/no-shows/registrations/'.self::NO_SHOW.'/excuse', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'reason' => 'Their car broke down.', 'personId' => self::PERSON], [], [], InPlace::pressed(NoShowHistory::PART, $person))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $person.'#registrations');
        $excused = (string) $this->get($person, InPlace::read(NoShowHistory::PART))->assertOk()->getContent();
        $this->call('DELETE', '/admin/no-shows/registrations/'.self::NO_SHOW.'/excuse', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'personId' => self::PERSON], [], [], InPlace::pressed(NoShowHistory::PART, $person))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $person.'#registrations');
        $cleared = (string) $this->get($person, InPlace::read(NoShowHistory::PART))->assertOk()->getContent();
        $this->call('PUT', self::PAGE.'/end', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'reason' => 'Again.', 'personId' => self::PERSON], [], [], InPlace::pressed(NoShowHistory::PART, $person))->assertRedirect($person.'#registrations');
        $refused = InPlace::part((string) $this->get($person, InPlace::read(NoShowHistory::PART))->assertOk()->getContent(), NoShowHistory::PART);

        $this->assertStringContainsString('data-testid="clearExcuse"', InPlace::part($excused, NoShowHistory::PART));
        $this->assertStringNotContainsString('data-testid="done"', $excused);
        $this->assertStringContainsString('data-testid="excuseNoShow"', InPlace::part($cleared, NoShowHistory::PART));
        $this->assertStringNotContainsString('data-testid="done"', $cleared);
        $this->assertStringContainsString('data-testid="noShowRefused"', $refused);
        $this->assertStringContainsString('This block has already ended.', $refused);
    }

    public function test_a_redrawn_history_draws_each_act_disabled_without_the_permission_to_decide(): void
    {
        $this->holding(PermissionKey::EventsRegistrationBlockView);
        $this->scriptBlock(self::block('active'));

        $html = (string) $this->get(self::PAGE, InPlace::read(ShowBlock::WHOLE))->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($html, 'blockHead'), 'endBlock');
        InPlace::assertDisabledIn(InPlace::part($html, NoShowHistory::PART), 'excuseNoShow');
    }

    public function test_a_block_opened_from_its_list_steps_through_it_with_the_filter_the_list_holds(): void
    {
        $this->holding(...self::EVERY);
        $this->api->fallback('GET', self::API_BLOCK, 200, self::block());
        $this->api->fallback('GET', self::API_NO_SHOWS, 200, A::list([self::noShow()], 'noShowsPageTwo'));
        $this->api->fallback('GET', '/api/v1/registrationBlocks', 200, A::list([self::block(), self::older()]));
        $this->api->respond('GET', self::API_BLOCK.'/neighbors', 200, self::neighbors('Sample Earlier, Laser basics', 'Sample Later, Welding basics'));
        $list = '/admin/no-shows?status=pending';
        $kept = ListUrl::FIELD.'='.rawurlencode($list);

        $this->get($list)->assertOk();
        $html = (string) $this->get(self::PAGE.'?'.$kept)->assertOk()->getContent();
        $direct = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $listed = array_values(array_filter(array_column($this->api->callsTo('GET', '/api/v1/registrationBlocks'), 'query'), static fn (array $query): bool => ! isset($query['personId'])));
        $this->assertSame([['status' => 'pending']], array_column($this->api->callsTo('GET', self::API_BLOCK.'/neighbors'), 'query'), 'The neighbors are read once, with the filter, and not for a page opened directly.');
        $this->assertSame($listed[0]['status'], $this->api->callsTo('GET', self::API_BLOCK.'/neighbors')[0]['query']['status'], 'The list and the neighbors take the filter from one place.');
        $head = InPlace::part($html, 'blockHead');
        $this->assertStringContainsString('href="'.e($list).'" title="Back to the list" data-testid="back"', $head);
        $this->assertStringContainsString('href="'.url('/admin/no-shows/'.A::id('before')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/no-shows/'.A::id('after')).'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('Previous result: Sample Earlier, Laser basics', $head);
        $this->assertStringContainsString('data-testid="place">2 of 3</span>', $head);
        $this->assertStringContainsString(e(ListUrl::FIELD.'='.rawurlencode($list)), InPlace::part($html, NoShowHistory::PART), 'The no-shows\' pager keeps the place the page was opened from.');
        $alone = InPlace::part($direct, 'blockHead');
        $this->assertStringContainsString('href="http://localhost/admin/no-shows" title="Back to No-shows" data-testid="back"', $alone);
        $this->assertStringNotContainsString('data-testid="place"', $alone);
    }

    public function test_a_refused_read_of_the_neighbors_costs_the_stepping_alone(): void
    {
        $this->holding(...self::EVERY);
        $this->scriptBlock(self::block());
        $this->api->respond('GET', self::API_BLOCK.'/neighbors', 503, self::refused('unavailable', 'Try again in a moment.'));

        $html = (string) $this->get(self::PAGE.'?'.ListUrl::FIELD.'='.rawurlencode('/admin/no-shows'))->assertOk()->getContent();

        $this->assertStringContainsString('href="/admin/no-shows" title="Back to No-shows" data-testid="back"', InPlace::part($html, 'blockHead'));
        $this->assertStringContainsString('data-testid="blockFacts"', $html);
        $this->assertStringContainsString('data-testid="noShowRow"', InPlace::part($html, NoShowHistory::PART));
    }

    public function test_a_block_opened_from_another_page_carries_that_pages_address_and_goes_back_there(): void
    {
        $this->holding(...self::EVERY);
        $this->scriptBlock(self::block());
        $person = '/admin/people/'.self::PERSON;

        $this->withHeader('referer', 'http://localhost'.$person)->get(self::PAGE)
            ->assertStatus(303)->assertRedirect('http://localhost'.self::PAGE.'?'.ListUrl::FIELD.'='.rawurlencode($person));
        $html = (string) $this->get(self::PAGE.'?'.ListUrl::FIELD.'='.rawurlencode($person))->assertOk()->getContent();

        $this->assertStringContainsString('href="'.e($person).'" title="Back to '.OpenedFrom::ELSEWHERE.'" data-testid="back"', InPlace::part($html, 'blockHead'));
        $this->assertSame([], $this->api->callsTo('GET', self::API_BLOCK.'/neighbors'), 'An address that is no list of blocks asks no neighbors.');
    }

    public function test_a_block_stands_under_the_head_with_its_main_act_where_save_would_and_decline_in_more(): void
    {
        $this->holding(...self::EVERY);
        $this->scriptBlock(self::block());
        $waiting = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'blockHead');
        $this->api->forgetResponses();
        $this->holding(...self::EVERY);
        $this->scriptBlock(self::block('active'));
        $holding = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'blockHead');
        $this->api->forgetResponses();
        $this->holding(...self::EVERY);
        $this->scriptBlock(self::older());
        $decided = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'blockHead');

        foreach ([$waiting, $holding, $decided] as $head) {
            $this->assertStringNotContainsString('data-testid="save"', $head, 'A block has no field of its own, so no Save.');
            $this->assertStringContainsString('<h1 class="page-title">Block: Sample Blocked</h1>', $head);
            $this->assertStringContainsString('href="#blockSection"', $head);
            $this->assertStringContainsString('href="#blockHistorySection"', $head);
        }
        [$row, $more] = self::rowAndMore($waiting);
        $this->assertStringContainsString('data-testid="approveBlock"', $row, 'Approve stands where Save would.');
        $this->assertStringNotContainsString('data-testid="declineBlock"', $row);
        $this->assertStringContainsString('data-testid="declineBlock"', $more, 'Decline stands in More.');
        $this->assertMatchesRegularExpression('#bg-warning-lt" data-testid="blockStatus">\s*Waiting#', $waiting);
        [$row] = self::rowAndMore($holding);
        $this->assertStringContainsString('data-testid="endBlock"', $row, 'End block stands where Save would.');
        $this->assertStringNotContainsString('data-testid="more"', $holding);
        $this->assertStringNotContainsString('data-testid="approveBlock"', $decided);
        $this->assertStringNotContainsString('data-testid="endBlock"', $decided);
        $this->assertStringNotContainsString('data-testid="more"', $decided);
    }

    public function test_each_press_of_a_block_comes_back_to_the_page_as_it_was_opened(): void
    {
        $this->holding(...self::EVERY);
        $opened = 'http://localhost'.self::PAGE.'?'.ListUrl::FIELD.'='.rawurlencode('/admin/no-shows?status=pending');
        $this->api->fallback('POST', self::API_BLOCK.'/approve', 200, self::block('active'));
        $this->api->fallback('POST', self::API_BLOCK.'/decline', 200, self::block('declined'));
        $this->api->fallback('POST', self::API_BLOCK.'/end', 200, self::block('ended'));
        $this->api->fallback('POST', '/api/v1/registrations/'.self::NO_SHOW.'/excuseNoShow', 200, self::registration());
        $this->api->fallback('POST', '/api/v1/registrations/'.self::NO_SHOW.'/clearNoShowExcuse', 200, self::registration());
        $tag = ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'registrationBlockId' => self::BLOCK];

        $presses = [
            ['POST', self::PAGE.'/approval', [...$tag, 'idempotencyKey' => str_repeat('a', 32)]],
            ['POST', self::PAGE.'/decline', [...$tag, 'idempotencyKey' => str_repeat('d', 32), 'reason' => 'Called ahead.']],
            ['PUT', self::PAGE.'/end', [...$tag, 'reason' => 'Talked it over.']],
            ['PUT', '/admin/no-shows/registrations/'.self::NO_SHOW.'/excuse', [...$tag, 'reason' => 'Their car broke down.']],
            ['DELETE', '/admin/no-shows/registrations/'.self::NO_SHOW.'/excuse', $tag],
        ];
        foreach ($presses as [$method, $path, $body]) {
            $response = $this->from($opened)->{strtolower($method)}($path, $body);
            $this->assertSame($opened, $response->headers->get('Location'), "{$method} {$path} comes back to the page as it was opened.");
        }

        $this->assertSame(str_repeat('a', 32), $this->api->callsTo('POST', self::API_BLOCK.'/approve')[0]['headers']['Idempotency-Key']);
        $this->assertSame(str_repeat('d', 32), $this->api->callsTo('POST', self::API_BLOCK.'/decline')[0]['headers']['Idempotency-Key']);
        $this->assertSame(['reason' => 'Called ahead.'], $this->api->callsTo('POST', self::API_BLOCK.'/decline')[0]['body']);
        $this->assertSame(['reason' => 'Talked it over.'], $this->api->callsTo('POST', self::API_BLOCK.'/end')[0]['body']);
        foreach (['/approve', '/decline', '/end'] as $act) {
            $this->assertCount(1, $this->api->callsTo('POST', self::API_BLOCK.$act), "{$act} is sent once.");
            $this->assertSame('"r0a0b0c0d0e0f00112233445566778899"', $this->api->callsTo('POST', self::API_BLOCK.$act)[0]['headers']['If-Match'], "{$act} carries the block's tag.");
        }
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/registrations/'.self::NO_SHOW.'/excuseNoShow'));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/registrations/'.self::NO_SHOW.'/clearNoShowExcuse'));
    }

    public function test_a_press_the_person_may_not_make_is_refused_before_anything_is_sent_and_drawn_for_them(): void
    {
        $this->holding(PermissionKey::EventsRegistrationBlockView);
        $this->api->fallback('GET', self::API_BLOCK, 200, self::block());
        $this->api->fallback('GET', self::API_NO_SHOWS, 200, A::list([self::noShow(), self::excusedNoShow()]));
        $this->api->fallback('GET', '/api/v1/registrationBlocks', 200, A::list([self::block(), self::older()]));
        $page = 'http://localhost'.self::PAGE;
        $tag = ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'registrationBlockId' => self::BLOCK];

        $drawn = [];
        foreach ([
            'approve' => ['POST', self::PAGE.'/approval', [...$tag, 'idempotencyKey' => str_repeat('a', 32)], 'blockActs'],
            'decline' => ['POST', self::PAGE.'/decline', [...$tag, 'idempotencyKey' => str_repeat('d', 32), 'reason' => 'Late.'], 'blockActs'],
            'end' => ['PUT', self::PAGE.'/end', [...$tag, 'reason' => 'Talked.'], 'blockActs'],
            'excuse' => ['PUT', '/admin/no-shows/registrations/'.self::NO_SHOW.'/excuse', [...$tag, 'reason' => 'Car.'], NoShowHistory::PART],
            'clear' => ['DELETE', '/admin/no-shows/registrations/'.self::OLDER_NO_SHOW.'/excuse', $tag, NoShowHistory::PART],
        ] as $press => [$method, $path, $body, $part]) {
            $this->from($page)->{strtolower($method)}($path, $body)->assertRedirect($page);
            $drawn[$press] = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), $part);
        }

        foreach ($drawn as $press => $html) {
            $this->assertStringContainsString(NoPermission::WORDS, $html, "{$press}: its refusal is drawn for the person.");
        }
        $this->assertStringContainsString('data-mh-notice', $drawn['approve'] ?? '', 'A head act\'s refusal is the page\'s notice.');
        foreach (['/approve', '/decline', '/end'] as $act) {
            $this->assertSame([], $this->api->callsTo('POST', self::API_BLOCK.$act), "Nothing is sent to {$act}.");
        }
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/registrations/'.self::NO_SHOW.'/excuseNoShow'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/registrations/'.self::OLDER_NO_SHOW.'/clearNoShowExcuse'));
    }

    public function test_where_the_token_cannot_be_read_each_press_is_sent_for_the_server_to_answer(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->fallback('GET', '/api/v1/tokens/current', 503, A::refusal('unavailable', 'Try again in a moment.'));
        $this->api->respond('POST', self::API_BLOCK.'/approve', 200, self::block('active'));
        $this->api->respond('POST', self::API_BLOCK.'/decline', 200, self::block('declined'));
        $this->api->respond('POST', self::API_BLOCK.'/end', 200, self::block('ended'));
        $this->api->respond('POST', '/api/v1/registrations/'.self::NO_SHOW.'/excuseNoShow', 200, self::registration());
        $this->api->respond('POST', '/api/v1/registrations/'.self::NO_SHOW.'/clearNoShowExcuse', 200, self::registration());
        $this->api->respond('POST', '/api/v1/noShowAppeals/'.self::APPEAL_ID.'/decline', 409, self::refused('appealClosed', 'You can\'t decline this appeal, because it was already decided or withdrawn.'));
        $tag = ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'registrationBlockId' => self::BLOCK];

        $this->post(self::PAGE.'/approval', [...$tag, 'idempotencyKey' => str_repeat('a', 32)]);
        $this->post(self::PAGE.'/decline', [...$tag, 'idempotencyKey' => str_repeat('d', 32), 'reason' => 'Late.']);
        $this->put(self::PAGE.'/end', [...$tag, 'reason' => 'Talked.']);
        $this->put('/admin/no-shows/registrations/'.self::NO_SHOW.'/excuse', [...$tag, 'reason' => 'Car.']);
        $this->delete('/admin/no-shows/registrations/'.self::NO_SHOW.'/excuse', $tag);
        $this->post('/admin/no-shows/appeals/'.self::APPEAL_ID.'/decline', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('e', 32), 'reason' => 'Late.']);

        foreach ([self::API_BLOCK.'/approve', self::API_BLOCK.'/decline', self::API_BLOCK.'/end', '/api/v1/registrations/'.self::NO_SHOW.'/excuseNoShow', '/api/v1/registrations/'.self::NO_SHOW.'/clearNoShowExcuse', '/api/v1/noShowAppeals/'.self::APPEAL_ID.'/decline'] as $sent) {
            $this->assertCount(1, $this->api->callsTo('POST', $sent), "{$sent}: nothing is known of the person's permissions, so the server decides.");
        }
    }

    /**
     * The head's row outside More, and More's own lines.
     *
     * @param  string  $head  The head as drawn.
     * @return array{0: string, 1: string}
     */
    private static function rowAndMore(string $head): array
    {
        $document = HTMLDocument::createFromString('<!doctype html><body>'.$head, LIBXML_NOERROR);
        $more = $document->querySelector('[data-testid="more"]');
        $moreHtml = $more === null ? '' : $document->saveHtml($more);
        $more?->remove();
        $actions = $document->querySelector('.mh-record-head__actions');

        return [$actions === null ? '' : $document->saveHtml($actions), $moreHtml];
    }

    /**
     * A block's neighbors in the list, as the API answers them.
     *
     * @param  string  $before  The name of the block before.
     * @param  string  $after  The name of the block after.
     * @return array<string, mixed>
     */
    private static function neighbors(string $before, string $after): array
    {
        return [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('before'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => $before],
            'next' => ['id' => A::id('after'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => $after],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ];
    }

    /**
     * A registration as excusing or clearing an excuse answers it.
     *
     * @return array<string, mixed>
     */
    private static function registration(): array
    {
        return [
            'id' => self::NO_SHOW,
            'etag' => '"rbce1a29829fc58c9e8e51db1bcd42d90"', 'session' => ['id' => self::EVENT, 'etag' => '"rc692736140cbc9d293c8efd829269f8e"', 'name' => 'Laser basics'],
            'person' => ['id' => self::PERSON, 'etag' => '"ra2942302386a3451650e3b47cfea6922"', 'name' => 'Sample Blocked'], 'registeredBy' => ['id' => self::PERSON, 'etag' => '"ra2942302386a3451650e3b47cfea6922"', 'name' => 'Sample Blocked'], 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => CalendarAnswers::money(0), 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null,
            'mayCancel' => false, 'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => 'noShow', 'completedAt' => null, 'notCompletedAt' => null,
        ];
    }
}
