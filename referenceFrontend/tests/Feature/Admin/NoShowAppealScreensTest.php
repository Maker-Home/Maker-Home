<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\NoShows\NoShowHistory;
use App\Http\Controllers\Admin\NoShows\ShowAppeal;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Tests\Feature\Admin\Events\EventsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * The admin's page of an appeal of a no-show (docs/design.md EVT-22), with the client faked: the person,
 * the class and its day, the reason and the status, in each status, with the Block page's two tables;
 * Excuse, End block (only while the block holds) and Decline offered while it waits, each acting in place
 * and saying what became of the appeal; each drawn disabled with the page's words for a person who may
 * not decide blocks; "Appealed" in the tables, leading to the page; and the task leading there.
 */
final class NoShowAppealScreensTest extends EventsScreenTestCase
{
    /** The appeal the tests open. */
    private const string APPEAL = 'AppealAppealAppealAp01';

    /** The block the no-show called for. */
    private const string BLOCK = 'BlockBlockBlockBlock01';

    /** The no-show appealed. */
    private const string NO_SHOW = 'RegistrationRegistra01';

    /** The person who appealed. */
    private const string PERSON = 'PersonPersonPersonPe01';

    /** The page of the appeal. */
    private const string PAGE = '/admin/noShows/appeals/'.self::APPEAL;

    /** The appeal at the API. */
    private const string API_APPEAL = '/api/v1/noShowAppeals/'.self::APPEAL;

    /** Every permission the page asks for. */
    private const array EVERY = [PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView, PermissionKey::EventsEventRegistrationClearNoShowExcuse, PermissionKey::EventsEventRegistrationExcuseNoShow, PermissionKey::EventsNoShowAppealDecline, PermissionKey::EventsRegistrationBlockApprove, PermissionKey::EventsRegistrationBlockDecline, PermissionKey::EventsRegistrationBlockEnd];

    public function test_an_appeal_that_waits_shows_its_facts_the_tables_and_excuse_end_block_and_decline(): void
    {
        $this->holding(...[...self::EVERY, PermissionKey::MembersPersonView]);
        $this->scriptAppeal(self::appeal());

        $html = (string) $this->get(self::PAGE)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();

        $details = InPlace::part($html, 'appealFacts');
        $this->assertStringContainsString('href="http://localhost/admin/people/'.self::PERSON.'" data-testid="appealPerson">Sample Appealing</a>', $details);
        $this->assertStringContainsString('data-testid="appealClass">Laser basics</a>', $details);
        $this->assertStringContainsString('My car broke down on the way.', $details);
        $this->assertMatchesRegularExpression('#data-testid="appealStatus">\s*Waiting#', $details);
        $head = InPlace::part($html, 'appealHead');
        foreach (['appealExcuse', 'appealEndBlock', 'appealDecline'] as $control) {
            $this->assertStringContainsString('data-testid="'.$control.'"', $head);
        }
        $this->assertSame(3, substr_count($head, 'data-mh-target="'.ShowAppeal::WHOLE.'"'), 'Each act redraws the head, the notice under it, the facts and the history.');
        $this->assertStringContainsString('data-testid="noShowRow"', InPlace::part($html, NoShowHistory::PART));
        $this->assertStringContainsString('data-testid="blockHistoryRow"', InPlace::part($html, NoShowHistory::PART));
    }

    public function test_end_block_is_offered_only_while_the_block_holds_and_a_decided_appeal_offers_nothing(): void
    {
        $this->holding(...self::EVERY);
        $this->scriptAppeal(self::appeal(['block' => ['id' => self::BLOCK, 'etag' => '"r9dbdb83f517a1a0f887fef37b3320516"', 'status' => 'pending']]));
        $head = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'appealHead');
        $this->assertStringNotContainsString('data-testid="appealEndBlock"', $head);
        $this->assertStringContainsString('data-testid="appealDecline"', $head);

        foreach (['granted' => 'Granted', 'declined' => 'Declined', 'withdrawn' => 'Withdrawn'] as $status => $words) {
            $this->api->forgetResponses();
            $this->holding(...self::EVERY);
            $declined = $status === 'declined' ? ['declinedBy' => A::personSummary('board', 'Sample Board'), 'declinedAt' => self::at('-1 hour'), 'declineReason' => 'The class went ahead as planned.'] : [];
            $this->scriptAppeal(self::appeal(['status' => $status, ...$declined]));
            $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
            $this->assertMatchesRegularExpression('#data-testid="appealStatus">\s*'.$words.'#', InPlace::part($html, 'appealFacts'));
            foreach (['appealExcuse', 'appealEndBlock', 'appealDecline'] as $control) {
                $this->assertStringNotContainsString('data-testid="'.$control.'"', InPlace::part($html, 'appealHead'));
            }
            if ($status === 'declined') {
                $this->assertStringContainsString('By Sample Board', InPlace::part($html, 'appealFacts'));
                $this->assertStringContainsString('The class went ahead as planned.', InPlace::part($html, 'appealFacts'));
            }
        }
    }

    public function test_decline_sends_the_reason_with_its_key_in_place_and_the_page_redraws_as_declined(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', self::API_APPEAL.'/decline', 200, self::appeal(['status' => 'declined']));
        $from = 'http://localhost'.self::PAGE;

        $this->call('POST', self::PAGE.'/decline', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('d', 32), 'reason' => 'The class went ahead as planned.'], [], [], InPlace::pressed(ShowAppeal::WHOLE, $from))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $from);

        $call = $this->api->callsTo('POST', self::API_APPEAL.'/decline')[0];
        $this->assertSame(['reason' => 'The class went ahead as planned.'], $call['body']);
        $this->assertSame(str_repeat('d', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->scriptAppeal(self::appeal(['status' => 'declined']));
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowAppeal::WHOLE))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowAppeal::WHOLE);
        $this->assertStringNotContainsString('data-testid="appealDecline"', $parts['appealHead']);
        $this->assertMatchesRegularExpression('#data-testid="appealStatus">\s*Declined#', $parts['appealFacts']);
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_a_refused_decline_is_drawn_under_the_head_in_the_servers_words(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', self::API_APPEAL.'/decline', 409, self::refused('appealClosed', 'You can\'t decline this appeal, because it was already decided or withdrawn.'));
        $from = 'http://localhost'.self::PAGE;

        $this->call('POST', self::PAGE.'/decline', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('e', 32), 'reason' => 'Late.'], [], [], InPlace::pressed(ShowAppeal::WHOLE, $from))->assertRedirect($from);

        $this->scriptAppeal(self::appeal());
        $acts = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowAppeal::WHOLE))->assertOk()->getContent(), 'appealActs');
        $this->assertStringContainsString('data-testid="noShowRefused"', $acts);
        $this->assertStringContainsString('data-mh-notice', $acts, 'Drawn as the page\'s notice.');
        $this->assertStringContainsString('You can\'t decline this appeal, because it was already decided or withdrawn.', $acts);
    }

    public function test_excuse_and_end_block_act_in_place_and_say_the_appeal_is_granted(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', '/api/v1/eventRegistrations/'.self::NO_SHOW.'/excuseNoShow', 200, self::excusedRegistration());
        $this->api->respond('POST', '/api/v1/registrationBlocks/'.self::BLOCK.'/end', 200, self::endedBlock());
        $from = 'http://localhost'.self::PAGE;
        $sent = ['reason' => 'Their car broke down.', 'noShowAppealId' => self::APPEAL, 'grantsAppeal' => '1', 'etag' => '"r0a0b0c0d0e0f00112233445566778899"'];

        $this->call('PUT', '/admin/noShows/registrations/'.self::NO_SHOW.'/excuse', $sent, [], [], InPlace::pressed(ShowAppeal::WHOLE, $from))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $from);
        $this->scriptAppeal(self::appeal(['status' => 'granted']));
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowAppeal::WHOLE))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-testid="appealStatus">\s*Granted#', InPlace::part($html, 'appealFacts'));
        $this->assertStringNotContainsString('data-testid="done"', $html);

        $this->call('PUT', '/admin/noShows/'.self::BLOCK.'/end', $sent, [], [], InPlace::pressed(ShowAppeal::WHOLE, $from))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $from);
        $this->scriptAppeal(self::appeal(['status' => 'granted', 'block' => ['id' => self::BLOCK, 'etag' => '"r9dbdb83f517a1a0f887fef37b3320516"', 'status' => 'ended']]));
        $this->assertStringNotContainsString('data-testid="done"', (string) $this->get(self::PAGE, InPlace::read(ShowAppeal::WHOLE))->assertOk()->getContent());

        $this->put('/admin/noShows/registrations/'.self::NO_SHOW.'/excuse', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'reason' => 'Another no-show.', 'noShowAppealId' => self::APPEAL])->assertRedirect($from);
        $this->scriptAppeal(self::appeal(['status' => 'granted']));
        $this->assertStringNotContainsString('data-testid="done"', (string) $this->get(self::PAGE)->assertOk()->getContent(), 'A row\'s Excuse on the page is shown by the page drawn again.');
    }

    public function test_excuse_and_end_block_carry_the_tags_of_the_registration_and_the_block_as_the_page_reads_them(): void
    {
        $this->holding(...[...self::EVERY, PermissionKey::EventsEventRegistrationView]);
        $this->scriptAppeal(self::appeal());

        $head = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'appealHead');

        $this->assertMatchesRegularExpression('#id="appealExcuse".*?<input type="hidden" name="etag" value="'.preg_quote(e(self::excusedRegistration()['etag']), '#').'">#s', $head, 'Excuse carries the registration\'s tag as its read gives it.');
        $this->assertMatchesRegularExpression('#id="appealEndBlock".*?<input type="hidden" name="etag" value="'.preg_quote(e(self::block()['etag']), '#').'">#s', $head, 'End block carries the block\'s tag as its read gives it.');
        $this->assertMatchesRegularExpression('#id="appealDecline".*?<input type="hidden" name="etag" value="'.preg_quote(e(self::appeal()['etag']), '#').'">#s', $head);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/eventRegistrations/'.self::NO_SHOW));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/registrationBlocks/'.self::BLOCK));
    }

    public function test_the_facts_say_the_no_show_decided_on_as_the_registrations_read_gives_it(): void
    {
        $this->holding(...[...self::EVERY, PermissionKey::EventsEventRegistrationView]);
        $this->api->respond('GET', '/api/v1/eventRegistrations/'.self::NO_SHOW, 200, ['etag' => '"r64dac586aa967636953f982501f842e0"', ...self::excusedRegistration(), 'noShow' => ['counts' => true, 'step' => 2, 'acknowledgedAt' => null, 'excusedAt' => null]]);
        $this->scriptAppeal(self::appeal());

        $details = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'appealFacts');

        $this->assertStringContainsString('data-testid="appealNoShowCounts">', $details);
        $this->assertMatchesRegularExpression('#data-testid="appealNoShowCounts">\s*No-show 2\s*</dd>#', $details, 'Whether it counts, with its step, is drawn from the one read the page makes.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/eventRegistrations/'.self::NO_SHOW));
    }

    public function test_without_the_permission_to_decide_each_act_is_drawn_disabled_with_the_kits_words(): void
    {
        $this->holding(PermissionKey::EventsRegistrationBlockView);
        $this->scriptAppeal(self::appeal());

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $head = InPlace::part($html, 'appealHead');

        foreach (['appealExcuse', 'appealEndBlock', 'appealDecline'] as $testid) {
            InPlace::assertDisabledIn($head, $testid);
        }
        $this->assertStringNotContainsString('/decline"', $head);
    }

    public function test_the_page_drawn_with_the_view_permission_alone_leaves_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView], function (): void {
            $this->scriptAppeal(self::appeal());
        });
    }

    public function test_the_tables_read_appealed_for_a_no_show_whose_appeal_waits_and_lead_to_its_page(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/people/'.self::PERSON, 200, ['id' => self::PERSON, 'etag' => '"raf94bb2cf76a1d1f26540a69398e13d7"', 'displayName' => 'Sample Appealing']);
        $this->api->respond('GET', '/api/v1/people/'.self::PERSON.'/noShows', 200, A::list([
            self::noShow(['appeal' => ['id' => self::APPEAL, 'etag' => '"r43b818c843acb011d0606f455de827a1"', 'status' => 'pending']]),
            self::noShow(['appeal' => ['id' => 'AppealAppealAppealAp02', 'etag' => '"rbe20bc764cc0a17eadccdd0f29026872"', 'status' => 'declined']], 'RegistrationRegistra02'),
        ]));
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, A::list([]));

        $part = InPlace::part((string) $this->get('/admin/people/'.self::PERSON)->assertOk()->getContent(), NoShowHistory::PART);

        $this->assertSame(1, substr_count($part, '>Appealed</a>'), 'Only an appeal that waits reads Appealed.');
        $this->assertStringContainsString('href="http://localhost'.self::PAGE.'" data-testid="noShowAppealed">Appealed</a>', $part);
    }

    public function test_the_task_lists_item_names_the_appeal_and_leads_to_its_page(): void
    {
        $this->holding(...self::EVERY);
        $item = ['taskListKey' => 'noShows', 'since' => self::at('-1 day'), 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'violationReview' => null, 'notes' => [], 'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'personEarning' => null, 'eventListing' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null];
        $this->api->respond('GET', '/api/v1/taskLists/noShows/tasks', 200, A::list([
            ['id' => self::APPEAL, 'etag' => '"r43b818c843acb011d0606f455de827a1"', 'record' => ['type' => 'noShowAppeal', 'id' => self::APPEAL, 'etag' => '"r43b818c843acb011d0606f455de827a1"'], 'person' => ['id' => self::PERSON, 'etag' => '"raf94bb2cf76a1d1f26540a69398e13d7"', 'name' => 'Sample Appealing'], ...$item],
            ['id' => 'AppealAppealAppealAp02', 'etag' => '"rbe20bc764cc0a17eadccdd0f29026872"', 'record' => ['type' => 'noShowAppeal', 'id' => 'AppealAppealAppealAp02', 'etag' => '"rbe20bc764cc0a17eadccdd0f29026872"'], 'person' => null, ...$item],
        ]));
        $this->api->respond('GET', '/api/v1/taskLists', 200, A::list([['key' => 'noShows', 'etag' => '"r13460c75bb3959d0c3e76e83242dfac0"', 'count' => 2, 'oldestSince' => null, 'resolvable' => false]]));

        $this->get('/admin/taskLists/noShows')->assertOk()->assertSeeInOrder(['Sample Appealing',
            'href="http://localhost'.self::PAGE.'" data-testid="itemLeadsTo">The appeal</a>', 'id="item-AppealAppealAppealAp02"',
            'href="http://localhost/admin/noShows/appeals/AppealAppealAppealAp02" data-testid="itemLeadsTo">Appeal</a>'], false);
    }

    public function test_back_alone_says_where_it_leads_to_the_block_the_person_or_the_page_it_was_opened_from(): void
    {
        $this->holding(...self::EVERY);
        $this->scriptAppeal(self::appeal());
        $toBlock = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'appealHead');
        $this->api->forgetResponses();
        $this->holding(...self::EVERY);
        $this->scriptAppeal(self::appeal(['block' => null]));
        $toPerson = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'appealHead');
        $this->api->forgetResponses();
        $this->holding(...self::EVERY);
        $this->scriptAppeal(self::appeal());
        $taskList = '/admin/taskLists/needsAttention';
        $this->withHeader('referer', 'http://localhost'.$taskList)->get(self::PAGE)
            ->assertStatus(303)->assertRedirect('http://localhost'.self::PAGE.'?'.ListUrl::FIELD.'='.rawurlencode($taskList));
        $this->withHeader('referer', '');
        $fromTaskList = InPlace::part((string) $this->get(self::PAGE.'?'.ListUrl::FIELD.'='.rawurlencode($taskList))->assertOk()->getContent(), 'appealHead');

        $this->assertStringContainsString('href="http://localhost/admin/noShows/'.self::BLOCK.'" title="Back to the block" data-testid="back"', $toBlock);
        $this->assertStringContainsString('href="http://localhost/admin/people/'.self::PERSON.'" title="Back to Sample Appealing" data-testid="back"', $toPerson);
        $this->assertStringContainsString('href="'.e($taskList).'" title="Back to '.OpenedFrom::ELSEWHERE.'" data-testid="back"', $fromTaskList);
        foreach ([$toBlock, $toPerson, $fromTaskList] as $head) {
            $this->assertStringNotContainsString('data-testid="place"', $head, 'No list holds appeals, so the head draws Back alone.');
        }
    }

    public function test_an_appeal_stands_under_the_head_with_excuse_where_save_would_and_end_block_and_decline_in_more(): void
    {
        $this->holding(...self::EVERY);
        $this->scriptAppeal(self::appeal());

        $head = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'appealHead');

        $document = HTMLDocument::createFromString('<!doctype html><body>'.$head, LIBXML_NOERROR);
        $more = $document->querySelector('[data-testid="more"]');
        $this->assertNotNull($more);
        $moreHtml = $document->saveHtml($more);
        $more->remove();
        $row = $document->saveHtml($document->querySelector('.mh-record-head__actions') ?? $document->body ?? $document);
        $this->assertStringNotContainsString('data-testid="save"', $head, 'An appeal has no field of its own, so no Save.');
        $this->assertStringContainsString('<h1 class="page-title">Appeal: Sample Appealing</h1>', $head);
        $this->assertMatchesRegularExpression('#bg-warning-lt" data-testid="appealStatusMark">\s*Waiting#', $head);
        $this->assertStringContainsString('data-testid="appealExcuse"', $row, 'Excuse, which grants the appeal, stands where Save would.');
        $this->assertStringContainsString('data-testid="appealEndBlock"', $moreHtml);
        $this->assertStringContainsString('data-testid="appealDecline"', $moreHtml);
        $this->assertStringContainsString('href="#appealSection"', $head);
        $this->assertStringContainsString('href="#appealHistorySection"', $head);
    }

    public function test_each_press_of_an_appeal_comes_back_to_the_page_as_it_was_opened(): void
    {
        $this->holding(...self::EVERY);
        $opened = 'http://localhost'.self::PAGE.'?'.ListUrl::FIELD.'='.rawurlencode('/admin/noShows/'.self::BLOCK);
        $this->api->fallback('POST', self::API_APPEAL.'/decline', 200, self::appeal(['status' => 'declined']));
        $this->api->fallback('POST', '/api/v1/eventRegistrations/'.self::NO_SHOW.'/excuseNoShow', 200, self::excusedRegistration());
        $this->api->fallback('POST', '/api/v1/registrationBlocks/'.self::BLOCK.'/end', 200, self::endedBlock());
        $sent = ['reason' => 'Their car broke down.', 'noShowAppealId' => self::APPEAL, 'grantsAppeal' => '1', 'etag' => '"r0a0b0c0d0e0f00112233445566778899"'];

        foreach ([
            ['POST', self::PAGE.'/decline', ['reason' => 'Late again.', 'etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('e', 32)]],
            ['PUT', '/admin/noShows/registrations/'.self::NO_SHOW.'/excuse', $sent],
            ['PUT', '/admin/noShows/'.self::BLOCK.'/end', $sent],
        ] as [$method, $path, $body]) {
            $this->assertSame($opened, $this->from($opened)->{strtolower($method)}($path, $body)->headers->get('Location'), "{$method} {$path} comes back to the page as it was opened.");
        }

        $declined = $this->api->callsTo('POST', self::API_APPEAL.'/decline');
        $this->assertCount(1, $declined);
        $this->assertSame([str_repeat('e', 32), '"r0a0b0c0d0e0f00112233445566778899"', ['reason' => 'Late again.']], [$declined[0]['headers']['Idempotency-Key'], $declined[0]['headers']['If-Match'], $declined[0]['body']]);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.self::NO_SHOW.'/excuseNoShow'));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/registrationBlocks/'.self::BLOCK.'/end'));
    }

    public function test_a_press_the_person_may_not_make_is_refused_before_anything_is_sent_and_drawn_for_them(): void
    {
        $this->holding(PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView);
        $page = 'http://localhost'.self::PAGE;
        $sent = ['reason' => 'Their car broke down.', 'noShowAppealId' => self::APPEAL, 'grantsAppeal' => '1', 'etag' => '"r0a0b0c0d0e0f00112233445566778899"'];

        $drawn = [];
        foreach ([
            'decline' => ['POST', self::PAGE.'/decline', ['reason' => 'Late.', 'etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('e', 32)], 'appealActs'],
            'end block' => ['PUT', '/admin/noShows/'.self::BLOCK.'/end', $sent, 'appealActs'],
            'excuse' => ['PUT', '/admin/noShows/registrations/'.self::NO_SHOW.'/excuse', $sent, 'appealActs'],
        ] as $press => [$method, $path, $body, $part]) {
            $this->from($page)->{strtolower($method)}($path, $body)->assertRedirect($page);
            $this->scriptAppeal(self::appeal());
            $drawn[$press] = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), $part);
        }

        foreach ($drawn as $press => $html) {
            $this->assertStringContainsString(NoPermission::WORDS, $html, "{$press}: its refusal is drawn for the person.");
            $this->assertStringContainsString('data-mh-notice', $html, "{$press}: a head act's refusal is the page's notice, under the head that stays in view.");
        }
        $this->assertSame([], $this->api->callsTo('POST', self::API_APPEAL.'/decline'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/registrationBlocks/'.self::BLOCK.'/end'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.self::NO_SHOW.'/excuseNoShow'));
    }

    /**
     * Script the page's reads: the appeal, the person's no-shows and blocks, and the registration and the
     * block Excuse and End block carry the version tags of.
     *
     * @param  array<string, mixed>  $appeal  The appeal as the API answers it.
     */
    private function scriptAppeal(array $appeal): void
    {
        $this->api->respond('GET', self::API_APPEAL, 200, $appeal);
        $this->api->respond('GET', '/api/v1/people/'.self::PERSON.'/noShows', 200, A::list([self::noShow(['appeal' => ['id' => self::APPEAL, 'etag' => '"r43b818c843acb011d0606f455de827a1"', 'status' => $appeal['status']]])]));
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, A::list([self::block()]));
        $this->api->fallback('GET', '/api/v1/eventRegistrations/'.self::NO_SHOW, 200, self::excusedRegistration());
        $this->api->fallback('GET', '/api/v1/registrationBlocks/'.self::BLOCK, 200, self::block());
    }

    /**
     * An appeal as readNoShowAppeal answers it: by default one that waits, whose no-show called for a
     * block that holds.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function appeal(array $fields = []): array
    {
        return [
            'id' => self::APPEAL,
            'etag' => '"r43b818c843acb011d0606f455de827a1"', 'person' => ['id' => self::PERSON, 'etag' => '"raf94bb2cf76a1d1f26540a69398e13d7"', 'name' => 'Sample Appealing'],
            'registration' => ['id' => self::NO_SHOW, 'etag' => '"r9d1b3240a8235544491890305eb342d0"', 'event' => ['id' => self::EVENT, 'etag' => '"r0dd0b109d8b55ee328c02307bf7ab2ec"', 'name' => 'Laser basics'], 'endsOn' => (new \DateTimeImmutable('-3 days'))->format('Y-m-d')],
            'status' => 'pending', 'reason' => 'My car broke down on the way.', 'appealedAt' => self::at('-1 day'),
            'declinedBy' => null, 'declinedAt' => null, 'declineReason' => null, 'block' => ['id' => self::BLOCK, 'etag' => '"r9dbdb83f517a1a0f887fef37b3320516"', 'status' => 'active'], ...$fields,
        ];
    }

    /**
     * A no-show as the person's history answers it, which called for the block.
     *
     * @param  array<string, mixed>  $noShow  Fields of its standing in place of the defaults.
     * @param  string  $registrationId  Its registration.
     * @return array<string, mixed>
     */
    private static function noShow(array $noShow = [], string $registrationId = self::NO_SHOW): array
    {
        return [
            'etag' => '"rcbf06270196a96df08857b7d5b672848"',
            'registration' => ['id' => $registrationId, 'etag' => '"r08180b4e42774d5974ec2e2d7e7f825c"', 'event' => ['id' => self::EVENT, 'etag' => '"r0dd0b109d8b55ee328c02307bf7ab2ec"', 'name' => 'Laser basics'], 'endsOn' => (new \DateTimeImmutable('-3 days'))->format('Y-m-d')],
            'noShow' => ['counts' => true, 'step' => 2, 'acknowledgedAt' => null, 'excusedAt' => null, 'appealUntil' => self::at('+4 days'), 'appeal' => null, ...$noShow],
            'noShowExcuse' => null,
            'block' => ['id' => self::BLOCK, 'etag' => '"r9dbdb83f517a1a0f887fef37b3320516"', 'status' => 'active'],
        ];
    }

    /**
     * The block the no-show called for, as the list of blocks answers it: one that holds.
     *
     * @return array<string, mixed>
     */
    private static function block(): array
    {
        return [
            'id' => self::BLOCK,
            'etag' => '"r9dbdb83f517a1a0f887fef37b3320516"', 'person' => ['id' => self::PERSON, 'etag' => '"raf94bb2cf76a1d1f26540a69398e13d7"', 'name' => 'Sample Appealing'], 'status' => 'active',
            'registration' => ['id' => self::NO_SHOW, 'etag' => '"r9d1b3240a8235544491890305eb342d0"', 'event' => ['id' => self::EVENT, 'etag' => '"r0dd0b109d8b55ee328c02307bf7ab2ec"', 'name' => 'Laser basics'], 'endsOn' => (new \DateTimeImmutable('-3 days'))->format('Y-m-d')],
            'noShowCount' => 2, 'days' => 30, 'startsAt' => self::at('-2 days'), 'endsAt' => self::at('+28 days'),
            'decidedBy' => A::personSummary('board', 'Sample Board'), 'decidedAt' => self::at('-2 days'), 'declineReason' => null, 'endedBy' => null, 'endReason' => null,
        ];
    }

    /**
     * The block, ended, as endRegistrationBlock answers it.
     *
     * @return array<string, mixed>
     */
    private static function endedBlock(): array
    {
        return ['status' => 'ended', 'endedBy' => A::personSummary('board', 'Sample Board'), 'endReason' => 'Their car broke down.'] + self::block();
    }

    /**
     * The no-show's registration, excused, as excuseNoShow answers it.
     *
     * @return array<string, mixed>
     */
    private static function excusedRegistration(): array
    {
        return [
            'id' => self::NO_SHOW,
            'etag' => '"r9d1b3240a8235544491890305eb342d0"', 'event' => ['id' => self::EVENT, 'etag' => '"r0dd0b109d8b55ee328c02307bf7ab2ec"', 'name' => 'Laser basics'],
            'person' => ['id' => self::PERSON, 'etag' => '"raf94bb2cf76a1d1f26540a69398e13d7"', 'name' => 'Sample Appealing'], 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => ['amount' => 0, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'eventStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [],
            'noShow' => ['counts' => false, 'step' => null, 'acknowledgedAt' => null, 'excusedAt' => self::at('-1 minute')], 'classReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => 'noShow', 'completedAt' => null, 'notCompletedAt' => null,
        ];
    }
}
