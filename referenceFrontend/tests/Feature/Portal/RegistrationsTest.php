<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Registrations\Cancellations;
use App\Http\Controllers\Portal\Registrations\RegistrationsReader;
use App\Http\Controllers\Portal\Registrations\ShowRegistrations;
use App\Http\Controllers\Public\Sessions\MemberSide;
use App\Http\Middleware\RespondToModal;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * The member's page of their registrations and the card "Yours" on their home (docs/design.md POR-8,
 * EVT-7): what is coming up first, from the sessions the server lists as theirs, each with when and where,
 * how it stands and a cancel box that says first what is given back; a registration being paid with no
 * cancel; one the server says may be canceled no more saying it is too late, with no cancel; then the past and canceled ones as the server lists them; one menu entry; canceling from the
 * page; and the card with the next two and the way to the page, drawn only where there is something.
 * A registration says what it rests on and what depends on it, and the cancel of one that others rest on
 * warns, names them, sends that they are canceled too, and comes back with the warning where the server
 * refuses a cancel that did not say so (CERT-5). A cancel acts in place, redrawing what is coming up and
 * the past and canceled ones, with its refusal inside what is coming up.
 */
final class RegistrationsTest extends PortalTestCase
{
    /**
     * The person stands on no waiting list, unless a test says otherwise.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));
    }

    public function test_the_page_lists_what_is_coming_with_a_cancel_box_that_says_what_is_given_back_then_the_past_and_canceled(): void
    {
        $this->signInAsMember();
        $this->scriptComing();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            self::registration('coming', 'Coming class', 'confirmed'),
            self::registration('old', 'An old class', 'confirmed'),
            self::registration('dropped', 'A dropped class', 'canceled'),
        ], 'nextPage'));

        $response = $this->get('/portal/registrations')->assertOk();
        $html = (string) $response->getContent();

        $this->assertInOrder($html, [
            '<h1 class="page-title">My registrations</h1>',
            'Upcoming', 'Coming class', 'Area one', 'Registered', 'Cancel my registration',
            'action="http://localhost/portal/registrations/'.A::id('coming').'/cancellation"', 'name="idempotencyKey" value="',
            'Your seat is released, and everything you paid is refunded to the payment method you used. What cannot go back that way is added to your credit.',
            'Paid class', MemberSide::PAYING_WORDS,
            'Past and canceled', 'An old class', 'Registered', 'A dropped class', 'Canceled', 'cursor=nextPage',
        ]);
        $this->assertSame(1, substr_count($html, '>Coming class</a>'), 'A registration coming up is not listed again under the past.');
        $this->assertSame(1, substr_count($html, '>Cancel my registration</summary>'), 'A registration being paid offers no cancel.');
        $calls = $this->api->callsTo('GET', '/api/v1/sessions');
        $this->assertSame('true', $calls[count($calls) - 1]['query']['mine']);
        $this->assertSame('true', $calls[count($calls) - 1]['query']['coming']);
    }

    public function test_a_document_that_is_a_link_is_listed_on_a_registration_as_a_link_that_opens_in_a_new_tab(): void
    {
        $this->signInAsMember();
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $video = ['id' => A::id('laserVideo'), 'etag' => '"r7a2b3c4d5e6f708192a3b4c5d6e7f809"', 'title' => 'Laser basics video', 'description' => '', 'version' => 1, 'bodyFormat' => 'link', 'mustBeSigned' => false, 'linkUrl' => 'https://video.example.org/laser'];
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([C::session('comingEvent', 'Coming class', $starts, ['etag' => '"r0bd3a7035dd1756929184056c6fb6a0a"', 'documents' => [$video], 'priceFor' => 'member', 'started' => false,
            'yours' => ['registration' => C::yoursRegistration(A::id('coming'), mayCancel: false), 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false]])]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            self::registration('coming', 'Coming class', 'confirmed'),
            ['documents' => [$video]] + self::registration('old', 'An old class', 'confirmed'),
        ]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $link = '<a href="https://video.example.org/laser" target="_blank" rel="noopener noreferrer" data-testid="registrationDocumentsLink">Laser basics video</a> <span class="text-secondary small" data-testid="externalLinkHost">video.example.org, opens in a new tab</span>';
        $this->assertStringContainsString($link, InPlace::part($html, 'comingList'));
        $this->assertStringContainsString($link, InPlace::part($html, 'earlierList'));
        $this->assertStringNotContainsString('/portal/documents/'.A::id('laserVideo'), $html);
    }

    public function test_a_registration_the_person_may_write_about_offers_message_the_instructor_first_and_one_whose_time_has_passed_says_so(): void
    {
        $this->signInAsMember();
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([C::session('comingEvent', 'Coming class', $starts, ['etag' => '"r0bd3a7035dd1756929184056c6fb6a0a"', 'priceFor' => 'member', 'started' => false,
            'yours' => ['registration' => ['mayMessage' => true, 'messageCount' => 2] + C::yoursRegistration(A::id('coming'), mayCancel: false), 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false]])]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            ['mayMessageUntil' => '2020-01-15T09:30:00Z'] + self::registration('old', 'An old class', 'confirmed'),
        ]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/portal/registrations/'.A::id('coming').'/messages" data-mh-modal="" data-mh-target="comingList earlierList" data-testid="messageInstructor">Message the instructor (2)</a>', InPlace::part($html, 'comingList'));
        $this->assertStringContainsString('Messages closed Wed 15 Jan.', InPlace::part($html, 'earlierList'));
    }

    public function test_a_registration_whose_event_lists_store_items_has_store_items_to_the_store_kept_to_it_and_one_with_none_has_none(): void
    {
        $this->signInAsMember();
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $yours = ['registration' => C::yoursRegistration(A::id('coming'), mayCancel: false), 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false];
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([C::session('comingEvent', 'Coming class', $starts, ['etag' => '"r17c2e80845dc39ce8764276dc5e3d656"', 'priceFor' => 'member', 'started' => false, 'itemIds' => [A::id('blades')], 'yours' => $yours])]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            self::registration('coming', 'Coming class', 'confirmed'),
            ['itemIds' => [A::id('blades')], 'program' => ['id' => A::id('oldProgram'), 'etag' => '"r2d0c1e6f3a4b5c6d7e8f9a0b1c2d3e4f"', 'name' => 'An old class']] + self::registration('old', 'An old class', 'confirmed'),
            ['itemIds' => [], 'program' => ['id' => A::id('plainProgram'), 'etag' => '"r3e1d2f7a4b5c6d7e8f9a0b1c2d3e4f5a"', 'name' => 'A plain class']] + self::registration('plain', 'A plain class', 'confirmed'),
        ]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertStringContainsString('href="'.url('/portal/store').'?programId='.A::id('program').'"', InPlace::part($html, 'comingList'));
        $earlier = InPlace::part($html, 'earlierList');
        $this->assertSame(1, substr_count($earlier, 'data-testid="storeItems"'), 'Only the registration whose session lists an item has Store items.');
        $this->assertMatchesRegularExpression('#An old class.*data-testid="storeItems".*A plain class#s', $earlier);
        $this->assertStringContainsString('href="'.url('/portal/store').'?programId='.A::id('oldProgram').'"', $earlier);
    }

    public function test_a_registration_lists_its_classs_links_after_the_programs_documents_and_one_not_given_them_none(): void
    {
        $this->signInAsMember();
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $handout = ['id' => A::id('handout'), 'etag' => '"r2651627d33251f3497a575f4bac93c51"', 'title' => 'Laser handout', 'description' => '', 'version' => 1, 'bodyFormat' => 'link', 'mustBeSigned' => false, 'linkUrl' => null];
        $yours = ['registration' => C::yoursRegistration(A::id('coming'), mayCancel: false), 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false];
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([C::session('comingEvent', 'Coming class', $starts, ['etag' => '"r0bd3a7035dd1756929184056c6fb6a0a"', 'documents' => [$handout], 'priceFor' => 'member', 'started' => false,
            'programLinks' => [['title' => 'Laser primer', 'url' => 'https://wiki.example.org/laser', 'description' => '']], 'links' => [['title' => 'Laser slides', 'url' => 'https://slides.example.org/laser', 'description' => '']], 'yours' => $yours])]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            self::registration('coming', 'Coming class', 'confirmed'),
            ['documents' => [$handout], 'programLinks' => [['title' => 'Laser primer', 'url' => 'https://wiki.example.org/laser', 'description' => '']], 'links' => [['title' => 'Laser video', 'url' => 'https://video.example.org/laser', 'description' => '']]] + self::registration('old', 'An old class', 'confirmed'),
            ['documents' => [$handout]] + self::registration('untold', 'An untold class', 'confirmed'),
        ]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();
        $coming = InPlace::part($html, 'comingList');
        $earlier = InPlace::part($html, 'earlierList');

        $this->assertMatchesRegularExpression('#Coming class.*>Laser handout</a>.*data-testid="registrationDocumentsProgramLink">Laser primer</a>.*<a href="https://slides\.example\.org/laser" target="_blank" rel="noopener noreferrer" data-testid="registrationDocumentsClassLink">Laser slides</a> <span class="text-secondary small" data-testid="externalLinkHost">slides\.example\.org, opens in a new tab</span>#s', $coming);
        $this->assertMatchesRegularExpression('#An old class.*>Laser handout</a>.*data-testid="registrationDocumentsProgramLink">Laser primer</a>.*data-testid="registrationDocumentsClassLink">Laser video</a>.*An untold class#s', $earlier);
        $this->assertSame(1, substr_count($earlier, 'data-testid="registrationDocumentsClassLink"'), 'A registration the server gives no links draws none.');
    }

    public function test_each_registration_of_a_class_lists_the_documents_its_program_carries_with_what_is_still_to_sign_marked(): void
    {
        $this->signInAsMember();
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $documents = [['id' => A::id('handout'), 'etag' => '"r2651627d33251f3497a575f4bac93c51"', 'title' => 'Laser handout', 'description' => '', 'version' => 1, 'bodyFormat' => 'link', 'mustBeSigned' => false, 'linkUrl' => null], ['id' => A::id('laserRules'), 'etag' => '"rc7d71373873e210cf4298a8c69712513"', 'title' => 'Laser safety rules', 'description' => '', 'version' => 1, 'bodyFormat' => 'link', 'mustBeSigned' => true, 'linkUrl' => null]];
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([C::session('comingEvent', 'Coming class', $starts, ['etag' => '"r0bd3a7035dd1756929184056c6fb6a0a"', 'documents' => $documents, 'priceFor' => 'member', 'agreementsAsked' => true, 'started' => false,
            'yours' => ['registration' => C::yoursRegistration(A::id('coming'), mayCancel: false), 'mayRegister' => false, 'missing' => null, 'toSign' => [['documentId' => A::id('release'), 'versionNumber' => 4, 'title' => 'Shop liability waiver'], ['documentId' => A::id('laserRules'), 'versionNumber' => 2, 'title' => 'Laser safety rules']], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false]])]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            self::registration('coming', 'Coming class', 'confirmed'),
            ['documents' => [$documents[0]]] + self::registration('old', 'An old class', 'confirmed'),
            self::registration('dropped', 'A dropped class', 'canceled'),
        ]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();
        $coming = InPlace::part($html, 'comingList');
        $earlier = InPlace::part($html, 'earlierList');

        $sign = '<a href="/portal/agreements/'.A::id('laserRules').'/versions/2?session='.A::id('comingEvent').'"';
        $this->assertInOrder($coming, ['Coming class', 'data-testid="registrationDocuments"', '>Laser handout</a>', '>Laser safety rules</a>', $sign, 'Sign it before the class',
            'data-testid="registrationStillToSign"', 'Still to sign:', 'Shop liability waiver', '<a href="/portal/agreements/'.A::id('release').'/versions/4?session='.A::id('comingEvent').'"', 'Laser safety rules', $sign, 'Sign it', 'Registered']);
        $this->assertSame(1, substr_count($coming, 'data-testid="registrationDocumentsSign"'), 'Only what the server names as still to sign is marked, and only among the documents listed.');
        $this->assertSame(2, substr_count($coming, 'data-testid="registrationStillToSignItem"'), 'The one the documents do not list is named by the server\'s title.');
        $this->assertStringContainsString('<a href="http://localhost/portal/documents/'.A::id('laserRules').'" data-testid="registrationDocumentsLink">Laser safety rules</a>', $coming);
        $this->assertSame(1, substr_count($earlier, 'data-testid="registrationDocumentsLink"'), 'A past registration lists its own; one with none lists nothing.');
        $this->assertInOrder($earlier, ['An old class', '<a href="http://localhost/portal/documents/'.A::id('handout').'" data-testid="registrationDocumentsLink">Laser handout</a>']);
    }

    public function test_a_coming_class_the_server_says_has_started_marks_what_is_still_to_sign_sign_it_whatever_the_frontends_clock(): void
    {
        $this->signInAsMember();
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $documents = [['id' => A::id('laserRules'), 'etag' => '"rc7d71373873e210cf4298a8c69712513"', 'title' => 'Laser safety rules', 'description' => '', 'version' => 1, 'bodyFormat' => 'link', 'mustBeSigned' => true, 'linkUrl' => null]];
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([C::session('comingEvent', 'Coming class', $starts, ['etag' => '"r0bd3a7035dd1756929184056c6fb6a0a"', 'documents' => $documents, 'priceFor' => 'member', 'started' => true,
            'yours' => ['registration' => C::yoursRegistration(A::id('coming'), mayCancel: false), 'mayRegister' => false, 'missing' => null, 'toSign' => [['documentId' => A::id('laserRules'), 'versionNumber' => 2, 'title' => 'Laser safety rules']], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false]])]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));

        $coming = InPlace::part((string) $this->get('/portal/registrations')->assertOk()->getContent(), 'comingList');

        $this->assertStringContainsString('data-testid="registrationDocumentsSign">Sign it<span class="visually-hidden"> Laser safety rules</span></a>', $coming);
        $this->assertStringNotContainsString('before the class', $coming);
    }

    public function test_a_class_under_way_among_the_past_still_shows_what_is_left_to_sign_with_its_link(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            ['toSign' => [['documentId' => A::id('laserRules'), 'versionNumber' => 2, 'title' => 'Laser safety rules']]] + self::registration('underWay', 'A class under way', 'confirmed'),
            ['toSign' => []] + self::registration('old', 'An old class', 'confirmed'),
            self::registration('dropped', 'A dropped class', 'canceled'),
        ]));

        $earlier = InPlace::part((string) $this->get('/portal/registrations')->assertOk()->getContent(), 'earlierList');

        $this->assertInOrder($earlier, ['A class under way', 'data-testid="earlierStillToSign"', 'Still to sign:', 'Laser safety rules',
            '<a href="/portal/agreements/'.A::id('laserRules').'/versions/2?session='.A::id('underWayEvent').'">Sign it', 'An old class', 'A dropped class']);
        $this->assertSame(1, substr_count($earlier, 'data-testid="earlierStillToSign"'), 'An empty list and null draw nothing.');
    }

    public function test_the_page_leaves_out_no_control_for_want_of_a_permission(): void
    {
        $this->assertControlsDisabledNotLeftOut('/portal/registrations', [], function (): void {
            $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId));
            $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));
            $this->scriptComing();
            $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
                self::registration('coming', 'Coming class', 'confirmed'),
                self::registration('dropped', 'A dropped class', 'canceled'),
            ]));
        });
    }

    public function test_the_past_and_canceled_have_the_list_bar_with_attendance_and_sort_and_send_them(): void
    {
        $this->signInAsMember();
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));

        $bare = (string) $this->get('/portal/registrations')->assertOk()->getContent();
        $set = (string) $this->get('/portal/registrations?attendance=attended&sort=createdAt')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="pill-attendance".*?<summary class="btn mh-btn--soft mh-pill">Attendance<#s', $bare);
        $this->assertStringContainsString('data-testid="sort"', $bare);
        $this->assertStringContainsString('>Attendance: Attended<', $set);
        $this->assertStringContainsString('Nothing in this list.', $set);
        $calls = $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/registrations');
        $this->assertSame(['attendance' => 'attended', 'sort' => 'createdAt', 'limit' => (string) RegistrationsReader::PAGE, 'returnTotalSize' => 'true'], $calls[count($calls) - 1]['query']);
        $this->get('/portal/registrations?attendance=maybe')->assertStatus(303)->assertRedirect('http://localhost/portal/registrations');
    }

    public function test_a_missed_class_reads_no_show_and_one_an_admin_excused_reads_excused(): void
    {
        $this->signInAsMember();
        $this->scriptComing();
        $missed = ['attendance' => 'noShow', 'noShow' => ['counts' => true, 'step' => 1, 'acknowledgedAt' => null, 'excusedAt' => null]];
        $excused = ['attendance' => 'noShow', 'noShow' => ['counts' => false, 'step' => null, 'acknowledgedAt' => null, 'excusedAt' => A::MOMENT]];
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            ['etag' => '"r0109446caffa2071075fc9786f22b66f"', ...self::registration('missed', 'A missed class', 'confirmed'), ...$missed],
            ['etag' => '"rdebb1fbb775d35def7ca7a85750469e6"', ...self::registration('excused', 'An excused class', 'confirmed'), ...$excused],
        ]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertInOrder($html, ['A missed class', 'data-testid="earlierAttendance">No-show</span>', 'An excused class', 'data-testid="earlierAttendance">Excused</span>']);
        $this->assertSame(1, substr_count($html, 'data-testid="earlierAttendance">No-show</span>'), 'An excused class does not read No-show.');
    }

    public function test_a_registration_canceled_with_money_not_refunded_yet_says_so_under_canceled_and_one_with_none_says_nothing(): void
    {
        $this->signInAsMember();
        $this->scriptComing();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            ['etag' => '"rc584fa4a88d348491a7bd1be6a112d9a"', ...self::registration('owed', 'A canceled class', 'canceled'), 'refundOwed' => C::money(2500)],
            ['etag' => '"r78b0dc52b2069d1c373f549498f38ef6"', ...self::registration('refunded', 'A refunded class', 'canceled'), 'refundOwed' => null],
        ]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertInOrder($html, ['A canceled class', 'Canceled', 'data-testid="earlierRefundOwed">$25.00 not refunded yet. The treasurer will refund it.</span>', 'A refunded class']);
        $this->assertSame(1, substr_count($html, 'data-testid="earlierRefundOwed"'), 'Nothing is drawn where nothing is owed back.');
    }

    public function test_the_cancel_box_says_what_is_given_back_by_the_registrations_own_full_refund_not_the_events(): void
    {
        $this->signInAsMember();
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+5 hours');
        $yours = ['registration' => C::yoursRegistration(A::id('coming'), fullRefundUntil: $starts->format('Y-m-d\TH:i:s\Z')), 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false];
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([C::session('comingEvent', 'Coming class', $starts, ['yours' => $yours, 'priceFor' => 'member',
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'fullRefundUntil' => $starts->modify('-1 day')->format('Y-m-d\TH:i:s\Z'), 'registrationClosesHoursBefore' => 0]])]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([self::registration('coming', 'Coming class', 'confirmed')]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertStringContainsString('Your seat is released, and everything you paid is refunded to the payment method you used. What cannot go back that way is added to your credit.', $html);
    }

    public function test_a_registration_that_brings_people_says_how_many_coming_up_and_in_the_past(): void
    {
        $this->signInAsMember();
        $this->scriptComing();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            ['etag' => '"r81fb5bfb11ae4c6f10dcf367f9fbf880"', ...self::registration('coming', 'Coming class', 'confirmed'), 'guestCount' => 2],
            ['etag' => '"rae6b78d1e9ed09de8e1eafb7f0d96f52"', ...self::registration('old', 'An old class', 'confirmed'), 'guestCount' => 1],
        ]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertInOrder($html, ['Coming class', 'You and 2 people you are bringing', 'Past and canceled', 'An old class', 'You and 1 person you are bringing']);
    }

    public function test_a_registration_the_server_says_may_be_canceled_no_more_says_it_is_too_late_and_offers_no_cancel(): void
    {
        $this->signInAsMember();
        $this->scriptComing(mayCancel: false);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertInOrder($html, ['Coming class', 'Registered', 'data-testid="comingTooLate">'.MemberSide::TOO_LATE_WORDS.'</p>', 'Paid class']);
        $this->assertStringNotContainsString('Cancel my registration', $html);
        $this->assertStringNotContainsString('/cancellation', $html);
    }

    public function test_with_nothing_coming_the_page_says_so_and_leads_to_the_calendar(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));

        $this->get('/portal/registrations')->assertOk()
            ->assertSee('You are not registered for anything upcoming.')
            ->assertSee('Nothing yet.');
    }

    public function test_a_part_the_server_refuses_says_so_in_its_words(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));

        $this->get('/portal/registrations')->assertOk()->assertSee('The member system is busy. Try again in a minute.');
    }

    public function test_the_menu_has_one_entry_for_the_page(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));

        $bar = self::barOf($this->get('/portal/registrations'));

        $this->assertSame(1, substr_count($bar, '>My registrations<'));
        $this->assertStringContainsString('href="http://localhost/portal/registrations"', $bar);
    }

    public function test_canceling_from_the_page_goes_back_to_it_saying_what_was_given_back(): void
    {
        $this->signInAsMember();
        $id = A::id('coming');
        $this->api->respond('POST', '/api/v1/registrations/'.$id.'/cancel', 200, ['registration' => self::registration('coming', 'Coming class', 'canceled'), 'givenBack' => null, 'refundOrderId' => null]);

        $this->post('/portal/registrations/'.$id.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('ab', 16)])->assertStatus(303)->assertRedirect('http://localhost/portal/registrations')
            ->assertSessionHas('admin.done', Cancellations::DONE);

        $this->assertSame(str_repeat('ab', 16), $this->api->callsTo('POST', '/api/v1/registrations/'.$id.'/cancel')[0]['headers']['Idempotency-Key']);
    }

    public function test_a_cancel_acts_in_place_redrawing_what_is_coming_and_the_past_and_canceled_saying_so(): void
    {
        $this->signInAsMember();
        $id = A::id('coming');
        $this->api->respond('POST', '/api/v1/registrations/'.$id.'/cancel', 200, ['registration' => self::registration('coming', 'Coming class', 'canceled'), 'givenBack' => null, 'refundOrderId' => null]);

        $this->call('POST', '/portal/registrations/'.$id.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('ab', 16)], [], [], InPlace::pressed(ShowRegistrations::CANCELED, url('/portal/registrations')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/registrations'));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([self::registration('coming', 'Coming class', 'canceled')]));
        $html = (string) $this->get('/portal/registrations', InPlace::read(ShowRegistrations::CANCELED))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowRegistrations::CANCELED);
        $this->assertStringContainsString('data-testid="nothingComing"', $parts['comingList']);
        $this->assertStringContainsString('Coming class', $parts['earlierList']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.e(Cancellations::DONE).'</div>', $html);
    }

    public function test_each_cancel_box_carries_a_key_of_its_own_and_an_unsure_refusal_gives_its_key_back_to_that_box_alone(): void
    {
        $this->signInAsMember();
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));
        $this->scriptComing(third: true);
        $first = (string) $this->get('/portal/registrations')->assertOk()->getContent();
        $coming = self::keyOf($first, 'cancel'.A::id('coming'));
        $third = self::keyOf($first, 'cancel'.A::id('third'));
        $this->assertNotSame($coming, $third, 'Two boxes, two keys.');

        $this->api->respond('POST', '/api/v1/registrations/'.A::id('coming').'/cancel', 503, A::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));
        $this->post('/portal/registrations/'.A::id('coming').'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => $coming])->assertStatus(303);
        $this->scriptComing(third: true);
        $again = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertSame($coming, self::keyOf($again, 'cancel'.A::id('coming')), 'The box refused gets its key back.');
        $this->assertNotSame($coming, self::keyOf($again, 'cancel'.A::id('third')), 'No other box carries it.');
    }

    public function test_a_refused_cancel_is_drawn_on_the_page_in_the_servers_words(): void
    {
        $this->signInAsMember();
        $id = A::id('coming');
        $this->api->respond('POST', '/api/v1/registrations/'.$id.'/cancel', 409, A::refusal('paymentUnderWay', 'Your payment is still going through. Cancel once it has.'));
        $this->call('POST', '/portal/registrations/'.$id.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('cd', 16)], [], [], InPlace::pressed(ShowRegistrations::CANCELED, url('/portal/registrations')))->assertStatus(303);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));

        $html = (string) $this->get('/portal/registrations', InPlace::read(ShowRegistrations::CANCELED))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-testid="cancelRefused">.*?Your payment is still going through\. Cancel once it has\.#s', InPlace::part($html, 'comingList'));
    }

    public function test_cancel_sends_the_tag_of_the_registration_as_the_list_of_events_gives_it_with_no_read_and_a_change_made_since_is_drawn_in_place_with_the_registration_as_it_stands(): void
    {
        $this->signInAsMember();
        $id = A::id('coming');
        $changed = 'Someone changed this since you opened it. Open it again and make your change there.';
        $drawn = C::yoursRegistration(A::id('coming'));
        $this->scriptComing();
        $this->scriptComing(third: true);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));
        $before = InPlace::part((string) $this->get('/portal/registrations')->assertOk()->getContent(), 'comingList');
        $this->api->respond('POST', '/api/v1/registrations/'.$id.'/cancel', 412, A::refusal('changedSinceRead', $changed));
        $this->call('POST', '/portal/registrations/'.$id.'/cancellation', ['etag' => $drawn['etag'], 'idempotencyKey' => str_repeat('cd', 16)], [], [], InPlace::pressed(ShowRegistrations::CANCELED, url('/portal/registrations')))->assertStatus(303);
        $this->asANewRequest();

        $html = (string) $this->get('/portal/registrations', InPlace::read(ShowRegistrations::CANCELED))->assertOk()->getContent();
        $hidden = '<input type="hidden" name="etag" value="'.e($drawn['etag']).'">';
        $this->assertStringContainsString($hidden, $before);
        $this->assertSame($drawn['etag'], $this->api->callsTo('POST', '/api/v1/registrations/'.$id.'/cancel')[0]['headers']['If-Match'] ?? null);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/registrations/'.$id), 'No registration is read for its tag.');
        $coming = InPlace::part($html, 'comingList');
        $this->assertStringContainsString($changed, $coming, 'The refusal is drawn in place in the server\'s words.');
        $this->assertStringContainsString($hidden, $coming, 'The box keeps the tag it was sent with until the page is opened again.');
        $this->assertStringContainsString('A third class', $coming, 'The list is drawn as it now stands.');
    }

    public function test_a_registration_says_what_it_rests_on_and_what_depends_on_it_and_its_cancel_warns_and_cancels_both(): void
    {
        $this->signInAsMember();
        $this->scriptComing(restsOn: [self::restingOn()], linked: [self::later('router', 'Router Table', 10)]);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            ['etag' => '"r81fb5bfb11ae4c6f10dcf367f9fbf880"', ...self::registration('coming', 'Coming class', 'confirmed'), 'restsOn' => [self::restingOn()], 'linked' => [self::later('router', 'Router Table', 10)]],
        ]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/registrations/'.A::id('coming')), 'No registration is read by itself.');

        $this->assertInOrder($html, [
            'Coming class',
            'data-testid="restsOn">Needs Wood Shop Safety. Your seat in Intro to the Wood Shop on '.self::shownDay(5).' gives it.</p>',
            'data-testid="dependsOnThis">Your registration for Router Table on '.self::shownDay(10).' depends on this one.</p>',
            'name="cancelLinked" value="1"',
            'data-testid="cancelLinked">Canceling this one also cancels your registration for Router Table on '.self::shownDay(10).'. Each is refunded by its own class&#039;s terms.</p>',
            '>Cancel both</button>',
        ]);
    }

    public function test_a_cancel_that_takes_two_later_registrations_names_both_and_reads_cancel_all_3(): void
    {
        $this->signInAsMember();
        $this->scriptComing(linked: [self::later('router', 'Router Table', 10), self::later('lathe', 'Lathe', 12)]);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            ['etag' => '"r81fb5bfb11ae4c6f10dcf367f9fbf880"', ...self::registration('coming', 'Coming class', 'confirmed'), 'linked' => [self::later('router', 'Router Table', 10), self::later('lathe', 'Lathe', 12)]],
        ]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertInOrder($html, [
            'Your registrations for Router Table on '.self::shownDay(10).' and Lathe on '.self::shownDay(12).' depend on this one.',
            'Canceling this one also cancels your registrations for Router Table on '.self::shownDay(10).' and Lathe on '.self::shownDay(12).'.',
            '>Cancel all 3</button>',
        ]);
    }

    public function test_a_cancel_of_a_later_class_warns_of_the_earlier_seat_and_reads_cancel_both(): void
    {
        $this->assertBoxWarns([self::later('safety', 'Wood Shop Safety', 3, 'thisRestsOn')], 'Canceling this one also cancels your seat in Wood Shop Safety on '.self::shownDay(3).', which this class needs.', '>Cancel both</button>');
    }

    public function test_a_cancel_in_the_middle_names_the_earlier_seat_and_the_later_registration_together(): void
    {
        $this->assertBoxWarns([self::later('safety', 'Wood Shop Safety', 3, 'thisRestsOn'), self::later('lathe', 'Lathe', 12)], 'Canceling this one also cancels your seat in Wood Shop Safety on '.self::shownDay(3).', which this class needs, and your registration for Lathe on '.self::shownDay(12).'.', '>Cancel all 3</button>');
    }

    public function test_after_a_cancel_the_page_says_each_linked_one_was_canceled_with_what_it_gave_back(): void
    {
        $this->signInAsMember();
        $id = A::id('coming');
        $this->api->respond('GET', '/api/v1/registrations/'.$id, 200, ['etag' => '"r81fb5bfb11ae4c6f10dcf367f9fbf880"', ...self::registration('coming', 'Coming class', 'confirmed'), 'linked' => [self::later('safety', 'Wood Shop Safety', 3, 'thisRestsOn')]]);
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $this->api->respond('POST', '/api/v1/registrations/'.$id.'/cancel', 200, ['registration' => self::registration('coming', 'Coming class', 'canceled'), 'givenBack' => $money(4500), 'refundOrderId' => A::id('order'), 'heldAsCredit' => null,
            'canceled' => [
                ['registrationId' => $id, 'sessionTitle' => 'Coming class', 'givenBack' => $money(4500), 'refundOrderId' => A::id('order'), 'heldAsCredit' => null],
                ['registrationId' => A::id('safety'), 'sessionTitle' => 'Wood Shop Safety', 'givenBack' => null, 'refundOrderId' => null, 'heldAsCredit' => $money(1000)],
            ]]);

        $this->post('/portal/registrations/'.$id.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('ef', 16), 'cancelLinked' => '1'])->assertStatus(303)
            ->assertSessionHas('admin.kept.'.Cancellations::REFUNDED, ['words' => '$45.00 is being refunded to the payment method you used. Your seat in Wood Shop Safety on '.self::shownDay(3).' is canceled too. $10.00 was added to your credit.']);
    }

    public function test_a_cancel_with_the_later_ones_says_so_to_the_server_and_the_page_says_which_were_canceled(): void
    {
        $this->signInAsMember();
        $id = A::id('coming');
        $this->api->respond('GET', '/api/v1/registrations/'.$id, 200, ['etag' => '"r81fb5bfb11ae4c6f10dcf367f9fbf880"', ...self::registration('coming', 'Coming class', 'confirmed'), 'linked' => [self::later('router', 'Router Table', 10)]]);
        $this->api->respond('POST', '/api/v1/registrations/'.$id.'/cancel', 200, ['registration' => self::registration('coming', 'Coming class', 'canceled'), 'givenBack' => null, 'refundOrderId' => null]);

        $this->post('/portal/registrations/'.$id.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('ef', 16), 'cancelLinked' => '1'])->assertStatus(303)
            ->assertSessionHas('admin.done', Cancellations::DONE);

        $call = $this->api->callsTo('POST', '/api/v1/registrations/'.$id.'/cancel')[0];
        $this->assertSame(['cancelLinked' => true], $call['body']);
        $this->assertSame(str_repeat('ef', 16), $call['headers']['Idempotency-Key']);
    }

    public function test_a_cancel_refused_because_later_ones_rest_on_it_comes_back_with_the_warning_and_a_new_key(): void
    {
        $this->signInAsMember();
        $id = A::id('coming');
        $refusal = A::refusal('cancelsLinked', 'Later registrations rest on this one.');
        // A refusal names a later registration as a summary, without the tag the registration's read gives it.
        $refusal['error']['linked'] = [['id' => A::id('router'), 'sessionId' => A::id('routerEvent'), 'sessionTitle' => 'Router Table', 'startsOn' => self::ymd(10), 'link' => 'restsOnThis']];
        $this->api->respond('POST', '/api/v1/registrations/'.$id.'/cancel', 409, $refusal);
        $this->post('/portal/registrations/'.$id.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('ab', 16)])->assertStatus(303)->assertRedirect('http://localhost/portal/registrations');
        $this->assertArrayNotHasKey('cancelLinked', (array) $this->api->callsTo('POST', '/api/v1/registrations/'.$id.'/cancel')[0]['body']);
        $this->scriptComing();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([self::registration('coming', 'Coming class', 'confirmed')]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<details[^>]*id="cancel'.$id.'"[^>]*\bopen\b#', $html, 'The box is drawn open.');
        $this->assertInOrder($html, ['name="cancelLinked" value="1"', 'Canceling this one also cancels your registration for Router Table on '.self::shownDay(10).'.', '>Cancel both</button>']);
        $this->assertStringNotContainsString('value="'.str_repeat('ab', 16).'"', $html, 'The next press carries a new key.');
    }

    public function test_the_card_yours_on_the_home_shows_the_next_two_and_leads_to_the_page(): void
    {
        $this->signInAsMember();
        $this->scriptComing(third: true);

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertInOrder($html, ['data-testid="yoursCard"', 'Yours', 'Coming class', 'Registered', 'Paid class', 'Payment going through', 'href="http://localhost/portal/registrations" data-testid="yoursAll">My registrations</a>']);
        $card = substr($html, (int) strpos($html, 'data-testid="yoursCard"'));
        $this->assertStringNotContainsString('A third class', substr($card, 0, (int) strpos($card, '</section>')));
    }

    public function test_the_card_is_not_drawn_where_nothing_is_coming(): void
    {
        $this->signInAsMember();

        $this->get('/portal')->assertOk()->assertDontSee('data-testid="yoursCard"', false);
    }

    /**
     * The idempotency key the form under an element carries, by the element's id.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The element's id.
     */
    private static function keyOf(string $html, string $id): string
    {
        self::assertSame(1, preg_match('#id="'.preg_quote($id, '#').'".*?name="idempotencyKey" value="([0-9a-f]{32})"#s', $html, $found), $id.' carries a key.');

        return $found[1] ?? '';
    }

    /**
     * Script what listSessions answers with `mine`: a class registered for and a class still being paid, each
     * with its registration as `yours` carries it, whose version tag a cancel box carries.
     *
     * @param  bool  $third  Whether a third class follows them.
     * @param  bool  $mayCancel  Whether the server says the class registered for may be canceled now.
     * @param  list<array<string, mixed>>  $restsOn  What the class registered for rests on, as `yours` answers it.
     * @param  list<array<string, mixed>>  $linked  The later registrations that rest on it, as `yours` answers them.
     */
    private function scriptComing(bool $third = false, bool $mayCancel = true, array $restsOn = [], array $linked = []): void
    {
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $yours = static fn (string $word, string $state, bool $may = true, array $rests = [], array $linked = []): array => ['yours' => ['registration' => C::yoursRegistration(A::id($word), state: $state, mayCancel: $may, restsOn: $rests, linked: $linked), 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false], 'priceFor' => 'member',
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'fullRefundUntil' => $starts->modify('-1 day')->format('Y-m-d\TH:i:s\Z'), 'registrationClosesHoursBefore' => 0]];
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([
            C::session('comingEvent', 'Coming class', $starts, $yours('coming', 'confirmed', $mayCancel, $restsOn, $linked)),
            C::session('paidEvent', 'Paid class', $starts->modify('+1 day'), $yours('paid', 'awaitingPayment')),
            ...($third ? [C::session('thirdEvent', 'A third class', $starts->modify('+2 days'), $yours('third', 'confirmed'))] : []),
        ]));
    }

    /**
     * A registration as listPersonRegistrations lists it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its session's title.
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private static function registration(string $word, string $title, string $state): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r97bd9ef171865e6fc5a4e2037cc4f03e"', 'session' => ['id' => A::id($word.'Event'), 'etag' => '"r1f60ddc8b60f508403e10f37ba4c4e27"', 'name' => $title],
            'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => $state, 'priceFor' => 'member', 'price' => C::money(2000), 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => null, 'canceledAt' => $state === 'canceled' ? A::MOMENT : null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => $state !== 'canceled', 'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ];
    }

    /**
     * What a registration rests on, as the server answers it: Wood Shop Safety, from a seat in a class
     * that ends five days from now.
     *
     * @return array<string, mixed>
     */
    private static function restingOn(): array
    {
        return [
            'certification' => ['id' => A::id('woodShopSafety'), 'etag' => '"r4799a3e19ffa5fcbbd4c8f13adafecf6"', 'name' => 'Wood Shop Safety'],
            'registration' => ['id' => A::id('earlier'), 'etag' => '"rb01ada44420390bdab609df2a81be015"', 'session' => ['id' => A::id('earlierEvent'), 'etag' => '"rf9b1f610961116d31bc1a371146d95ba"', 'name' => 'Intro to the Wood Shop'], 'endsOn' => self::ymd(5)],
        ];
    }

    /**
     * A later registration that rests on another, as the server names it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its session's title.
     * @param  int  $days  How many days from now it starts.
     * @param  string  $link  How it is linked: `restsOnThis` for a later class, `thisRestsOn` for an earlier one.
     * @return array<string, mixed>
     */
    private static function later(string $word, string $title, int $days, string $link = 'restsOnThis'): array
    {
        return ['id' => A::id($word), 'etag' => '"r97bd9ef171865e6fc5a4e2037cc4f03e"', 'session' => ['id' => A::id($word.'Event'), 'etag' => '"r1f60ddc8b60f508403e10f37ba4c4e27"', 'name' => $title], 'startsOn' => self::ymd($days), 'link' => $link];
    }

    /**
     * A day some days from now, as the server sends it.
     *
     * @param  int  $days  How many days from now.
     */
    private static function ymd(int $days): string
    {
        return CarbonImmutable::now('UTC')->addDays($days)->format('Y-m-d');
    }

    /**
     * The same day, as a line says it.
     *
     * @param  int  $days  How many days from now.
     */
    private static function shownDay(int $days): string
    {
        return CarbonImmutable::now('UTC')->addDays($days)->format('l, F j');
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
     * That the cancel box of a registration coming up, with these linked to it, warns in these words and
     * its button says this.
     *
     * @param  list<array<string, mixed>>  $linked  The linked registrations, as the server answers them.
     * @param  string  $warning  The warning.
     * @param  string  $button  The button.
     */
    private function assertBoxWarns(array $linked, string $warning, string $button): void
    {
        $this->signInAsMember();
        $this->scriptComing(linked: $linked);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            ['etag' => '"r81fb5bfb11ae4c6f10dcf367f9fbf880"', ...self::registration('coming', 'Coming class', 'confirmed'), 'linked' => $linked],
        ]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertInOrder($html, ['name="cancelLinked" value="1"', $warning, $button]);
    }
}
