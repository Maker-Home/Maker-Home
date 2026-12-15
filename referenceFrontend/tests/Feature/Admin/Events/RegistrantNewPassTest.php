<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\ReissueRegistrantPass;
use App\Http\Middleware\RespondToModal;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * Send a new pass, on a row of the class's registrations card (docs/design.md EVT-33): offered on each
 * row the server says has a working class pass and is not canceled, and on no other; drawn disabled for
 * an admin who may not send one; the press sends `reissueRegistrationPass` with the row's own idempotency
 * key and redraws the card in place, where the row says the new pass is on its way; a refusal is drawn
 * on its row in the server's words.
 */
final class RegistrantNewPassTest extends EventsScreenTestCase
{
    public function test_the_box_is_on_each_row_with_a_working_pass_and_on_none_without_or_canceled(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView, PermissionKey::EventsEventRegistrationReissuePass, PermissionKey::EventsEventRegistrationMineReissuePass);
        $this->scriptPage();

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-testid="registrantNewPass"'), 'The row with a pass, and no other.');
        $this->assertStringContainsString('id="registrantNewPass'.A::id('first').'"', $html);
        $this->assertStringContainsString('Send Sample Member a new pass?', $html);
        $this->assertStringContainsString('It goes to the address their confirmation went to, and the pass they have now stops working.', $html);
        $this->assertStringContainsString('action="http://localhost/admin/events/'.self::EVENT.'/registrations/'.A::id('first').'/passes" data-mh-target="registrantsList"', $html);
    }

    public function test_the_box_is_drawn_disabled_for_an_admin_who_may_not_send_a_pass(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView);
        $this->scriptPage();

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        self::assertControlDisabled($page, 'registrantNewPass');
        $page->assertDontSee('/passes"', false);
        $this->assertControlsDisabledNotLeftOut('/admin/events/'.self::EVENT, [PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView], function (): void {
            $this->scriptPage();
            $this->api->fallback('GET', '/api/v1/courses/'.self::COURSE.'/instructors', 200, A::list([['etag' => '"r7891c37ecae50b56d02402d1089c57ec"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
        });
    }

    public function test_send_asks_for_a_new_pass_with_its_key_and_redraws_the_row_saying_it_is_on_its_way(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView, PermissionKey::EventsEventRegistrationReissuePass, PermissionKey::EventsEventRegistrationMineReissuePass);
        $id = A::id('first');
        $this->api->respond('POST', '/api/v1/eventRegistrations/'.$id.'/reissuePass', 202, self::registration());
        $page = url('/admin/events/'.self::EVENT);

        $this->call('POST', '/admin/events/'.self::EVENT.'/registrations/'.$id.'/passes', ['idempotencyKey' => str_repeat('ab', 16)], [], [], InPlace::pressed('registrantsList', $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->assertSame(str_repeat('ab', 16), $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$id.'/reissuePass')[0]['headers']['Idempotency-Key']);

        $this->scriptPage();
        $html = (string) $this->get('/admin/events/'.self::EVENT, InPlace::read('registrantsList'))->assertOk()->getContent();
        $card = InPlace::part($html, 'registrantsList');
        $this->assertStringContainsString('data-testid="registrantPassSent">'.e(ReissueRegistrantPass::DONE).'</p>', $card);
        $this->assertStringNotContainsString('id="registrantNewPass'.$id.'"', $card);
        $this->assertStringNotContainsString('mhp_', $html);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function refusals(): array
    {
        return [
            'no pass to replace' => [422, 'passNotIssued', 'This registration has no pass to replace.'],
            'too many' => [429, 'overLimit', 'Too many messages to that address just now. Try again in 20 minutes.'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_is_drawn_on_its_row_in_the_servers_words(int $status, string $code, string $words): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView, PermissionKey::EventsEventRegistrationReissuePass, PermissionKey::EventsEventRegistrationMineReissuePass);
        $id = A::id('first');
        $this->api->respond('POST', '/api/v1/eventRegistrations/'.$id.'/reissuePass', $status, A::refusal($code, $words));
        $this->call('POST', '/admin/events/'.self::EVENT.'/registrations/'.$id.'/passes', ['idempotencyKey' => str_repeat('cd', 16)], [], [], InPlace::pressed('registrantsList', url('/admin/events/'.self::EVENT)))->assertStatus(303);

        $this->scriptPage();
        $html = (string) $this->get('/admin/events/'.self::EVENT, InPlace::read('registrantsList'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="registrant-'.$id.'".*?data-testid="registrantNewPassRefused">.*?'.preg_quote(e($words), '#').'#s', InPlace::part($html, 'registrantsList'));
    }

    /**
     * Script the event's page: a published event, a registration with a working pass, one without, and a
     * canceled one whose pass the server still dates.
     */
    private function scriptPage(): void
    {
        $row = static fn (string $word, string $name, string $state, bool $pass): array => [
            'id' => A::id($word),
            'etag' => '"re22ef82f8e4f2597493e9ec338468d7c"', 'person' => A::personSummary($word.'Person', $name), 'state' => $state, 'toSign' => [],
            'createdAt' => A::MOMENT, 'guestCount' => 0, 'passIssuedAt' => $pass ? A::MOMENT : null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false,
        ];
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT.'/registrations', 200, A::list([
            $row('first', 'Sample Member', 'confirmed', true),
            $row('second', 'Second Person', 'confirmed', false),
            $row('third', 'Gone Person', 'canceled', true),
        ]));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT.'/purchases', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/waitlistEntries', 200, A::list([]));
    }

    /**
     * The registration as `reissueRegistrationPass` answers it.
     *
     * @return array<string, mixed>
     */
    private static function registration(): array
    {
        return [
            'id' => A::id('first'),
            'etag' => '"rfdfb6b529b2b34853814aed70cd6ddf1"', 'event' => ['id' => self::EVENT, 'etag' => '"r57c702a7a5244f7c346d007ad05c52c2"', 'name' => 'Safety class one'], 'person' => A::personSummary('firstPerson', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'nonmember', 'price' => ['amount' => 2000, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'classReview' => null, 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => true, 'eventStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'passIssuedAt' => A::MOMENT, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ];
    }
}
