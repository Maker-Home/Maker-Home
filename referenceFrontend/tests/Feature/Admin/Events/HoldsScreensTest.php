<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\LetHoldGo;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CreditAnswers;

/**
 * The seats being held, on the admins' page of an event (docs/design.md EVT-6, SEC-13): each hold with its
 * seats, since and until when, and whether it is being paid, drawn only for an admin the API says may see
 * every registration; "Let go" offered only to one it says may manage them, which lets the hold go and
 * says so, or draws the server's refusal.
 */
final class HoldsScreensTest extends EventsScreenTestCase
{
    public function test_an_admin_who_may_see_registrations_sees_each_hold_with_release_disabled(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView);
        $this->scriptPage();

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSeeInOrder(['Seats being held', 'Seats', 'Since', 'Until', 'Paying', '3', 'No', '1', 'Yes']);
        self::assertControlDisabled($page, 'letHoldGo');
        $page->assertDontSee('/purchases/', false);
        $this->assertControlsDisabledNotLeftOut('/admin/events/'.self::EVENT, [PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView], function (): void {
            $this->scriptPage();
            $this->api->fallback('GET', '/api/v1/courses/'.self::COURSE.'/instructors', 200, A::list([['etag' => '"r93ff465696a373a03886c80d6b9225e0"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
        });
        $this->assertSame('50', $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT.'/purchases')[0]['query']['limit']);
    }

    public function test_an_admin_who_may_manage_registrations_lets_a_hold_go(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView, PermissionKey::EventsEventPurchaseDelete, PermissionKey::EventsEventRegistrationCreate);
        $this->scriptPage();
        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'data-testid="letHoldGo"'));
        $this->assertStringContainsString('action="http://localhost/admin/events/'.self::EVENT.'/holds/'.A::id('held').'/cancellation"', $html);
        $this->api->answer('DELETE', '/api/v1/events/'.self::EVENT.'/purchases/'.A::id('held'), 200, self::hold('held', 3, false, 'canceled'));

        $this->post('/admin/events/'.self::EVENT.'/holds/'.A::id('held').'/cancellation')->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/events/'.self::EVENT.'/purchases/'.A::id('held')));
        $this->scriptPage();
        $this->get('/admin/events/'.self::EVENT)->assertSee(LetHoldGo::DONE);
    }

    public function test_a_refused_let_go_is_drawn_in_the_servers_words(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView, PermissionKey::EventsEventPurchaseDelete, PermissionKey::EventsEventRegistrationCreate);
        $this->api->answer('DELETE', '/api/v1/events/'.self::EVENT.'/purchases/'.A::id('paying'), 409, A::refusal('paymentUnderWay', 'The payment for this is still going through. Wait for it to finish.'));

        $this->post('/admin/events/'.self::EVENT.'/holds/'.A::id('paying').'/cancellation')->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $this->scriptPage();
        $this->get('/admin/events/'.self::EVENT)->assertSeeInOrder(['Seats being held', 'The payment for this is still going through. Wait for it to finish.']);
    }

    public function test_an_admin_who_may_not_see_registrations_sees_no_holds_and_nothing_is_asked(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $this->get('/admin/events/'.self::EVENT)->assertOk()->assertDontSee('Seats being held');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT.'/purchases'));
    }

    /**
     * Script the event's page: a published event, nobody registered, and two holds.
     */
    private function scriptPage(): void
    {
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]));
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT.'/registrations', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT.'/purchases', 200, A::list([self::hold('held', 3, false), self::hold('paying', 1, true)]));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/waitlistEntries', 200, A::list([]));
    }

    /**
     * A hold of seats as listEventPurchases answers it.
     *
     * @param  string  $word  Its id's word.
     * @param  int  $seats  Its seats.
     * @param  bool  $paying  Whether it is being paid.
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private static function hold(string $word, int $seats, bool $paying, string $state = 'open'): array
    {
        $money = C::money(0);

        return CreditAnswers::purchase([
            'id' => A::id($word),
            'etag' => '"r1122efbbccc875e7041cee1baa943f19"', 'type' => 'eventRegistration', 'state' => $state, 'expiresAt' => self::at('+10 minutes'),
            'subject' => ['type' => 'event', 'id' => self::EVENT, 'etag' => '"r73a31530637268ba72c98b889e5db485"', 'name' => 'Sample class'], 'quantity' => $seats,
            'price' => ['lines' => [], 'beforeTax' => $money, 'tax' => $money, 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => $paying, 'savesMethod' => false, 'checkoutUse' => 'singlePayments', 'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => $state === 'canceled' ? A::MOMENT : null,
        ]);
    }
}
