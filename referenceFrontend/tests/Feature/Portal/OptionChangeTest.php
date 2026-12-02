<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Registrations\OptionPayments;
use App\Support\Kit\NoPermission;
use App\Support\Portal\OptionChangeWords;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CreditAnswers;
use Tests\Support\ItemAnswers;
use Tests\Support\PricingLevelAnswers;

/**
 * Changing the option of a registration, its pricing level (docs/design.md EVT-44, W-134): My registrations
 * offers Change option where the event has several options, drawn disabled with why where the server says
 * it may not be changed now; the form lists each other option with what it costs or gives back, a sold-out one
 * disabled; a change that costs the same or less goes back to the page saying what goes back; a dearer one
 * made by an admin or an instructor goes on to the code the person scans, and that code's page pays it, with
 * no sign-in; a person may pay a dearer one with their saved card, sent the amount the page drew; an admin
 * who may not charge sees that choice disabled; and the cancel box says from when the materials fee is kept.
 */
final class OptionChangeTest extends PortalTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/eventWaitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/eventRegistrations', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/paymentMethods', 200, A::list([]));
    }

    public function test_my_registrations_offers_change_option_where_the_event_has_several(): void
    {
        $this->signInAsMember();
        $this->scriptComing(true);
        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();
        $this->assertStringContainsString('href="http://localhost/portal/registrations/'.A::id('coming').'/option"', $html);
    }

    public function test_my_registrations_draws_change_option_disabled_with_why_where_it_may_not_be_changed(): void
    {
        $this->signInAsMember();
        $this->scriptComing(false);
        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();
        $this->assertStringNotContainsString('/option"', $html);
        $this->assertStringContainsString('data-testid="changeOption"', $html, 'The press is drawn disabled, never left out.');
        $this->assertStringContainsString(e(OptionChangeWords::NOT_ALLOWED), $html);
    }

    public function test_the_form_lists_each_other_option_with_what_it_costs_or_gives_back_and_a_sold_out_one_disabled(): void
    {
        $this->signInAsMember();
        $this->scriptRead();

        $html = (string) $this->get('/portal/registrations/'.A::id('coming').'/option')->assertOk()->getContent();

        $this->assertStringContainsString('Basic', $html);
        $this->assertStringContainsString('$5.00 back', $html);
        $this->assertStringContainsString('$20.00 more, paid before it changes', $html);
        $this->assertStringContainsString(OptionChangeWords::SOLD_OUT, $html);
        $this->assertMatchesRegularExpression('/value="'.A::id('twin').'"[^>]* disabled/', $html, 'The sold-out option cannot be chosen.');
    }

    public function test_a_cheaper_option_goes_back_to_the_page_saying_what_goes_back_with_the_key_and_the_tag(): void
    {
        $this->signInAsMember();
        $id = A::id('coming');
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$id.'/changePricingLevel', 200, ['registration' => ['pricingLevel' => PricingLevelAnswers::summary('Basic', A::id('basic'))] + C::yoursRegistration($id), 'givenBack' => C::money(500), 'heldAsCredit' => null, 'purchase' => null]);

        $this->post('/portal/registrations/'.$id.'/option', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('ab', 16), 'pricingLevelId' => A::id('basic')])
            ->assertStatus(303)->assertRedirect('/portal/registrations')
            ->assertSessionHas('admin.done', 'The option is now Basic. $5.00 is being refunded to the payment method used.');

        $call = $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$id.'/changePricingLevel')[0];
        $body = $call['body'];
        $this->assertIsArray($body);
        $this->assertSame([str_repeat('ab', 16), '"r0a0b0c0d0e0f00112233445566778899"', A::id('basic')], [$call['headers']['Idempotency-Key'], $call['headers']['If-Match'], $body['pricingLevelId'] ?? null]);
    }

    public function test_a_dearer_option_an_admin_chose_shows_the_code_and_the_code_pays_it(): void
    {
        $this->signInAsMember();
        $id = A::id('coming');
        $purchaseId = A::id('change');
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$id.'/changePricingLevel', 200, ['registration' => C::yoursRegistration($id), 'givenBack' => null, 'heldAsCredit' => null, 'purchase' => ['purchase' => $this->purchase($purchaseId, 'open'), 'secret' => 'sample-secret-of-the-change']]);

        $this->post('/portal/registrations/'.$id.'/option', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('cd', 16), 'pricingLevelId' => A::id('kit'), 'from' => 'admin'])
            ->assertStatus(303)->assertRedirect('/portal/registrations/optionPayments/'.$purchaseId.'?from=admin&eventId='.A::id('event'));
        $code = (string) $this->get('/portal/registrations/optionPayments/'.$purchaseId.'?from=admin&eventId='.A::id('event'))->assertOk()->getContent();
        $this->assertStringContainsString('/optionPayment/'.$purchaseId.'/open?secret=sample-secret-of-the-change', $code);

        $this->app->make(OptionPayments::class)->keep($purchaseId, 'sample-secret-of-the-change');
        $this->api->answer('GET', '/api/v1/purchases/'.$purchaseId, 200, $this->purchase($purchaseId, 'open'));
        $pay = (string) $this->get('/optionPayment/'.$purchaseId)->assertOk()->getContent();
        $this->assertStringContainsString('Pay $20.00', $pay);
    }

    public function test_the_page_of_the_code_says_the_option_is_changed_once_it_is_paid(): void
    {
        $this->signInAsMember();
        $purchaseId = A::id('change');
        $this->app->make(OptionPayments::class)->keep($purchaseId, 'sample-secret-of-the-change');
        $this->api->answer('GET', '/api/v1/purchases/'.$purchaseId, 200, $this->purchase($purchaseId, 'completed'));

        $this->assertStringContainsString('Paid. The option is changed.', (string) $this->get('/optionPayment/'.$purchaseId)->assertOk()->getContent());
    }

    public function test_a_dearer_option_paid_with_the_saved_card_sends_the_amount_shown_and_says_it_is_changed_once_charged(): void
    {
        $this->signInAsMember();
        $this->scriptRead();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/paymentMethods', 200, A::list([[
            'id' => A::id('method'), 'etag' => '"rf13cc6191e59b377f29526fb44504541"', 'personId' => A::id('signedIn'), 'plugin' => ['id' => 'samplePayments', 'etag' => '"r7ff21f05fce73c53bb34bc9aee63e019"', 'name' => 'samplePayments'], 'type' => 'card',
            'brand' => 'visa', 'lastFour' => '4242', 'expiryMonth' => 12, 'expiryYear' => 2040, 'savedAt' => A::MOMENT, 'runsOutBeforeNextRenewal' => false,
        ]]));
        $id = A::id('coming');

        $form = (string) $this->get('/portal/registrations/'.$id.'/option')->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="changeOptionPayWith"', $form);
        $this->assertStringContainsString('ending 4242', $form);
        $this->assertStringContainsString(OptionChangeWords::ANOTHER_WORDS, $form);
        $this->assertMatchesRegularExpression('/name="shown\['.A::id('kit').'\]" value="([^"]+)"/', $form);
        preg_match('/name="shown\['.A::id('kit').'\]" value="([^"]+)"/', $form, $carried);

        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$id.'/changePricingLevel', 200, ['registration' => C::yoursRegistration($id), 'givenBack' => null, 'heldAsCredit' => null, 'purchase' => null, 'charge' => ItemAnswers::charge('succeeded', 'signedIn')]);
        $this->post('/portal/registrations/'.$id.'/option', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('ef', 16), 'pricingLevelId' => A::id('kit'), OptionChangeWords::PAY_WITH => OptionChangeWords::SAVED, OptionChangeWords::SHOWN => [A::id('kit') => html_entity_decode($carried[1])]])
            ->assertStatus(303)->assertRedirect('/portal/registrations')->assertSessionHas('admin.done', OptionChangeWords::CHARGED);

        $body = $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$id.'/changePricingLevel')[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame(['amount' => 2000, 'currency' => 'USD'], $body['expectedTotal'] ?? null, 'The card is charged only the amount the page drew.');
    }

    public function test_an_instructor_who_may_not_charge_sees_the_charge_of_the_saved_card_disabled_with_why(): void
    {
        $this->signInAsMember();
        $this->scriptRead();

        $form = (string) $this->get('/portal/registrations/'.A::id('coming').'/option?from=teaching')->assertOk()->getContent();

        $this->assertStringContainsString(OptionChangeWords::CODE_CHOICE_WORDS, $form);
        $this->assertMatchesRegularExpression('/value="'.OptionChangeWords::CHARGE.'"[^>]* disabled/', $form, 'Drawn disabled, never left out.');
        $this->assertStringContainsString(e(NoPermission::WORDS), $form);
    }

    public function test_the_page_of_the_code_pays_with_no_sign_in(): void
    {
        $purchaseId = A::id('change');
        $this->app->make(OptionPayments::class)->keep($purchaseId, 'sample-secret-of-the-change');
        $this->api->answer('GET', '/api/v1/purchases/'.$purchaseId, 200, $this->purchase($purchaseId, 'open'));

        $this->get('/optionPayment/'.$purchaseId.'/open?secret=sample-secret-of-the-change')->assertStatus(303)->assertRedirect('/optionPayment/'.$purchaseId);
        $this->assertStringContainsString('Pay $20.00', (string) $this->get('/optionPayment/'.$purchaseId)->assertOk()->getContent());
    }

    public function test_the_cancel_box_says_the_materials_fee_is_not_refunded_after_the_day_the_server_gives(): void
    {
        $this->signInAsMember();
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+10 days')->setTime(18, 0);
        $keptFrom = $starts->modify('-3 days');
        $registration = ['etag' => '"rfcdb91e340b24847b00821a32f41b67f"', 'mayCancel' => true, 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'materialsFeeKeptFrom' => $keptFrom->format(C::MOMENT), 'pricingLevel' => PricingLevelAnswers::summary('Regular', A::id('regular'))] + C::yoursRegistration(A::id('coming'));
        $levels = [PricingLevelAnswers::level(A::id('regular'), 'Regular', C::money(2000), null, C::money(1200)), PricingLevelAnswers::level(A::id('kit'), 'Kit', C::money(2000), null, C::money(2500))];
        $this->api->answer('GET', '/api/v1/events', 200, A::list([
            C::event('comingEvent', 'Coming class', $starts, ['etag' => '"ra126f88f14ec2169961f3cd94720db62"', 'severalPricingLevels' => true, 'pricingLevels' => $levels, 'yours' => ['registration' => $registration, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false], 'priceFor' => 'member']),
        ]));

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertStringContainsString('The materials fee of $12.00 is not refunded after '.$keptFrom->format('l, F j').'.', html_entity_decode($html, ENT_QUOTES));
    }

    /**
     * Script what listEvents answers with `mine`: an event of three options and the person's registration,
     * which the server says may or may not be changed now.
     *
     * @param  bool  $may  Whether it may be changed now.
     */
    private function scriptComing(bool $may): void
    {
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+3 days')->setTime(18, 0);
        $registration = ['etag' => '"rac14e66dccc5489518602264c912c10c"', 'mayChangePricingLevel' => $may, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevel' => PricingLevelAnswers::summary('Regular', A::id('regular'))] + C::yoursRegistration(A::id('coming'));
        $this->api->answer('GET', '/api/v1/events', 200, A::list([
            C::event('comingEvent', 'Coming class', $starts, ['etag' => '"ra126f88f14ec2169961f3cd94720db62"', 'severalPricingLevels' => true, 'pricingLevels' => $this->levels(), 'yours' => ['registration' => $registration, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false], 'priceFor' => 'member']),
        ]));
    }

    /**
     * Script the registration's read, with the other options and what each costs, and its event.
     */
    private function scriptRead(): void
    {
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.A::id('coming'), 200, ['mayChangePricingLevel' => true, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevel' => PricingLevelAnswers::summary('Regular', A::id('regular')), 'pricingLevelChanges' => [
            ['pricingLevelId' => A::id('basic'), 'cost' => null, 'givenBack' => C::money(500), 'soldOut' => false, 'amountDue' => null],
            ['pricingLevelId' => A::id('kit'), 'cost' => C::money(2000), 'givenBack' => null, 'soldOut' => false, 'amountDue' => C::money(2000)],
            ['pricingLevelId' => A::id('twin'), 'cost' => null, 'givenBack' => null, 'soldOut' => true, 'amountDue' => null],
        ]] + C::yoursRegistration(A::id('coming')));
        $this->api->answer('GET', '/api/v1/events/'.A::id('event'), 200, C::event('event', 'Sample class', CarbonImmutable::now('UTC')->addDays(3)->toDateTimeImmutable(), ['severalPricingLevels' => true, 'pricingLevels' => $this->levels()]));
    }

    /**
     * The event's four options.
     *
     * @return list<array<string, mixed>>
     */
    private function levels(): array
    {
        return array_map(static fn (string $name): array => PricingLevelAnswers::level(A::id(strtolower($name)), $name, C::money(2000)), ['Regular', 'Basic', 'Kit', 'Twin']);
    }

    /**
     * The purchase of a change's difference, as the server answers it.
     *
     * @param  string  $purchaseId  Its id.
     * @param  string  $state  Where it stands.
     * @return array<string, mixed>
     */
    private function purchase(string $purchaseId, string $state): array
    {
        $money = C::money(2000);

        return CreditAnswers::purchase([
            'id' => $purchaseId,
            'etag' => '"r2e337b9ad4c5ede8da054936f90ca8f4"', 'type' => 'eventPricingLevelChange', 'state' => $state, 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format(C::MOMENT),
            'subject' => ['type' => 'event', 'id' => A::id('event'), 'etag' => '"r16ab289c414dba66078714070e3319e7"', 'name' => 'Sample class'], 'quantity' => 1,
            'price' => ['lines' => [['type' => 'materialsFee', 'forId' => A::id('coming'), 'words' => 'Change of option: Materials for Sample class (Kit)', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]], 'beforeTax' => $money, 'tax' => C::money(0), 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments', 'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => $state === 'completed' ? A::MOMENT : null, 'canceledAt' => null,
        ]);
    }
}
