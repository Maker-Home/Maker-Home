<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Registrations\ReissuePass;
use App\Http\Controllers\Portal\Registrations\ShowRegistrations;
use App\Http\Middleware\RespondToModal;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * Send a new pass, on the person's page of registrations (docs/design.md EVT-33): offered on each
 * registration the server says has a working class pass and is not canceled, coming up or past, and on
 * no other; the press sends `reissueRegistrationPass` with the box's own idempotency key and redraws the
 * row in place saying the new pass is on its way; a refusal is drawn on its row in the server's words;
 * and a press whose outcome is not known gives the same key back to that box.
 */
final class NewPassTest extends PortalTestCase
{
    /**
     * The person stands on no waiting list.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/eventWaitlistEntries', 200, A::list([]));
    }

    public function test_the_box_is_on_each_registration_with_a_working_pass_and_on_none_without_or_canceled(): void
    {
        $this->signInAsMember();
        $this->scriptPage();

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'data-testid="newPassBox"'), 'A coming and a past registration with a pass, and no other.');
        $this->assertStringContainsString('id="newPass'.A::id('coming').'"', InPlace::part($html, 'comingList'));
        $this->assertStringContainsString('id="newPass'.A::id('old').'"', InPlace::part($html, 'earlierList'));
        $this->assertStringNotContainsString('id="newPass'.A::id('nopass').'"', $html);
        $this->assertStringNotContainsString('id="newPass'.A::id('dropped').'"', $html);
        $this->assertStringContainsString('action="http://localhost/portal/registrations/'.A::id('coming').'/passes" data-mh-target="'.ShowRegistrations::CANCELED.'"', $html);
        $this->assertStringContainsString('It goes to the address your confirmation went to, and the pass you have now stops working.', $html);
        $this->assertStringContainsString('>Send</button>', $html);
    }

    public function test_a_coming_registration_off_the_drawn_page_of_every_registration_takes_its_pass_from_the_events_yours(): void
    {
        $this->signInAsMember();
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $yours = ['registration' => [...C::yoursRegistration(A::id('coming'), mayCancel: false), 'passIssuedAt' => A::MOMENT], 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false];
        $this->api->respond('GET', '/api/v1/events', 200, A::list([C::event('comingEvent', 'Coming class', $starts, ['yours' => $yours, 'priceFor' => 'nonmember'])]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([self::registration('old', 'An old class', 'confirmed', false)]));

        $coming = InPlace::part((string) $this->get('/portal/registrations')->assertOk()->getContent(), 'comingList');

        $this->assertStringContainsString('id="newPass'.A::id('coming').'"', $coming);
        self::keyOf($coming, 'newPass'.A::id('coming'));
    }

    public function test_send_asks_for_a_new_pass_with_its_key_and_redraws_the_row_saying_it_is_on_its_way(): void
    {
        $this->signInAsMember();
        $id = A::id('coming');
        $this->api->respond('POST', '/api/v1/eventRegistrations/'.$id.'/reissuePass', 202, self::registration('coming', 'Coming class', 'confirmed', true));

        $this->call('POST', '/portal/registrations/'.$id.'/passes', ['idempotencyKey' => str_repeat('ab', 16)], [], [], InPlace::pressed(ShowRegistrations::CANCELED, url('/portal/registrations')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/registrations'));
        $this->assertSame(str_repeat('ab', 16), $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$id.'/reissuePass')[0]['headers']['Idempotency-Key']);

        $this->scriptPage();
        $html = (string) $this->get('/portal/registrations', InPlace::read(ShowRegistrations::CANCELED))->assertOk()->getContent();
        $coming = InPlace::part($html, 'comingList');
        $this->assertStringContainsString('data-testid="newPassSent">'.e(ReissuePass::DONE).'</p>', $coming);
        $this->assertStringNotContainsString('id="newPass'.$id.'"', $coming);
        $this->assertStringContainsString('id="newPass'.A::id('old').'"', InPlace::part($html, 'earlierList'), 'Another row still offers its box.');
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
        $this->signInAsMember();
        $id = A::id('coming');
        $this->api->respond('POST', '/api/v1/eventRegistrations/'.$id.'/reissuePass', $status, A::refusal($code, $words));
        $this->call('POST', '/portal/registrations/'.$id.'/passes', ['idempotencyKey' => str_repeat('cd', 16)], [], [], InPlace::pressed(ShowRegistrations::CANCELED, url('/portal/registrations')))->assertStatus(303);

        $this->scriptPage();
        $html = (string) $this->get('/portal/registrations', InPlace::read(ShowRegistrations::CANCELED))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="newPass'.$id.'".*?data-testid="newPassRefused">.*?'.preg_quote(e($words), '#').'#s', InPlace::part($html, 'comingList'));
        $this->assertSame(1, substr_count($html, 'data-testid="newPassRefused"'), 'Only the row pressed shows it.');
    }

    public function test_after_an_answer_whose_outcome_is_not_known_the_box_sends_the_same_key_and_no_other_box_does(): void
    {
        $this->signInAsMember();
        $id = A::id('coming');
        $this->api->respond('POST', '/api/v1/eventRegistrations/'.$id.'/reissuePass', 503, A::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));
        $key = str_repeat('ef', 16);
        $this->post('/portal/registrations/'.$id.'/passes', ['idempotencyKey' => $key])->assertStatus(303);

        $this->scriptPage();
        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertSame($key, self::keyOf($html, 'newPass'.$id));
        $this->assertNotSame($key, self::keyOf($html, 'newPass'.A::id('old')));
    }

    /**
     * Script the page: a class coming up with a pass and one without, then a past registration with a
     * pass, and a canceled one whose pass the server still dates.
     */
    private function scriptPage(): void
    {
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $yours = static fn (string $word): array => ['yours' => ['registration' => C::yoursRegistration(A::id($word), mayCancel: false), 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false], 'priceFor' => 'nonmember'];
        $this->api->respond('GET', '/api/v1/events', 200, A::list([
            C::event('comingEvent', 'Coming class', $starts, $yours('coming')),
            C::event('nopassEvent', 'No pass class', $starts->modify('+1 day'), $yours('nopass')),
        ]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([
            self::registration('coming', 'Coming class', 'confirmed', true),
            self::registration('nopass', 'No pass class', 'confirmed', false),
            self::registration('old', 'An old class', 'confirmed', true),
            self::registration('dropped', 'A dropped class', 'canceled', true),
        ]));
    }

    /**
     * The idempotency key the box of this id carries.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The box's id.
     */
    private static function keyOf(string $html, string $id): string
    {
        self::assertSame(1, preg_match('#id="'.preg_quote($id, '#').'".*?name="idempotencyKey" value="([0-9a-f]{32})"#s', $html, $found), $id.' carries a key.');

        return $found[1] ?? '';
    }

    /**
     * A registration as listPersonEventRegistrations lists it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its event's title.
     * @param  string  $state  Its state.
     * @param  bool  $pass  Whether the server says it has a working pass.
     * @return array<string, mixed>
     */
    private static function registration(string $word, string $title, string $state, bool $pass): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"rce9efdc958bcc8ef4ca12bb70cef74f1"', 'event' => ['id' => A::id($word.'Event'), 'etag' => '"r24b0c5a61d1963d73e6dfec9540c1b5f"', 'name' => $title],
            'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => $state, 'priceFor' => 'nonmember', 'price' => C::money(2000), 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => null, 'canceledAt' => $state === 'canceled' ? A::MOMENT : null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'eventStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'classReview' => null, 'passIssuedAt' => $pass ? A::MOMENT : null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ];
    }
}
