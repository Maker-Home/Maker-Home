<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Home\AcknowledgeNoShow;
use App\Http\Controllers\Portal\NoShows\NoShowAppealForm;
use App\Http\Controllers\Portal\Registrations\RegistrationsReader;
use App\Http\Controllers\Portal\Registrations\ShowChildRegistrations;
use App\Http\Middleware\RespondToModal;
use App\Support\Portal\PortalRefusals;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * A guardian's page of their child's registrations (docs/design.md POR-8, EVT-22), with the client faked:
 * drawn from the list the server answers for the child's id, what is coming up and the past and canceled
 * ones, with no cancel and no new pass; Appeal under the child's no-show, whose modal comes back to the
 * page and redraws its registrations; Acknowledge on the warning of a missed class, in place; a person who
 * is not the caller's child (a guardian of another child, the child themselves) answered as not found with
 * the list not asked, and one the server no longer lets the guardian read answered the same way; what is
 * still to sign for the child, as each registration's `toSign` names it, with Sign for {child}, whose
 * page comes back to the child's registrations, and nothing where the server names nothing or tells nothing; and the ways to the page, from the child's
 * page and from My registrations, drawn only for a guardian.
 */
final class ChildRegistrationsTest extends PortalTestCase
{
    /** The child's name, as the guardian's record names them. */
    private const string CHILD = 'Sample Child';

    /** The person stands on no waiting list and has nothing coming up of their own. */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));
    }

    public function test_the_page_draws_the_childs_registrations_from_the_list_for_the_childs_id(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->respond('GET', '/api/v1/people/'.$child.'/registrations', 200, A::list([
            self::registration('coming', 'A coming class', ['sessionStartsAt' => self::at('+5 days'), 'mayCancel' => true, 'passIssuedAt' => A::MOMENT]),
            self::registration('missed', 'A missed class', self::noShow()),
            self::registration('dropped', 'A dropped class', ['state' => 'canceled', 'canceledAt' => A::MOMENT]),
        ], 'nextPage'));

        $response = $this->get('/portal/profile/children/'.$child.'/registrations');

        self::assertPortalPage($response);
        $html = (string) $response->getContent();
        $part = InPlace::part($html, ShowChildRegistrations::LIST);
        $this->assertStringContainsString('<h1 class="page-title">Sample Child&#039;s registrations</h1>', $html);
        $this->assertStringContainsString('href="http://localhost/portal/profile/children/'.$child.'"', $html);
        $this->assertMatchesRegularExpression('#Upcoming.*A coming class.*Registered.*Past and canceled.*A missed class.*No-show.*A dropped class.*Canceled.*cursor=nextPage#s', $part);
        $this->assertSame(1, substr_count($part, '>A coming class</a>'), 'A registration coming up is not listed again under the past.');
        $this->assertStringNotContainsString('Cancel my registration', $part);
        $this->assertStringNotContainsString('/cancellation', $part);
        $this->assertStringNotContainsString('data-testid="newPass', $part);
        $this->assertSame(RegistrationsReader::PAGE, (int) $this->api->callsTo('GET', '/api/v1/people/'.$child.'/registrations')[0]['query']['limit']);
    }

    public function test_the_bar_draws_attendance_and_sort_and_sends_them_for_the_child_alone(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/registrations', 200, A::list([]));
        $page = '/portal/profile/children/'.$child.'/registrations';

        $bare = (string) $this->get($page)->assertOk()->getContent();
        $set = (string) $this->get($page.'?attendance=noShow&sort=-createdAt')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="pill-attendance".*?<summary class="btn mh-btn--soft mh-pill">Attendance<#s', $bare);
        $this->assertStringContainsString('data-testid="sort"', $bare);
        $this->assertStringContainsString('>Attendance: No-show<', $set);
        $this->assertStringContainsString('Nothing in this list.', $set);
        $this->assertSame(['attendance' => 'noShow', 'sort' => '-createdAt', 'limit' => (string) RegistrationsReader::PAGE, 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/people/'.$child.'/registrations')[1]['query']);
        $this->assertStringContainsString('href="http://localhost'.$page.'?sort=-createdAt" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $set, 'Clear all keeps the child, whom the path names, and the order.');
        $this->get($page.'?personId='.A::id('other'))->assertStatus(303)->assertRedirect('http://localhost'.$page);
    }

    public function test_a_coming_registration_with_something_left_to_sign_says_so_with_sign_for_the_child_and_one_with_nothing_left_says_nothing(): void
    {
        $child = $this->signInAsGuardian();
        $left = [['documentId' => A::id('release'), 'versionNumber' => 4, 'title' => 'Shop liability waiver'], ['documentId' => A::id('laserRules'), 'versionNumber' => 2, 'title' => 'Laser safety rules']];
        $this->api->respond('GET', '/api/v1/people/'.$child.'/registrations', 200, A::list([
            self::registration('coming', 'A coming class', ['sessionStartsAt' => self::at('+5 days'), 'toSign' => $left]),
            self::registration('signed', 'A signed class', ['sessionStartsAt' => self::at('+6 days'), 'toSign' => []]),
            self::registration('dropped', 'A dropped class', ['state' => 'canceled', 'canceledAt' => A::MOMENT, 'sessionStartsAt' => self::at('+7 days'), 'toSign' => []]),
        ]));

        $part = InPlace::part((string) $this->get('/portal/profile/children/'.$child.'/registrations')->assertOk()->getContent(), ShowChildRegistrations::LIST);

        $this->assertInOrder($part, ['A coming class', 'data-testid="childStillToSign"', 'Still to sign:',
            'Shop liability waiver', '<a href="/portal/profile/children/'.$child.'/agreements/'.A::id('release').'/versions/4?from=registrations">Sign for '.self::CHILD,
            'Laser safety rules', '<a href="/portal/profile/children/'.$child.'/agreements/'.A::id('laserRules').'/versions/2?from=registrations">Sign for '.self::CHILD,
            'A signed class', 'Past and canceled', 'A dropped class']);
        $this->assertSame(1, substr_count($part, 'data-testid="childStillToSign"'), 'A registration with nothing left, and a canceled one, say nothing of signing.');
        $this->assertSame(2, substr_count($part, 'data-testid="childStillToSignItem"'));
    }

    public function test_a_childs_registration_lists_its_classs_links_after_the_programs_documents_and_one_not_given_them_none(): void
    {
        $child = $this->signInAsGuardian();
        $handout = ['id' => A::id('handout'), 'etag' => '"r2651627d33251f3497a575f4bac93c51"', 'title' => 'Laser handout', 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => false, 'linkUrl' => null];
        $this->api->respond('GET', '/api/v1/people/'.$child.'/registrations', 200, A::list([
            self::registration('coming', 'A coming class', ['sessionStartsAt' => self::at('+5 days'), 'documents' => [$handout], 'programLinks' => [['title' => 'Laser primer', 'url' => 'https://wiki.example.org/laser', 'description' => '']], 'links' => [['title' => 'Laser slides', 'url' => 'https://slides.example.org/laser', 'description' => '']]]),
            self::registration('past', 'A past class', ['documents' => [], 'links' => [['title' => 'Laser video', 'url' => 'https://video.example.org/laser', 'description' => '']]]),
            self::registration('untold', 'An untold class', ['sessionStartsAt' => self::at('+6 days'), 'documents' => [$handout]]),
        ]));

        $part = InPlace::part((string) $this->get('/portal/profile/children/'.$child.'/registrations')->assertOk()->getContent(), ShowChildRegistrations::LIST);

        $this->assertInOrder($part, ['A coming class', 'data-testid="registrationDocuments"', '>Laser handout</a>', 'data-testid="registrationDocumentsProgramLink">Laser primer</a>',
            '<a href="https://slides.example.org/laser" target="_blank" rel="noopener noreferrer" data-testid="registrationDocumentsClassLink">Laser slides</a> <span class="text-secondary small" data-testid="externalLinkHost">slides.example.org, opens in a new tab</span>',
            'An untold class', 'Past and canceled', 'A past class',
            '<a href="https://video.example.org/laser" target="_blank" rel="noopener noreferrer" data-testid="registrationDocumentsClassLink">Laser video</a>']);
        $this->assertSame(2, substr_count($part, 'data-testid="registrationDocumentsClassLink"'), 'A registration the server gives no links draws none.');
    }

    public function test_a_class_under_way_that_has_not_ended_still_shows_what_is_left_to_sign_among_the_past(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->respond('GET', '/api/v1/people/'.$child.'/registrations', 200, A::list([
            self::registration('underWay', 'A class under way', ['sessionStartsAt' => self::at('-8 days'), 'toSign' => [['documentId' => A::id('laserRules'), 'versionNumber' => 2, 'title' => 'Laser safety rules']]]),
            self::registration('signed', 'A signed class', ['sessionStartsAt' => self::at('-8 days'), 'toSign' => []]),
            self::registration('untold', 'An untold class', ['sessionStartsAt' => self::at('-8 days'), 'toSign' => null]),
        ]));

        $part = InPlace::part((string) $this->get('/portal/profile/children/'.$child.'/registrations')->assertOk()->getContent(), ShowChildRegistrations::LIST);

        $this->assertInOrder($part, ['Past and canceled', 'A class under way', 'data-testid="earlierStillToSign"', 'Still to sign:', 'Laser safety rules',
            '<a href="/portal/profile/children/'.$child.'/agreements/'.A::id('laserRules').'/versions/2?from=registrations">Sign for '.self::CHILD, 'A signed class', 'An untold class']);
        $this->assertSame(1, substr_count($part, 'data-testid="earlierStillToSign"'), 'An empty list and null draw nothing.');
    }

    public function test_a_registration_the_server_tells_nothing_of_what_is_left_to_sign_marks_nothing(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->respond('GET', '/api/v1/people/'.$child.'/registrations', 200, A::list([
            self::registration('coming', 'A coming class', ['sessionStartsAt' => self::at('+5 days'), 'toSign' => null]),
        ]));

        $part = InPlace::part((string) $this->get('/portal/profile/children/'.$child.'/registrations')->assertOk()->getContent(), ShowChildRegistrations::LIST);

        $this->assertStringContainsString('A coming class', $part);
        $this->assertStringNotContainsString('Still to sign', $part);
        $this->assertStringNotContainsString('Sign for', $part);
    }

    public function test_appeal_opens_the_modal_on_the_childs_no_show_and_its_send_redraws_the_registrations(): void
    {
        $child = $this->signInAsGuardian();
        $page = '/portal/profile/children/'.$child.'/registrations';
        $this->api->respond('GET', '/api/v1/people/'.$child.'/registrations', 200, A::list([self::registration('missed', 'A missed class', self::noShow())]));
        $part = InPlace::part((string) $this->get($page)->assertOk()->getContent(), ShowChildRegistrations::LIST);
        $modal = '/portal/no-shows/'.A::id('missed').'/appeal?from=child&amp;personId='.$child;
        $this->assertStringContainsString('href="http://localhost'.$modal.'" data-mh-modal="" data-mh-target="'.ShowChildRegistrations::LIST.'" data-testid="earlierAppeal">Appeal</a>', $part);

        $this->api->respond('GET', '/api/v1/registrations/'.A::id('missed'), 200, self::registration('missed', 'A missed class', self::noShow()));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('missedEvent'), 200, C::given(C::session('missedEvent', 'A missed class', self::ended())));
        $this->get(html_entity_decode($modal))->assertOk()->assertSee('href="http://localhost'.$page.'" data-mh-modal-close>Cancel</a>', false)
            ->assertSee('name="'.NoShowAppealForm::PERSON.'" value="'.$child.'"', false);
        $this->api->respond('POST', '/api/v1/registrations/'.A::id('missed').'/noShowAppeals', 201, self::appeal());

        $this->call('POST', '/portal/no-shows/'.A::id('missed').'/appeal', ['reason' => 'They were sick.', 'idempotencyKey' => str_repeat('a', 32), 'from' => 'child', 'personId' => $child], [], [], InPlace::fromModal(url($page)))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url($page));

        $this->assertSame(['reason' => 'They were sick.'], $this->api->callsTo('POST', '/api/v1/registrations/'.A::id('missed').'/noShowAppeals')[0]['body']);
        $this->drawAfresh();
        $this->signInAsGuardian();
        $this->api->respond('GET', '/api/v1/people/'.$child.'/registrations', 200, A::list([self::registration('missed', 'A missed class', self::noShow(['appeal' => ['id' => A::id('appeal'), 'etag' => '"ra269504529a821c3ffbeefa9521ccbfc"', 'status' => 'pending']]))]));
        $html = (string) $this->get($page, InPlace::read(ShowChildRegistrations::LIST))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="earlierAppealStatus">Appeal sent</span>', InPlace::part($html, ShowChildRegistrations::LIST));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.e(NoShowAppealForm::DONE).'</div>', $html);
    }

    public function test_a_refused_appeal_is_said_in_the_modal_in_the_servers_words_with_the_reason_kept(): void
    {
        $child = $this->signInAsGuardian();
        $page = '/portal/profile/children/'.$child.'/registrations';
        $modal = '/portal/no-shows/'.A::id('missed').'/appeal?from=child&personId='.$child;
        $this->api->respond('POST', '/api/v1/registrations/'.A::id('missed').'/noShowAppeals', 409, A::refusal('appealClosed', 'You can\'t appeal this no-show any more. The last day was Friday, December 18.'));

        $this->call('POST', '/portal/no-shows/'.A::id('missed').'/appeal', ['reason' => 'They were sick.', 'idempotencyKey' => str_repeat('a', 32), 'from' => 'child', 'personId' => $child], [], [], InPlace::fromModal(url($page)))
            ->assertRedirect(url($modal));

        $this->api->respond('GET', '/api/v1/registrations/'.A::id('missed'), 200, self::registration('missed', 'A missed class', self::noShow()));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('missedEvent'), 200, C::given(C::session('missedEvent', 'A missed class', self::ended())));
        $html = (string) $this->get($modal)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-mh-modal-refusal.*?You can&\#039;t appeal this no-show any more\. The last day was Friday, December 18\.#s', $html);
        $this->assertStringContainsString('>They were sick.</textarea>', $html);
        $this->assertStringContainsString('name="'.NoShowAppealForm::PERSON.'" value="'.$child.'"', $html);
        $this->assertStringContainsString('href="http://localhost'.$page.'" data-mh-modal-close>Cancel</a>', $html);
    }

    public function test_acknowledge_on_the_childs_warning_acts_in_place_and_redraws_the_registrations(): void
    {
        $child = $this->signInAsGuardian();
        $page = '/portal/profile/children/'.$child.'/registrations';
        $missed = self::registration('missed', 'A missed class', self::noShow());
        $this->api->respond('GET', '/api/v1/people/'.$child.'/registrations', 200, A::list([
            $missed,
            self::registration('again', 'A class missed again', self::noShow(['step' => 2])),
        ]));
        $part = InPlace::part((string) $this->get($page)->assertOk()->getContent(), ShowChildRegistrations::LIST);
        $action = 'http://localhost'.$page.'/'.A::id('missed').'/no-show-acknowledgment';
        $this->assertStringContainsString('action="'.$action.'" class="mt-1" data-mh-target="'.ShowChildRegistrations::LIST.'"', $part);
        $this->assertSame(1, substr_count($part, 'data-testid="earlierAcknowledge"'), 'Only the first missed class is a warning to acknowledge.');
        $acknowledged = self::registration('missed', 'A missed class', self::noShow(['acknowledgedAt' => A::MOMENT]));
        $this->api->respond('POST', '/api/v1/registrations/'.A::id('missed').'/acknowledgeNoShow', 200, $acknowledged);

        $rowTag = $missed['etag'];
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($rowTag).'">', $part, 'Acknowledge carries the tag of the registration\'s row of the list.');
        $this->call('PUT', $action, ['etag' => $rowTag], [], [], InPlace::pressed(ShowChildRegistrations::LIST, url($page)))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url($page));

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/registrations/'.A::id('missed').'/acknowledgeNoShow'));
        $this->assertSame($rowTag, $this->api->callsTo('POST', '/api/v1/registrations/'.A::id('missed').'/acknowledgeNoShow')[0]['headers']['If-Match'] ?? null);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/registrations/'.A::id('missed')), 'No registration is read for its tag.');
        $this->drawAfresh();
        $this->signInAsGuardian();
        $this->api->respond('GET', '/api/v1/people/'.$child.'/registrations', 200, A::list([$acknowledged]));
        $html = (string) $this->get($page, InPlace::read(ShowChildRegistrations::LIST))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="earlierAcknowledge"', InPlace::part($html, ShowChildRegistrations::LIST));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.e(AcknowledgeNoShow::DONE).'</div>', $html);
    }

    public function test_a_refused_acknowledge_is_said_under_its_row_and_the_warning_stays_to_acknowledge(): void
    {
        $child = $this->signInAsGuardian();
        $page = '/portal/profile/children/'.$child.'/registrations';
        $missed = self::registration('missed', 'A missed class', self::noShow());
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/registrations', 200, A::list([$missed]));
        $this->api->respond('POST', '/api/v1/registrations/'.A::id('missed').'/acknowledgeNoShow', 422, A::refusal('notANoShow', 'This class is no longer marked as missed, so there is nothing to acknowledge.'));
        $action = 'http://localhost'.$page.'/'.A::id('missed').'/no-show-acknowledgment';

        $this->call('PUT', $action, ['etag' => $missed['etag']], [], [], InPlace::pressed(ShowChildRegistrations::LIST, url($page)))
            ->assertStatus(303)->assertRedirect(url($page));

        $html = (string) $this->get($page, InPlace::read(ShowChildRegistrations::LIST))->assertOk()->getContent();
        $part = InPlace::part($html, ShowChildRegistrations::LIST);
        $this->assertMatchesRegularExpression('#A missed class.*?data-testid="earlierAcknowledge">Acknowledge</button>.*?data-testid="earlierAcknowledgeRefused".*?This class is no longer marked as missed, so there is nothing to acknowledge\.#s', $part);
        $this->assertStringNotContainsString('data-mh-notice data-testid="done"', $html);
    }

    public function test_a_person_who_is_not_the_callers_child_is_refused_and_their_list_is_not_asked(): void
    {
        $this->signInAsGuardian();
        $other = A::id('otherChild');

        $page = $this->get('/portal/profile/children/'.$other.'/registrations');

        self::assertPortalPage($page, 403);
        $page->assertSee(PortalRefusals::NOT_REACHED);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$other.'/registrations'));
    }

    public function test_the_child_themselves_is_refused_on_the_guardians_page_of_their_registrations(): void
    {
        $this->signInAsMember(['displayName' => self::CHILD]);

        $page = $this->get('/portal/profile/children/'.$this->personId.'/registrations');

        self::assertPortalPage($page, 403);
        $page->assertSee(PortalRefusals::NOT_REACHED);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/registrations'));
    }

    public function test_a_child_the_server_no_longer_lets_the_guardian_read_is_refused_with_nothing_of_them(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->respond('GET', '/api/v1/people/'.$child.'/registrations', 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'events.registration.view'));

        $page = $this->get('/portal/profile/children/'.$child.'/registrations');

        self::assertPortalPage($page, 403);
        $page->assertSee(PortalRefusals::NOT_REACHED);
        $page->assertDontSee(self::CHILD);
    }

    public function test_the_child_page_and_my_registrations_lead_to_the_page_for_a_guardian_and_not_for_a_person_with_no_children(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->fallback('GET', '/api/v1/people/'.$child, 200, self::personResponse($child, ['displayName' => self::CHILD]));
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/certificationHoldings', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));
        $link = 'href="http://localhost/portal/profile/children/'.$child.'/registrations"';

        $this->get('/portal/profile/children/'.$child)->assertOk()->assertSee($link.' data-testid="childRegistrations">See their registrations</a>', false);
        $this->get('/portal/registrations')->assertOk()->assertSee('Your children\'s registrations:', false)
            ->assertSee($link.' data-testid="childRegistrationsLink">'.self::CHILD.'</a>', false);

        $this->drawAfresh();
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));
        $this->get('/portal/registrations')->assertOk()->assertDontSee('data-testid="childrenRegistrations"', false)->assertDontSee('/registrations" data-testid="childRegistrationsLink"', false);
    }

    public function test_the_page_leaves_out_no_control_for_want_of_a_permission(): void
    {
        $child = A::id('child');
        $this->assertControlsDisabledNotLeftOut('/portal/profile/children/'.$child.'/registrations', [], function () use ($child): void {
            $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['guardianOf' => [A::personSummary('child', self::CHILD)]]));
            $this->api->respond('GET', '/api/v1/people/'.$child.'/registrations', 200, A::list([self::registration('missed', 'A missed class', self::noShow())]));
        });
    }

    /**
     * Assert that the parts are in the page in this order.
     *
     * @param  string  $html  The page.
     * @param  list<string>  $parts  The parts, in order.
     */
    private function assertInOrder(string $html, array $parts): void
    {
        $at = 0;
        foreach ($parts as $part) {
            $found = strpos($html, $part, $at);
            $this->assertNotFalse($found, 'In order: '.$part);
            $at = $found + strlen($part);
        }
    }

    /**
     * Sign a member in whose own record names one child.
     *
     * @return string The child's id.
     */
    private function signInAsGuardian(): string
    {
        $guardianOf = ['guardianOf' => [A::personSummary('child', self::CHILD)]];
        $this->signInAsMember($guardianOf);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, $guardianOf));

        return A::id('child');
    }

    /**
     * A moment some time from now, as the API writes one.
     *
     * @param  string  $relative  How far from now, as PHP reads it.
     */
    private static function at(string $relative): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify($relative)->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * When the missed class met: three days ago.
     */
    private static function ended(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-3 days')->setTime(18, 0);
    }

    /**
     * The fields of a missed class: a no-show that counts as the warning, whose appeals close in four days,
     * with no appeal on file.
     *
     * @param  array<string, mixed>  $noShow  Fields of its no-show in place of the defaults.
     * @return array<string, mixed>
     */
    private static function noShow(array $noShow = []): array
    {
        return [
            'attendance' => 'noShow', 'sessionStartsAt' => self::ended()->modify('-2 hours')->format('Y-m-d\TH:i:s\Z'),
            'noShow' => ['counts' => true, 'step' => 1, 'acknowledgedAt' => null, 'excusedAt' => null, 'appealUntil' => self::at('+4 days'), 'appeal' => null, ...$noShow],
        ];
    }

    /**
     * One of the child's registrations as the server answers it to their guardian.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its session's title.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function registration(string $word, string $title, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r'.md5($word.json_encode($fields)).'"', 'session' => ['id' => A::id($word.'Event'), 'etag' => '"r7d8a12791e650b2ee9694b8991563a2b"', 'name' => $title],
            'person' => A::personSummary('child', self::CHILD), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => ['amount' => 0, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false,
            'sessionStartsAt' => self::at('-10 days'), 'mayCancelUntil' => self::at('-10 days'), 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [],
            'noShow' => null, 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
            ...$fields,
        ];
    }

    /**
     * The appeal as appealNoShow answers it to the guardian.
     *
     * @return array<string, mixed>
     */
    private static function appeal(): array
    {
        return [
            'id' => A::id('appeal'),
            'etag' => '"ra269504529a821c3ffbeefa9521ccbfc"', 'person' => A::personSummary('child', self::CHILD),
            'registration' => ['id' => A::id('missed'), 'etag' => '"r4511225180027d482ec12dbb4888afa8"', 'session' => ['id' => A::id('missedEvent'), 'etag' => '"rb4836337bc6e7bba4a355548278481ef"', 'name' => 'A missed class'], 'endsOn' => self::ended()->format('Y-m-d')],
            'status' => 'pending', 'reason' => 'They were sick.', 'appealedAt' => A::MOMENT, 'declinedBy' => null, 'declinedAt' => null, 'declineReason' => null,
        ];
    }
}
