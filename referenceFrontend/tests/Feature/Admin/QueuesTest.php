<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\ApiClient\QueueKey;
use App\Http\Controllers\Admin\Queues\ShowQueue;
use App\Http\Middleware\AnswerModal;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;
use Tests\Support\PricingLevelAnswers;

/**
 * A queue's items (docs/design.md QUE-2): what each is about and where it leads, who took it and its
 * notes, taking, taking again, letting go and adding a note, with every refusal in the API's words beside
 * the item, or above the list when the item has left the page; an item of certifications not earned with
 * its class, first day and what is not held, leading to the registration (CERT-5); and the queues'
 * settings (QUE-3, QUE-4). Each item's form acts in place and redraws the items.
 */
final class QueuesTest extends AdminTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    private const string ITEM = 'ItemItemItemItemItem01';

    private const string ITEMS = '/api/v1/queues/guardianMissing/items';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The clock stands still where it is, so a moment an answer carries and the same moment as the page
        // shows it, each built from now, fall in the same minute.
        $this->freezeTime();
    }

    public function test_a_queues_items_show_their_person_who_took_them_and_their_notes(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::ITEMS, 200, self::page([
            self::item(['takenBy' => ['id' => self::THIRD, 'etag' => '"rc540433b74813b46abc80867f4a3f6da"', 'name' => 'Third Person'], 'takenAt' => self::at('-2 hours'), 'notes' => [
                ['id' => 'NoteNoteNoteNoteNote01', 'etag' => '"r0734639ce62243aafd3fd9f9058cbaf1"', 'by' => ['id' => self::THIRD, 'etag' => '"rc540433b74813b46abc80867f4a3f6da"', 'name' => 'Third Person'], 'at' => self::at('-1 hour'), 'text' => 'Called the <b>family</b>.'],
            ]]),
        ], 'nextItems'));

        $response = $this->get('/admin/queues/guardianMissing')->assertOk();

        $response->assertSee('href="http://localhost/admin/people/'.self::OTHER.'"', false);
        $response->assertSee(self::shown('-2 hours'));
        $response->assertSee('Third Person, <time', false);
        $this->assertMatchesRegularExpression('/ E[SD]T</', (string) $response->getContent(), 'A moment names the organization\'s zone, not UTC.');
        $response->assertSee('Called the &lt;b&gt;family&lt;/b&gt;.', false);
        $response->assertDontSee('Take it');
        $response->assertDontSee('Let it go');
        $response->assertSee('href="http://localhost/admin/queues/guardianMissing?cursor=nextItems"', false);
        self::assertEveryFormCarriesTheToken($response);
        self::assertNothingInline($response);
    }

    public function test_a_note_whose_writer_the_caller_may_not_see_shows_its_moment_alone(): void
    {
        $this->holding();
        $this->api->answer('GET', self::ITEMS, 200, self::page([
            self::item(['notes' => [
                ['id' => 'NoteNoteNoteNoteNote01', 'etag' => '"r0734639ce62243aafd3fd9f9058cbaf1"', 'by' => null, 'at' => self::at('-1 hour'), 'text' => 'Left a message.'],
            ]]),
        ]));

        $response = $this->get('/admin/queues/guardianMissing')->assertOk();

        $response->assertSee(self::shown('-1 hour'));
        $response->assertSee('Left a message.');
    }

    public function test_an_item_taken_by_someone_the_caller_may_not_see_reads_taken_and_offers_no_take(): void
    {
        $this->holding();
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item(['takenBy' => null, 'takenAt' => self::at('-2 hours')])]));

        $response = $this->get('/admin/queues/guardianMissing')->assertOk();

        $response->assertSee('Taken by someone you may not see, <time', false);
        $response->assertSee(self::shown('-2 hours'));
        $response->assertDontSee('Nobody');
        $response->assertDontSee('Take it');
    }

    public function test_the_taken_filter_is_drawn_on_the_list_bar_and_asked_of_the_api(): void
    {
        $this->holding();
        $this->api->answer('GET', self::ITEMS, 200, self::page([]));

        $page = $this->get('/admin/queues/guardianMissing?taken=no')->assertOk()->assertSee('data-testid="emptyQueue"', false);

        $this->assertSame(['taken' => 'false', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::ITEMS)[0]['query']);
        $page->assertSee('>Taken: No<', false)->assertDontSee('id="queueChips"', false);
        $page->assertSee('href="http://localhost/admin/queues/guardianMissing" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', false);
        $this->get('/admin/queues/guardianMissing?taken=maybe&queueKey=other')->assertStatus(303)->assertRedirect('http://localhost/admin/queues/guardianMissing');
    }

    public function test_an_item_nobody_took_can_be_taken_and_one_the_person_took_let_go(): void
    {
        $this->holding();
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item()]));
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item(['takenBy' => ['id' => self::ME, 'etag' => '"r93c65ed942980dcefabfbd558c903061"', 'name' => 'Me'], 'takenAt' => self::at('-2 hours')])]));

        $this->get('/admin/queues/guardianMissing')->assertSee('Take it')->assertDontSee('Let it go');
        $this->get('/admin/queues/guardianMissing')->assertSee('Let it go')->assertSee('Keep it</button>', false)->assertSee('data-testid="takeLapses"', false)->assertDontSee('Take it</button>', false);
    }

    public function test_the_taker_renews_a_take_by_taking_the_item_again(): void
    {
        $this->holding();
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item(['takenBy' => ['id' => self::ME, 'etag' => '"r93c65ed942980dcefabfbd558c903061"', 'name' => 'Me'], 'takenAt' => self::at('-2 hours')])]));
        $this->api->answer('POST', self::ITEMS.'/'.self::ITEM.'/take', 200, self::item(['takenBy' => ['id' => self::ME, 'etag' => '"r93c65ed942980dcefabfbd558c903061"', 'name' => 'Me'], 'takenAt' => self::at('now')]));

        $page = $this->get('/admin/queues/guardianMissing')->assertOk();
        $this->post('/admin/queues/guardianMissing/items/'.self::ITEM.'/take', ['etag' => self::TAG])->assertSessionHas('admin.done');

        $this->assertMatchesRegularExpression('#action="http://localhost/admin/queues/guardianMissing/items/'.self::ITEM.'/take" data-mh-target="queueItemsList">\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="etag" value="[^"]*">\s*<button type="submit" class="btn btn-primary">Keep it</button>#', (string) $page->getContent());
        $this->assertCount(1, $this->api->callsTo('POST', self::ITEMS.'/'.self::ITEM.'/take'));
    }

    public function test_taking_an_item_puts_the_person_as_its_taker_and_says_so(): void
    {
        $this->holding();
        $this->api->answer('POST', self::ITEMS.'/'.self::ITEM.'/take', 200, self::item(['takenBy' => ['id' => self::ME, 'etag' => '"r93c65ed942980dcefabfbd558c903061"', 'name' => 'Me'], 'takenAt' => self::at('-2 hours')]));
        $this->api->answer('GET', self::ITEMS, 200, self::page([]));

        $this->post('/admin/queues/guardianMissing/items/'.self::ITEM.'/take', ['etag' => self::TAG, 'taken' => 'no'])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/queues/guardianMissing?taken=no');

        $this->assertCount(1, $this->api->callsTo('POST', self::ITEMS.'/'.self::ITEM.'/take'));
        $this->get('/admin/queues/guardianMissing?taken=no')->assertSee('data-testid="done"', false)->assertSee('The item is yours.');
    }

    public function test_an_item_another_person_took_is_refused_in_the_apis_words_beside_it(): void
    {
        $this->holding();
        $this->api->answer('POST', self::ITEMS.'/'.self::ITEM.'/take', 409, self::refusal('takenByAnother', 'Someone else took this item first.'));
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item()]));

        $this->post('/admin/queues/guardianMissing/items/'.self::ITEM.'/take', ['etag' => self::TAG])->assertStatus(303);

        $this->get('/admin/queues/guardianMissing')->assertSee('data-code="takenByAnother"', false)->assertSee('Someone else took this item first.');
    }

    public function test_letting_go_of_an_item_releases_it(): void
    {
        $this->holding();
        $this->api->answer('POST', self::ITEMS.'/'.self::ITEM.'/release', 200, self::item());

        $this->post('/admin/queues/guardianMissing/items/'.self::ITEM.'/release', ['etag' => self::TAG])->assertStatus(303)->assertSessionHas('admin.done', 'You let go of the item.');

        $this->assertCount(1, $this->api->callsTo('POST', self::ITEMS.'/'.self::ITEM.'/release'));
    }

    public function test_a_note_is_sent_as_typed_and_a_refused_one_is_marked_on_its_field_and_kept(): void
    {
        $this->holding();
        $this->api->answer('POST', self::ITEMS.'/'.self::ITEM.'/notes', 201, self::item());
        $this->api->answer('POST', self::ITEMS.'/'.self::ITEM.'/notes', 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['text' => 'A note is at most 2000 characters.']));
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item()]));

        $this->post('/admin/queues/guardianMissing/items/'.self::ITEM.'/notes', ['text' => '  Left a message.  '])->assertSessionHas('admin.done', 'The note was added.');
        $this->post('/admin/queues/guardianMissing/items/'.self::ITEM.'/notes', ['text' => 'Too long a note'])->assertStatus(303);
        $page = $this->get('/admin/queues/guardianMissing');

        $this->assertSame(['text' => '  Left a message.  '], $this->api->callsTo('POST', self::ITEMS.'/'.self::ITEM.'/notes')[0]['body']);
        $page->assertSee('A note is at most 2000 characters.')->assertSee('is-invalid', false)->assertSee('Too long a note');
    }

    public function test_a_queue_the_api_will_not_show_is_its_refusal_and_an_unknown_key_is_not_found(): void
    {
        $this->holding();
        $this->api->answer('GET', self::ITEMS, 403, self::refusal('permissionMissing', 'You may not see this queue.'));

        $this->get('/admin/queues/guardianMissing')->assertForbidden()->assertSee('You may not see this queue.');
        $this->get('/admin/queues/noSuchQueue')->assertNotFound();
    }

    public function test_a_refusal_about_an_item_no_longer_on_the_page_is_shown_above_the_list_on_the_page_it_was_sent_from(): void
    {
        $this->holding();
        $this->api->answer('POST', self::ITEMS.'/'.self::ITEM.'/take', 409, self::refusal('takenByAnother', 'Someone else took this item first.'));
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item(['id' => 'ItemItemItemItemItem02'])]));

        $this->post('/admin/queues/guardianMissing/items/'.self::ITEM.'/take', ['etag' => self::TAG, 'taken' => 'no', 'cursor' => 'pageTwo'])
            ->assertRedirect('http://localhost/admin/queues/guardianMissing?taken=no&cursor=pageTwo');
        $page = $this->get('/admin/queues/guardianMissing?taken=no&cursor=pageTwo')->assertOk();

        $this->assertSame(['taken' => 'false', 'cursor' => 'pageTwo', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::ITEMS)[0]['query']);
        $page->assertSee('data-testid="itemGone"', false)->assertSee('Someone else took this item first.');
        $page->assertSee('<input type="hidden" name="cursor" value="pageTwo">', false);
    }

    public function test_take_it_goes_with_the_items_own_tag_and_a_change_since_is_drawn_in_place_with_the_item_keeping_the_tag_it_sent(): void
    {
        $this->holding();
        $drawn = '"rbdbebf6107209840179ef679fe4c8dc6"';
        $page = 'http://localhost/admin/queues/guardianMissing';
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item()]));
        $this->api->answer('POST', self::ITEMS.'/'.self::ITEM.'/take', 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item(['etag' => '"r0000000000000000000000000000beef"'])]));

        $first = InPlace::part((string) $this->get($page)->assertOk()->getContent(), ShowQueue::ITEMS);
        $this->call('POST', '/admin/queues/guardianMissing/items/'.self::ITEM.'/take', ['etag' => $drawn], [], [], InPlace::pressed(ShowQueue::ITEMS, $page))->assertRedirect($page);
        $items = InPlace::part((string) $this->get($page, InPlace::read(ShowQueue::ITEMS))->assertOk()->getContent(), ShowQueue::ITEMS);

        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($drawn).'">', $first);
        $this->assertSame($drawn, $this->api->callsTo('POST', self::ITEMS.'/'.self::ITEM.'/take')[0]['headers']['If-Match'] ?? null, 'Taking goes with the item\'s tag.');
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $items);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($drawn).'">', $items, 'The item\'s Take keeps the tag it sent.');
    }

    public function test_take_it_in_place_redraws_the_items_as_they_were_filtered_with_the_notice_and_a_refusal_in_the_items(): void
    {
        $this->holding();
        $this->api->answer('POST', self::ITEMS.'/'.self::ITEM.'/take', 200, self::item(['takenBy' => ['id' => self::ME, 'etag' => '"r93c65ed942980dcefabfbd558c903061"', 'name' => 'Me'], 'takenAt' => self::at('now')]));
        $this->api->answer('POST', self::ITEMS.'/'.self::ITEM.'/take', 409, self::refusal('takenByAnother', 'Someone else took this item first.'));
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item(['takenBy' => ['id' => self::ME, 'etag' => '"r93c65ed942980dcefabfbd558c903061"', 'name' => 'Me'], 'takenAt' => self::at('now')])]));
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item(['id' => 'ItemItemItemItemItem02'])]));
        $page = 'http://localhost/admin/queues/guardianMissing?taken=no';

        $this->call('POST', '/admin/queues/guardianMissing/items/'.self::ITEM.'/take', ['etag' => self::TAG, 'taken' => 'no'], [], [], InPlace::pressed(ShowQueue::ITEMS, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowQueue::ITEMS))->assertOk()->getContent();

        $this->assertStringContainsString('Let it go</button>', InPlace::part($html, ShowQueue::ITEMS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The item is yours.', $html);

        $this->call('POST', '/admin/queues/guardianMissing/items/'.self::ITEM.'/take', ['etag' => self::TAG, 'taken' => 'no'], [], [], InPlace::pressed(ShowQueue::ITEMS, $page))->assertRedirect($page);
        $items = InPlace::part((string) $this->get($page)->assertOk()->getContent(), ShowQueue::ITEMS);

        $this->assertStringContainsString('data-testid="itemGone"', $items, 'An item no longer on the page has its refusal said at the top of the items.');
        $this->assertStringContainsString('Someone else took this item first.', $items);
    }

    public function test_an_item_about_a_record_leads_to_the_screen_that_fixes_it_for_a_person_who_may_open_it(): void
    {
        $this->holding(PermissionKey::SystemIntegrationKeyView, PermissionKey::SystemLogEntryView, PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemWebhookDeliveryView);
        $faults = '/api/v1/queues/systemFaults/items';
        $about = static fn (string $type, string $id): array => self::item(['id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"', 'queueKey' => 'systemFaults', 'record' => ['type' => $type, 'id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"'], 'person' => null]);
        $this->api->answer('GET', $faults, 200, self::page([
            $about('integrationKey', 'KeyKeyKeyKeyKeyKeyKey01'),
            $about('logEntry', 'LineLineLineLineLine01'),
            $about('jobQueueItem', 'JobJobJobJobJobJobJob01'),
            $about('scheduledJobRun', 'RunRunRunRunRunRunRun01'),
            $about('webhookDelivery', 'DeliveryDeliveryDeli01'),
            $about('pluginFault', 'FaultFaultFaultFault01'),
        ]));

        $page = $this->get('/admin/queues/systemFaults')->assertOk();

        $page->assertSee('href="http://localhost/admin/keys/KeyKeyKeyKeyKeyKeyKey01"', false);
        $page->assertSee('href="http://localhost/admin/log?id=LineLineLineLineLine01"', false);
        $page->assertSee('href="http://localhost/admin/jobs/queue"', false);
        $page->assertDontSee('/admin/jobs/queue?state=failed', false);
        $page->assertSee('href="http://localhost/admin/jobs/runs?state=failed"', false);
        $page->assertSee('href="http://localhost/admin/webhookDeliveries/DeliveryDeliveryDeli01"', false);
        $page->assertDontSee('href="http://localhost/admin/plugins', false);
        $this->assertSame(5, substr_count((string) $page->getContent(), 'data-testid="itemLeadsTo"'), 'A plugin fault leads nowhere for a person who may not see plugins.');
    }

    public function test_an_item_about_a_payment_with_no_member_is_headed_unmatched_payment(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues/systemFaults/items', 200, self::page([
            self::item(['id' => 'PaymentPaymentPaymen01', 'queueKey' => 'systemFaults', 'record' => ['type' => 'heldPayment', 'id' => 'PaymentPaymentPaymen01', 'etag' => '"rfb0cf004d73155e871a80230cb1444bf"'], 'person' => null]),
        ]));

        $page = $this->get('/admin/queues/systemFaults')->assertOk();

        $page->assertSee('id="item-PaymentPaymentPaymen01">', false)->assertSeeInOrder(['id="item-PaymentPaymentPaymen01"', 'Unmatched payment', '</h2>'], false);
    }

    public function test_an_item_of_certifications_not_earned_names_the_class_its_first_day_and_what_is_not_held_and_opens_the_registration(): void
    {
        $this->holding(PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventWaitlistEntryView, PermissionKey::EventsEventRosterView);
        $registrationId = 'RegistrationRegistrat01';
        $eventId = 'EventEventEventEventEv01';
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(9)->setTime(14, 0);
        $this->api->answer('GET', '/api/v1/queues/certificationNotEarned/items', 200, self::page([
            self::item(['queueKey' => 'certificationNotEarned', 'record' => ['type' => 'registration', 'id' => $registrationId, 'etag' => '"r7975b57bcbc84d36eed2dac49a3c2077"']]),
        ]));
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.$registrationId, 200, [
            'id' => $registrationId,
            'etag' => '"r7975b57bcbc84d36eed2dac49a3c2077"', 'event' => ['id' => $eventId, 'etag' => '"ra22c833f1990ce1c3c37b9c5afbc8711"', 'name' => 'Router Table'], 'person' => ['id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"', 'name' => 'Young Person'], 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => C::money(2000), 'invoiceId' => null, 'withoutCharge' => false, 'reason' => null,
            'createdAt' => self::at('-3 days'), 'confirmedAt' => self::at('-3 days'), 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => true, 'eventStartsAt' => $starts->format('Y-m-d\TH:i:s\Z'), 'mayCancelUntil' => $starts->format('Y-m-d\TH:i:s\Z'), 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null,
            'guestCount' => 0, 'restsOn' => [], 'heldUp' => [], 'noShow' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ]);
        $this->api->answer('GET', '/api/v1/events/'.$eventId, 200, [...C::event('router', 'Router Table', $starts), 'id' => $eventId, 'etag' => '"ra22c833f1990ce1c3c37b9c5afbc8711"',
            'requiredCertifications' => [['id' => 'CertificationSafety0001', 'etag' => '"r65ca81ffbbfc5efa381df51914e0bc25"', 'name' => 'Wood Shop Safety'], ['id' => 'CertificationOrient0001', 'etag' => '"rdb64bd3e1ba26d985cfcd7637726ef59"', 'name' => 'Shop Orientation']]]);
        $this->api->answer('GET', '/api/v1/people/'.self::OTHER.'/certificationHoldings', 200, A::list([[
            'id' => 'HoldingHoldingHolding01',
            'etag' => '"r28705c4dbee13fa0e1b739d107992c29"', 'person' => ['id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"', 'name' => 'Young Person'], 'certification' => ['id' => 'CertificationOrient0001', 'etag' => '"rdb64bd3e1ba26d985cfcd7637726ef59"', 'name' => 'Shop Orientation'],
            'state' => 'current', 'validFrom' => CarbonImmutable::now('UTC')->subYear()->format('Y-m-d'), 'validUntil' => null, 'renewableFrom' => null, 'renewableUntil' => null,
            'documents' => [], 'lastGrant' => ['id' => 'GrantGrantGrantGrant01', 'etag' => '"r9f0fefd2feda74b8ee20d05dac5b4528"', 'method' => 'hand', 'grantedBy' => null, 'note' => null, 'grantedAt' => self::at('-1 year'), 'periodStartsOn' => CarbonImmutable::now('UTC')->subYear()->format('Y-m-d'), 'sourceEvent' => null, 'unmetRequirements' => null],
            'refresher' => null, 'revocation' => null, 'neededBy' => [], 'createdAt' => self::at('-1 year'), 'updatedAt' => self::at('-1 year'),
        ]]));

        $page = $this->get('/admin/queues/certificationNotEarned')->assertOk();

        $page->assertSeeInOrder(['Certifications not earned', 'Young Person',
            'href="http://localhost/admin/events/'.$eventId.'#registrant-'.$registrationId.'" data-testid="itemLeadsTo">The registration</a>',
            'data-testid="itemRegistration">Router Table, '.$starts->format('l, F j').'. Needs Wood Shop Safety.</p>'], false);
        $page->assertDontSee('Needs Wood Shop Safety, Shop Orientation');
    }

    public function test_an_item_of_requests_from_instructors_says_what_was_asked_of_which_class_and_opens_the_request(): void
    {
        $this->holding(PermissionKey::EventsEventChangeRequestView, PermissionKey::EventsEventChangeRequestMineView);
        $requestId = 'RequestRequestRequest01';
        $eventId = 'EventEventEventEventEv01';
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(9)->setTime(14, 0);
        $this->api->answer('GET', '/api/v1/queues/instructorRequests/items', 200, self::page([
            self::item(['queueKey' => 'instructorRequests', 'record' => ['type' => 'eventChangeRequest', 'id' => $requestId, 'etag' => '"r89519367f49e4ac666ea769fd9ffbe38"'], 'person' => ['id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"', 'name' => 'Sample Teacher']]),
        ]));
        $this->api->answer('GET', '/api/v1/eventChangeRequests/'.$requestId, 200, [
            'id' => $requestId,
            'etag' => '"r89519367f49e4ac666ea769fd9ffbe38"', 'event' => ['id' => $eventId, 'etag' => '"ra22c833f1990ce1c3c37b9c5afbc8711"', 'name' => 'Router Table'], 'requestedBy' => ['id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"', 'name' => 'Sample Teacher'], 'type' => 'cancel',
            'reason' => 'Too few registered.', 'state' => 'pending', 'automatic' => false, 'createdAt' => self::at('-1 day'),
        ]);
        $this->api->answer('GET', '/api/v1/events/'.$eventId, 200, [...C::event('router', 'Router Table', $starts), 'id' => $eventId, 'etag' => '"ra22c833f1990ce1c3c37b9c5afbc8711"']);

        $page = $this->get('/admin/queues/instructorRequests')->assertOk();

        $page->assertSeeInOrder(['Requests from instructors', 'Sample Teacher',
            'href="http://localhost/admin/events/'.$eventId.'/changeRequests/'.$requestId.'?from='.rawurlencode('/admin/queues/instructorRequests').'" data-testid="itemLeadsTo">The request</a>',
            'data-testid="itemRegistration">Asked to cancel Router Table, '.$starts->format('l, F j').'.</p>'], false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/eventChangeRequests'), 'The request is read by itself, and no list is paged for it.');
    }

    public function test_an_item_of_attendance_due_names_the_class_its_first_day_and_who_teaches_it_and_opens_its_attendance(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $eventId = 'EventEventEventEventEv01';
        $starts = CarbonImmutable::now('UTC')->startOfDay()->subDays(4)->setTime(14, 0);
        $this->api->answer('GET', '/api/v1/queues/attendanceDue/items', 200, self::page([
            self::item(['queueKey' => 'attendanceDue', 'record' => ['type' => 'event', 'id' => $eventId, 'etag' => '"ra22c833f1990ce1c3c37b9c5afbc8711"'], 'person' => null]),
        ]));
        $this->api->answer('GET', '/api/v1/events/'.$eventId, 200, [...C::event('router', 'Router Table', $starts), 'id' => $eventId, 'etag' => '"ra22c833f1990ce1c3c37b9c5afbc8711"',
            'instructors' => [['id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"', 'name' => 'Sample Teacher', 'hasPhoto' => false]]]);

        $page = $this->get('/admin/queues/attendanceDue')->assertOk();

        $page->assertSeeInOrder(['Attendance due', 'A class whose attendance is due',
            'href="http://localhost/admin/events/'.$eventId.'/attendance" data-testid="itemLeadsTo">The attendance</a>',
            'data-testid="itemRegistration">Router Table, '.$starts->format('l, F j').'. Taught by Sample Teacher.</p>'], false);
    }

    public function test_a_plugins_fault_leads_to_its_plugin_and_the_backup_watchs_line_to_backups(): void
    {
        $this->holding(PermissionKey::SystemLogEntryView, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemBackupView);
        $faults = '/api/v1/queues/systemFaults/items';
        $about = static fn (string $type, string $id, array $fields): array => self::item(['id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"', 'queueKey' => 'systemFaults', 'record' => ['type' => $type, 'id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"'], 'person' => null, ...$fields]);
        $this->api->answer('GET', $faults, 200, self::page([
            $about('pluginFault', 'FaultFaultFaultFault01', ['pluginId' => 'PluginTestTestTestTes01']),
            $about('logEntry', 'LineLineLineLineLine01', ['staleBackup' => true]),
            $about('logEntry', 'LineLineLineLineLine02', ['staleBackup' => false]),
        ]));

        $page = $this->get('/admin/queues/systemFaults')->assertOk();

        $page->assertSee('href="http://localhost/admin/plugins/PluginTestTestTestTes01"', false)->assertSee('The plugin and its problems');
        $page->assertSee('href="http://localhost/admin/backups"', false);
        $page->assertDontSee('href="http://localhost/admin/log?id=LineLineLineLineLine01"', false);
        $page->assertSee('href="http://localhost/admin/log?id=LineLineLineLineLine02"', false);
    }

    public function test_a_security_events_item_says_what_was_refused_against_what_and_how_often_and_leads_to_its_own_page(): void
    {
        $this->holding(PermissionKey::SystemBlockedAddressView, PermissionKey::SystemSecurityEventView);
        $events = '/api/v1/queues/securityEvents/items';
        $event = static fn (string $id, array $facts): array => self::item(['id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"', 'queueKey' => 'securityEvents', 'record' => ['type' => 'securityEvent', 'id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"'], 'person' => null, 'securityEvent' => $facts]);
        $this->api->answer('GET', $events, 200, self::page([
            $event('EventEventEventEvent01', ['type' => 'overLimit', 'rateLimitClass' => 'signIn', 'countedBy' => 'address', 'count' => 14, 'subject' => '192.0.2.10']),
            $event('EventEventEventEvent02', ['type' => 'wrongPassword', 'rateLimitClass' => null, 'countedBy' => null, 'count' => 1, 'subject' => null]),
        ]));

        $page = $this->get('/admin/queues/securityEvents')->assertOk();

        $page->assertSee('Too many attempts, 14 times')->assertSee('Sign in, per IP address')->assertSee('<code>192.0.2.10</code>', false);
        $page->assertSee('Wrong passwords from one IP address, once')->assertSee('Not shown to you');
        $page->assertSee('href="http://localhost/admin/queues/securityEvents/events/EventEventEventEvent01"', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="itemLeadsTo"'));
        $this->assertStringNotContainsString('href="http://localhost/admin/limits" data-testid="itemLeadsTo"', (string) $page->getContent());
        self::assertNothingInline($page);
    }

    public function test_a_security_events_item_leads_nowhere_for_a_person_who_may_not_see_the_rate_limits(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues/securityEvents/items', 200, self::page([
            self::item(['id' => 'EventEventEventEvent01', 'queueKey' => 'securityEvents', 'record' => ['type' => 'securityEvent', 'id' => 'EventEventEventEvent01', 'etag' => '"r5e016d2b1e04cc76999d6001786662e4"'], 'person' => null,
                'securityEvent' => ['type' => 'badCredential', 'rateLimitClass' => null, 'countedBy' => null, 'count' => 20, 'subject' => null]]),
        ]));

        $page = $this->get('/admin/queues/securityEvents')->assertOk();

        $page->assertSee('data-testid="eventCount">20<', false)->assertSee('Not shown to you');
        $page->assertDontSee('data-testid="itemLeadsTo"', false);
    }

    public function test_a_security_event_counted_for_a_sign_in_address_shows_the_fingerprint_the_api_gives(): void
    {
        $this->holding(PermissionKey::SystemSecurityEventView);
        $this->api->answer('GET', '/api/v1/securityEvents/EventEventEventEvent01', 200, [
            'id' => 'EventEventEventEvent01',
            'etag' => '"r5e016d2b1e04cc76999d6001786662e4"', 'type' => 'wrongPasswordForAddress', 'rateLimitClass' => null, 'countedBy' => null,
            'subject' => 'address:5f0c1e2d3b4a', 'count' => 31, 'firstCountedAt' => self::at('-2 hours'), 'lastCountedAt' => self::at('-1 hour'),
        ]);

        $page = $this->get('/admin/queues/securityEvents/events/EventEventEventEvent01')->assertOk();

        $page->assertSee('<code>address:5f0c1e2d3b4a</code>', false)->assertSee('data-testid="count">31<', false);
        $page->assertDontSee('href="http://localhost/admin/limits/blocked"', false);
    }

    public function test_a_security_event_is_read_by_its_id_and_leads_a_holder_of_blocking_to_the_blocked_addresses(): void
    {
        $this->holding(PermissionKey::SystemBlockedAddressView, PermissionKey::SystemSecurityEventView, PermissionKey::SystemBlockedAddressCreate, PermissionKey::SystemBlockedAddressDelete);
        $this->api->answer('GET', '/api/v1/securityEvents/EventEventEventEvent01', 200, [
            'id' => 'EventEventEventEvent01',
            'etag' => '"r5e016d2b1e04cc76999d6001786662e4"', 'type' => 'overLimit', 'rateLimitClass' => 'signIn', 'countedBy' => 'address', 'subject' => '192.0.2.10',
            'count' => 14, 'firstCountedAt' => self::at('-3 hours'), 'lastCountedAt' => self::at('-1 hour'),
        ]);
        $this->api->answer('GET', '/api/v1/securityEvents/EventEventEventEvent02', 404, self::refusal('notFound', 'There is no such security event.'));

        $page = $this->get('/admin/queues/securityEvents/events/EventEventEventEvent01')->assertOk();
        $gone = $this->get('/admin/queues/securityEvents/events/EventEventEventEvent02');

        $page->assertSee('<code>192.0.2.10</code>', false)->assertSee(self::shown('-3 hours'))->assertSee(self::shown('-1 hour'));
        $page->assertSee('href="http://localhost/admin/limits/blocked"', false);
        $page->assertHeader('Cache-Control', 'no-store, private');
        self::assertNothingInline($page);
        $gone->assertNotFound()->assertSee('There is no such security event.');
    }

    public function test_a_security_event_draws_the_blocked_addresses_disabled_for_a_person_who_may_not_block(): void
    {
        $event = [
            'id' => 'EventEventEventEvent01',
            'etag' => '"r5e016d2b1e04cc76999d6001786662e4"', 'type' => 'overLimit', 'rateLimitClass' => 'signIn', 'countedBy' => 'address', 'subject' => '192.0.2.10',
            'count' => 14, 'firstCountedAt' => self::at('-3 hours'), 'lastCountedAt' => self::at('-1 hour'),
        ];
        $this->holding(PermissionKey::SystemSecurityEventView);
        $this->api->answer('GET', '/api/v1/securityEvents/EventEventEventEvent01', 200, $event);

        $page = $this->get('/admin/queues/securityEvents/events/EventEventEventEvent01')->assertOk();

        self::assertControlDisabled($page, 'blockedAddresses');
        $page->assertDontSee('href="http://localhost/admin/limits/blocked"', false);
        $this->assertControlsDisabledNotLeftOut('/admin/queues/securityEvents/events/EventEventEventEvent01', [PermissionKey::SystemBlockedAddressView, PermissionKey::SystemSecurityEventView], function () use ($event): void {
            $this->api->answer('GET', '/api/v1/securityEvents/EventEventEventEvent01', 200, $event);
        });
    }

    public function test_a_security_event_stands_under_the_head_with_back_alone_to_its_queue_and_no_save(): void
    {
        $this->holding(PermissionKey::SystemBlockedAddressView, PermissionKey::SystemSecurityEventView);
        $this->api->answer('GET', '/api/v1/securityEvents/EventEventEventEvent01', 200, self::securityEvent());

        $html = (string) $this->get('/admin/queues/securityEvents/events/EventEventEventEvent01')->assertOk()->getContent();

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('data-testid="recordHead"', $head);
        $this->assertStringContainsString('href="http://localhost/admin/queues/securityEvents" title="Back to Security events" data-testid="back"', $head);
        $this->assertStringNotContainsString('data-testid="place"', $head, 'No list holds security events, so the head draws Back alone.');
        $this->assertStringContainsString('href="http://localhost/admin/limits/blocked"', $head, 'The way to the blocked addresses stands where Save would.');
        $this->assertStringNotContainsString('data-testid="save"', $head, 'A security event has no field of its own, so no Save.');
        $this->assertStringNotContainsString('data-testid="more"', $head, 'A security event has no act of its own for More.');
        $this->assertStringNotContainsString('data-testid="sectionLinks"', $head, 'One section, so no links.');
        $this->assertSame(1, substr_count($html, 'What happened, and how often'), 'The one section is its card, with one heading.');
        $this->assertMatchesRegularExpression('#data-testid="eventFacts".*>Limit<.*data-testid="subject"><code>192\.0\.2\.10</code>.*data-testid="count">14<#s', $html);
    }

    public function test_a_security_events_back_leads_to_the_admin_page_it_was_opened_from_and_never_elsewhere(): void
    {
        $this->holding(PermissionKey::SystemSecurityEventView);
        foreach (range(1, 5) as $read) {
            $this->api->answer('GET', '/api/v1/securityEvents/EventEventEventEvent01', 200, self::securityEvent());
        }
        $page = '/admin/queues/securityEvents/events/EventEventEventEvent01';
        $person = '/admin/people/'.self::OTHER.'?section=history';
        $queue = '/admin/queues/securityEvents?cursor=abc';

        $this->withHeader('referer', 'http://localhost'.$person)->get($page)
            ->assertStatus(303)->assertRedirect('http://localhost'.$page.'?'.ListAddress::FIELD.'='.rawurlencode($person));
        $this->withHeader('referer', '');
        $fromPerson = InPlace::part((string) $this->get($page.'?'.ListAddress::FIELD.'='.rawurlencode($person))->assertOk()->getContent(), 'eventHead');
        $fromQueue = InPlace::part((string) $this->get($page.'?'.ListAddress::FIELD.'='.rawurlencode($queue))->assertOk()->getContent(), 'eventHead');
        $untrusted = [];
        foreach (['https://elsewhere.example.org/admin/people', '//elsewhere.example.org/admin/people', '/portal/profile'] as $from) {
            $untrusted[$from] = InPlace::part((string) $this->get($page.'?'.ListAddress::FIELD.'='.rawurlencode($from))->assertOk()->getContent(), 'eventHead');
        }

        $this->assertStringContainsString('href="'.e($person).'" title="Back to '.OpenedFrom::ELSEWHERE.'" data-testid="back"', $fromPerson);
        $this->assertStringContainsString('href="'.e($queue).'" title="Back to Security events" data-testid="back"', $fromQueue);
        foreach ($untrusted as $from => $head) {
            $this->assertStringContainsString('href="http://localhost/admin/queues/securityEvents" title="Back to Security events" data-testid="back"', $head, "{$from} is not believed as the way back.");
            $this->assertStringNotContainsString('href="'.e($from).'"', $head);
        }
    }

    public function test_a_holder_of_the_queues_settings_is_led_to_them_from_the_queue(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView);
        $this->api->answer('GET', self::ITEMS, 200, self::page([]));

        $this->get('/admin/queues/guardianMissing')->assertSee('href="http://localhost/admin/queues/guardianMissing/settings"', false);
    }

    public function test_the_queues_settings_are_not_offered_to_a_person_who_may_not_manage_them(): void
    {
        $this->holding(PermissionKey::SystemQueueItemMineEdit, PermissionKey::SystemQueueItemMineRelease, PermissionKey::SystemQueueItemMineTake, PermissionKey::SystemQueueItemMineView);
        $this->api->answer('GET', self::ITEMS, 200, self::page([]));

        $page = $this->get('/admin/queues/guardianMissing')->assertOk()->assertDontSee('/settings"', false)->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Needs Attention lists</span>', false);
        self::assertControlDisabled($page, 'listSettings');
        $this->assertControlsDisabledNotLeftOut('/admin/queues/guardianMissing', [PermissionKey::SystemQueueItemMineEdit, PermissionKey::SystemQueueItemMineRelease, PermissionKey::SystemQueueItemMineTake, PermissionKey::SystemQueueItemMineView], function (): void {
            $this->api->answer('GET', self::ITEMS, 200, self::page([]));
        });
    }

    public function test_every_queues_settings_are_listed_from_the_catalogue_for_a_holder_who_works_none(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView);
        foreach (array_diff(array_map(static fn (QueueKey $key): string => $key->value, QueueKey::cases()), ['securityEvents', 'disputes']) as $key) {
            $this->api->answer('GET', '/api/v1/queues/'.$key, 200, self::queue($key, ['roleIds' => ['RoleRoleRoleRoleRole01']]));
        }
        $this->api->answer('GET', '/api/v1/queues/securityEvents', 403, self::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, ['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);
        $this->api->answer('GET', '/api/v1/queues/disputes', 404, self::refusal('notFound', 'There is no such queue.'));

        $page = $this->get('/admin/queues')->assertOk();

        $page->assertDontSee('/admin/queues/disputes/settings', false)->assertDontSee('There is no such queue.');

        $page->assertSee('<span class="nav-link-title">Needs Attention lists</span>', false);
        $page->assertSee('href="http://localhost/admin/queues/goneQuiet">Gone quiet</a>', false)->assertSee('goneQuiet/settings" data-mh-modal="" data-mh-target="queuesList">Settings', false)->assertSee('Handled by 1 role')->assertSee('Sends nothing to chat');
        $page->assertSee('Give your second factor again.')
            ->assertSee('data-testid="confirmDialog"', false)->assertSee('href="#confirmDialog"', false);
        self::assertNothingInline($page);
    }

    public function test_a_queues_settings_show_its_roles_and_posting_and_send_only_what_was_changed(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $path = '/api/v1/queues/guardianMissing';
        $this->api->always('GET', $path, 200, self::queue('guardianMissing', ['roleIds' => ['RoleRoleRoleRoleRole01']]));
        $this->api->answer('GET', '/api/v1/roles', 200, self::page([self::role('RoleRoleRoleRoleRole01', 'Membership'), self::role('RoleRoleRoleRoleRole02', 'Board member')]));
        $this->api->answer('GET', '/api/v1/plugins', 200, self::page([self::transport('ChatChatChatChatChat01', 'Sample chat')]));
        $this->api->answer('PATCH', $path, 200, self::queue('guardianMissing'));
        $drawn = ['roleIds' => ['RoleRoleRoleRoleRole01'], 'mode' => 'none'];

        $page = $this->get('/admin/queues/guardianMissing/settings')->assertOk();
        $this->post('/admin/queues/guardianMissing/settings', ['etag' => self::TAG, 'roleIds' => ['RoleRoleRoleRoleRole01'], 'mode' => 'none', 'places' => [['pluginId' => '', 'place' => '']], 'drawn' => $drawn])
            ->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->post('/admin/queues/guardianMissing/settings', ['etag' => self::TAG, 'roleIds' => ['RoleRoleRoleRoleRole01'], 'mode' => 'dailySummary', 'places' => [['pluginId' => 'ChatChatChatChatChat01', 'place' => 'adminChannel'], ['pluginId' => '', 'place' => '']], 'drawn' => $drawn])
            ->assertRedirect('http://localhost/admin/queues/guardianMissing/settings')->assertSessionHas('admin.done', 'The list\'s settings were saved.');

        $this->assertMatchesRegularExpression('#name="roleIds\[\]" value="RoleRoleRoleRoleRole01"\s+checked#', (string) $page->getContent());
        $page->assertSee('Board member')->assertSee('Sample chat')->assertSee('name="drawn[mode]" value="none"', false);
        $this->assertSame(['capability' => 'messageTransportInterface', 'state' => 'inUse', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/plugins')[0]['query']);
        $this->assertCount(1, $this->api->callsTo('PATCH', $path));
        $this->assertSame(['posting' => ['mode' => 'dailySummary', 'sharedPlaces' => [['pluginId' => 'ChatChatChatChatChat01', 'place' => 'adminChannel']]]], $this->api->callsTo('PATCH', $path)[0]['body'], 'The roles, not changed, are not sent.');
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_a_queues_settings_draw_the_roles_and_chat_services_disabled_where_they_may_not_be_listed_and_a_save_keeps_them(): void
    {
        $path = '/api/v1/queues/guardianMissing';
        $queue = self::queue('guardianMissing', ['roleIds' => ['RoleRoleRoleRoleRole01'], 'posting' => ['mode' => 'eachItem', 'sharedPlaces' => [['pluginId' => 'ChatChatChatChatChat01', 'place' => 'adminChannel']]]]);
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView);
        $this->api->always('GET', $path, 200, $queue);

        $page = $this->get('/admin/queues/guardianMissing/settings')->assertOk();

        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#type="checkbox" value="RoleRoleRoleRoleRole01"\s+checked\s+disabled#', $html, 'The role is drawn ticked and disabled.');
        $this->assertMatchesRegularExpression('#id="place-0-pluginId" name="places\[0\]\[pluginId\]"[^>]*disabled aria-describedby="place-0-pluginId-hint"#', $html, 'The chat service is drawn disabled.');
        $this->assertStringContainsString('value="add places" formnovalidate data-mh-repeater-add disabled aria-describedby="transportsNoPermission">+ Add channel</button>', $html, 'Add is drawn disabled.');
        $page->assertSee('<p class="form-hint" id="transportsNoPermission">'.NoPermission::WORDS.'</p>', false);
        $page->assertSee('<input type="hidden" name="places[0][pluginId]" value="ChatChatChatChatChat01">', false);
        $this->post('/admin/queues/guardianMissing/settings', ['etag' => self::TAG,
            'roleIds' => ['RoleRoleRoleRoleRole01'], 'mode' => 'eachItem', 'places' => [['pluginId' => 'ChatChatChatChatChat01', 'place' => 'adminChannel'], ['pluginId' => '', 'place' => '']],
            'drawn' => ['roleIds' => ['RoleRoleRoleRoleRole01'], 'mode' => 'eachItem', 'places' => [['pluginId' => 'ChatChatChatChatChat01', 'place' => 'adminChannel']]],
        ])->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->assertCount(0, $this->api->callsTo('PATCH', $path));
        $this->assertControlsDisabledNotLeftOut('/admin/queues/guardianMissing/settings', [PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView], function () use ($path, $queue): void {
            $this->api->always('GET', $path, 200, $queue);
            $this->api->answer('GET', '/api/v1/roles', 200, self::page([self::role('RoleRoleRoleRoleRole01', 'Membership')]));
            $this->api->answer('GET', '/api/v1/plugins', 200, self::page([self::transport('ChatChatChatChatChat01', 'Sample chat')]));
        });
    }

    public function test_a_queues_settings_change_the_api_refuses_comes_back_in_its_words_with_what_was_chosen(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView);
        $path = '/api/v1/queues/unreachable';
        $this->api->always('GET', $path, 200, self::queue('unreachable', ['roleIds' => ['RoleRoleRoleRoleRole01']]));
        $this->api->answer('PATCH', $path, 422, self::refusal('unknownReference', 'One of the roles is not on record.', ['roleIds.1' => 'No such role.']));

        $this->post('/admin/queues/unreachable/settings', ['etag' => self::TAG, 'roleIds' => ['RoleRoleRoleRoleRole01', 'NoRoleNoRoleNoRoleNo01'], 'mode' => 'eachItem'])->assertRedirect('http://localhost/admin/queues/unreachable/settings');
        $page = $this->get('/admin/queues/unreachable/settings')->assertOk();

        $this->assertSame(['roleIds' => ['NoRoleNoRoleNoRoleNo01', 'RoleRoleRoleRoleRole01'], 'posting' => ['mode' => 'eachItem', 'sharedPlaces' => []]], $this->api->callsTo('PATCH', $path)[0]['body']);
        $page->assertSee('One of the roles is not on record.')->assertSee('data-code="unknownReference"', false);
        $this->assertMatchesRegularExpression('#value="eachItem"\s+required\s+checked#', (string) $page->getContent());
        $page->assertSee('<p class="form-hint" id="rolesNoPermission">'.NoPermission::WORDS.'</p>', false);
        $this->assertMatchesRegularExpression('#<input class="form-check-input" type="checkbox" value="RoleRoleRoleRoleRole01"\s+checked\s+disabled#', (string) $page->getContent(), 'A role the person may not see is drawn disabled.');
        $page->assertSee('<input type="hidden" name="roleIds[]" value="RoleRoleRoleRoleRole01">', false);
        $page->assertSee('data-mh-modal-refusal', false);
        $this->post('/admin/queues/unreachable/settings', ['etag' => self::TAG, 'mode' => 'often'])->assertSessionHas('admin.refusal.fields', ['posting.mode' => 'Choose what the list sends to chat.']);
        $this->assertCount(1, $this->api->callsTo('PATCH', $path));
    }

    public function test_a_queues_settings_the_api_will_not_read_are_its_refusal(): void
    {
        $this->holding(PermissionKey::SystemQueueItemMineEdit, PermissionKey::SystemQueueItemMineRelease, PermissionKey::SystemQueueItemMineTake, PermissionKey::SystemQueueItemMineView);
        $this->api->answer('GET', '/api/v1/queues/goneQuiet', 403, self::refusal('permissionMissing', 'You may not change queues.'));

        $this->get('/admin/queues/goneQuiet/settings')->assertForbidden()->assertSee('You may not change queues.')->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Needs Attention lists</span>', false);
        $this->get('/admin/queues/noSuchQueue/settings')->assertNotFound();
    }

    /**
     * A queue as readQueue answers it.
     *
     * @param  string  $key  Its key.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function queue(string $key, array $fields = []): array
    {
        return ['key' => $key, 'etag' => '"raa5b854da4298aa921fdaa22d874d7a7"', 'count' => 0, 'oldestSince' => null, 'roleIds' => [], 'posting' => ['mode' => 'none', 'sharedPlaces' => []], ...$fields];
    }

    /**
     * A role as listRoles answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function role(string $id, string $name): array
    {
        return ['id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"', 'name' => $name, 'permissions' => [], 'needsCertifications' => [], 'createdAt' => self::at('-10 days'), 'updatedAt' => self::at('-9 days')];
    }

    /**
     * A message transport as listPlugins answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function transport(string $id, string $name): array
    {
        return PluginAnswers::withSettings([
            'id' => $id,
            'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"', 'name' => $name, 'capability' => 'messageTransportInterface', 'interfaceVersion' => '1', 'accessRuleVersion' => null, 'state' => 'inUse', 'fits' => true, 'unfitReason' => null, 'noDevelopmentMode' => false, 'devMode' => false, 'devModeCredentials' => null,
            'abilities' => ['carriesChat', 'toSharedPlace'], 'settings' => [], 'leastAuthority' => null, 'incomingWebhookAddress' => null, 'listensTo' => [], 'recentFaultCount' => 0,
        ]);
    }

    /**
     * A queue item about a person, as the API answers it.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function item(array $fields = []): array
    {
        return [
            'id' => self::ITEM,
            'etag' => '"rbdbebf6107209840179ef679fe4c8dc6"',
            'queueKey' => 'guardianMissing',
            'record' => ['type' => 'person', 'id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"'],
            'person' => ['id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"', 'name' => 'Young Person'],
            'since' => self::at('-1 day'),
            'takenBy' => null,
            'takenAt' => null,
            'notes' => [],
            'securityEvent' => null,
            'pluginId' => null,
            'staleBackup' => null,
            'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'instructorEarning' => null, 'eventListing' => null, 'sourceRoll' => null, 'unitToClear' => null,
            ...$fields,
        ];
    }

    /**
     * A security event of a limit counted by address, as readSecurityEvent answers it.
     *
     * @return array<string, mixed>
     */
    private static function securityEvent(): array
    {
        return [
            'id' => 'EventEventEventEvent01',
            'etag' => '"r5e016d2b1e04cc76999d6001786662e4"', 'type' => 'overLimit', 'rateLimitClass' => 'signIn', 'countedBy' => 'address', 'subject' => '192.0.2.10',
            'count' => 14, 'firstCountedAt' => self::at('-3 hours'), 'lastCountedAt' => self::at('-1 hour'),
        ];
    }
}
