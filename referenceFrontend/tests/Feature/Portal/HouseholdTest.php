<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Household\CancelHouseholdRegistration;
use App\Support\Portal\PortalRefusals;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CallsMade;
use Tests\Support\ItemAnswers as S;
use Tests\Support\PricingLevelAnswers;

/**
 * The family account (docs/design.md MEM-2, PRM-15, D142, D187), with the client faked: the page as the
 * payer, another adult and a person under 18 on the account each see it, the page of one person on it,
 * and a person named in the path who is not on the account.
 */
final class HouseholdTest extends PortalTestCase
{
    use CallsMade;

    /**
     * The household, as a person's record carries it: the payer, another adult, a child and the signed-in
     * person among them, wherever the test puts them.
     *
     * @param  string  $payerWord  The payer's id's word.
     * @return array<string, mixed>
     */
    private static function household(string $payerWord): array
    {
        $names = ['signedIn' => 'Sample Member', 'payer' => 'Sample Payer', 'adult' => 'Sample Adult', 'child' => 'Sample Child'];
        $people = [];
        foreach ($names as $word => $name) {
            $people[] = A::personSummary($word, $name);
        }

        return ['id' => A::id('household'), 'etag' => '"r73651e81d63a918667d2bffdbc5b9de0"', 'payer' => A::personSummary($payerWord, $names[$payerWord]), 'people' => $people, 'plan' => ['id' => A::id('plan'), 'etag' => '"r36ace873438b343dbb86363f1660b795"', 'name' => 'Sample family']];
    }

    /**
     * The household's membership, as the record of each person on it carries it.
     *
     * @return array<string, mixed>
     */
    private static function householdMembership(): array
    {
        return ['householdId' => A::id('household'), 'paidThrough' => self::day('+12 days')] + self::membershipAnswer('grace', 'Sample family');
    }

    /**
     * A day in words, some time from today, as the pages write it.
     *
     * @param  string  $relative  How far from today.
     */
    private static function words(string $relative): string
    {
        return CarbonImmutable::now('UTC')->modify($relative)->format('j M Y');
    }

    /**
     * Script the payer's account, as the API answers an adult on the account.
     *
     * @param  string  $payerWord  The payer's id's word.
     */
    private function scriptAccount(string $payerWord): void
    {
        $this->api->answer('GET', '/api/v1/people/'.A::id($payerWord).'/account', 200, ['personId' => A::id($payerWord), 'etag' => '"rc304d99deb5c1410e55ddf60e6ab1013"', 'billingDay' => null,
            'nextCharge' => ['dueOn' => self::day('+13 days'), 'lines' => [], 'tax' => S::money(0), 'taxes' => [], 'total' => S::money(9000)],
            'owed' => S::money(4500), 'overdue' => S::money(4500), 'inCredit' => S::money(0), 'savedMethod' => null, 'things' => [], 'legacySubscriptions' => []]);
    }

    /**
     * A registration of a person, as the API lists it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $title  Its event's title.
     * @param  string  $state  Its state.
     * @param  ?string  $starts  When its first meeting starts, from now; null for an event with no meeting yet.
     * @return array<string, mixed>
     */
    private static function registration(string $word, string $title, string $state, ?string $starts): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"ra6357daa83dd498b2db5baaf6abb2a9d"', 'event' => ['id' => A::id($word.'Event'), 'etag' => '"r3fd1314ed7d911fc78250ef27fe5bee6"', 'name' => $title],
            'person' => A::personSummary('child', 'Sample Child'), 'registeredBy' => A::personSummary('payer', 'Sample Payer'), 'registeredByIntegrationKey' => null,
            'state' => $state, 'priceFor' => 'member', 'price' => S::money(2000), 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => null, 'canceledAt' => $state === 'canceled' ? A::MOMENT : null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null,
            'fullRefundUntil' => null,
            'mayCancel' => $state !== 'canceled' && $starts !== null && ! str_starts_with($starts, '-'),
            'eventStartsAt' => $starts === null ? null : CarbonImmutable::now('UTC')->modify($starts)->format('Y-m-d\TH:i:s\Z'), 'mayCancelUntil' => $starts === null ? null : CarbonImmutable::now('UTC')->modify($starts)->format('Y-m-d\TH:i:s\Z'), 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'heldUp' => [], 'noShow' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ];
    }

    public function test_a_member_on_no_family_account_is_not_offered_the_page_in_the_menu(): void
    {
        $this->signInAsMember();

        $page = $this->get('/portal');

        self::assertPortalPage($page);
        $this->assertStringNotContainsString('<span class="nav-link-title">Family account</span>', self::barOf($page), 'A person on no family account is not offered it.');
    }

    public function test_the_payer_sees_the_plan_who_pays_the_standing_what_is_owed_and_the_next_charge_and_each_name_leads_to_its_page(): void
    {
        $this->signInAsMember(['householdId' => A::id('household'), 'household' => self::household('signedIn')], [self::householdMembership()]);
        $this->scriptAccount('signedIn');

        $page = $this->get('/portal/household');

        self::assertPortalPage($page);
        $this->assertStringContainsString('<span class="nav-link-title">Family account</span>', self::barOf($page), 'The member\'s menu offers the page.');
        $page->assertSeeText('Sample family')->assertSeeText('Paid by')->assertSeeText('Payment late (grace period)')->assertSeeText(self::words('+12 days'))
            ->assertSeeText('Owed')->assertSeeText('$45.00')->assertSeeText('Next charge')->assertSeeText('$90.00')->assertSeeText(self::words('+13 days'));
        foreach (['signedIn' => 'Sample Member', 'payer' => 'Sample Payer', 'adult' => 'Sample Adult', 'child' => 'Sample Child'] as $word => $name) {
            $page->assertSee('<a href="http://localhost/portal/household/people/'.A::id($word).'">'.$name.'</a>', false);
        }
        $this->assertSame(['/api/v1/tokens/current', '/api/v1/people/'.$this->personId, '/api/v1/people/'.$this->personId.'/recoveryCases', '/api/v1/people/'.$this->personId.'/account'], array_column($this->api->callsBesideTheOrganization(), 'path'), 'The banner\'s cases are asked once who is calling is read, so they go in the first round.');
    }

    public function test_another_adult_on_the_account_sees_the_whole_account_read_from_the_payers_account(): void
    {
        $this->signInAsMember(['householdId' => A::id('household'), 'household' => self::household('payer')], [self::householdMembership()]);
        $this->scriptAccount('payer');

        $page = $this->get('/portal/household');

        self::assertPortalPage($page);
        $page->assertSee('data-testid="householdPayer"', false)->assertSeeText('Sample Payer')->assertSeeText('$45.00')->assertSeeText('Payment late (grace period)')
            ->assertSee('<a href="http://localhost/portal/household/people/'.A::id('child').'">Sample Child</a>', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/people/'.A::id('payer').'/account'), 'The account read is the payer\'s.');
    }

    public function test_a_person_under_18_sees_who_is_on_the_account_who_pays_and_the_plan_and_nothing_more(): void
    {
        $this->signInAsMember(['householdId' => A::id('household'), 'household' => self::household('payer'), 'dateOfBirth' => self::day('-14 years')], [self::householdMembership()]);
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer').'/account', 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'money.account.view'));

        $page = $this->get('/portal/household');

        self::assertPortalPage($page);
        $page->assertSeeText('Sample family')->assertSeeText('Sample Payer')->assertSeeText('Sample Adult')->assertSeeText('Sample Child')
            ->assertDontSeeText('Standing')->assertDontSeeText('Paid through')->assertDontSeeText('Owed')->assertDontSeeText('Next charge')
            ->assertDontSee('/portal/household/people/', false)->assertDontSee('data-testid="householdAccountRefused"', false);
    }

    public function test_a_refusal_of_the_account_other_than_not_found_is_shown_and_the_rest_drawn(): void
    {
        $this->signInAsMember(['householdId' => A::id('household'), 'household' => self::household('payer')], [self::householdMembership()]);
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer').'/account', 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));

        $page = $this->get('/portal/household');

        $page->assertSee('data-testid="householdAccountRefused"', false)->assertSeeText('The member system is busy. Try again in a minute.')
            ->assertSeeText('Sample family')->assertDontSeeText('Next charge');
    }

    public function test_a_person_on_no_family_account_is_told_so_and_no_account_is_read(): void
    {
        $this->signInAsMember();

        $page = $this->get('/portal/household');

        self::assertPortalPage($page);
        $page->assertSeeText('You are not on a family account.');
        $this->assertSame(['/api/v1/tokens/current', '/api/v1/people/'.$this->personId, '/api/v1/people/'.$this->personId.'/recoveryCases'], array_column($this->api->callsBesideTheOrganization(), 'path'));
    }

    public function test_an_adult_opens_a_childs_page_with_its_standing_what_recurs_and_the_registrations_coming(): void
    {
        $this->signInAsMember(['householdId' => A::id('household'), 'household' => self::household('payer')], [self::householdMembership()]);
        $child = A::id('child');
        $this->api->answer('GET', '/api/v1/people/'.$child, 200, ['id' => $child, 'etag' => '"r161540b270c3afcae0d32a29346d0524"', 'displayName' => 'Sample Child', 'householdId' => A::id('household'), 'suspended' => false,
            'standing' => 'good', 'plan' => ['id' => A::id('plan'), 'etag' => '"r36ace873438b343dbb86363f1660b795"', 'name' => 'Sample family'], 'paidThrough' => self::day('+12 days')]);
        $this->api->answer('GET', '/api/v1/people/'.$child.'/recurringItems', 200, A::list([
            S::holding('tote', 'child', 'Sample Child'),
            S::holding('oldTote', 'child', 'Sample Child', ['item' => ['id' => A::id('locker'), 'etag' => '"r265c392cf895eb9fe25d91ad25adfc9d"', 'name' => 'Old locker', 'donation' => false], 'state' => 'ended']),
        ]));
        $this->api->answer('GET', '/api/v1/people/'.$child.'/eventRegistrations', 200, A::list([
            self::registration('past', 'Sample past class', 'confirmed', '-3 days'),
            self::registration('dropped', 'Sample dropped class', 'canceled', '+5 days'),
        ], 'nextPage'));
        $this->api->answer('GET', '/api/v1/people/'.$child.'/eventRegistrations', 200, A::list([
            self::registration('later', 'Sample later class', 'confirmed', '+9 days'),
            self::registration('soon', 'Sample soon class', 'awaitingPayment', '+2 days'),
            self::registration('unscheduled', 'Sample open class', 'confirmed', null),
        ]));

        $page = $this->get('/portal/household/people/'.$child);

        self::assertPortalPage($page);
        $page->assertSeeText('Sample Child')->assertSeeText('Good standing')->assertSeeText('Sample family')->assertSeeText(self::words('+12 days'))
            ->assertSeeText('Storage bin')->assertDontSeeText('Old locker')
            ->assertSeeInOrder(['Sample soon class', 'Payment going through', 'Sample later class', 'Registered', 'Sample open class'])
            ->assertDontSeeText('Sample past class')->assertDontSeeText('Sample dropped class')
            ->assertSee('href="http://localhost/portal/household"', false);
        $pages = $this->api->callsTo('GET', '/api/v1/people/'.$child.'/eventRegistrations');
        $this->assertSame([
            'GET /api/v1/tokens/current include',
            'GET /api/v1/people/signedInxxxxxxxxxxxxxx',
            'GET /api/v1/organization',
            'GET /api/v1/people/signedInxxxxxxxxxxxxxx/recoveryCases limit,standing',
            'GET /api/v1/people/childxxxxxxxxxxxxxxxxx include',
            'GET /api/v1/people/childxxxxxxxxxxxxxxxxx/eventRegistrations cursor,limit',
        ], $this->callsMade(), 'What recurs and the first page of the registrations come with the person; the next page is read from the list.');
        $this->assertCount(1, $pages, 'Every page of the registrations is read: the first with the person, the next from the list.');
        $this->assertSame('nextPage', $pages[0]['query']['cursor'] ?? null);
        $this->assertSame('recurringItems,eventRegistrations', $this->api->callsTo('GET', '/api/v1/people/'.$child)[0]['query']['include'] ?? null);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$child.'/recurringItems'), 'What recurs comes with the person.');
    }

    public function test_an_adult_is_offered_cancel_on_a_registration_they_made_for_another_behind_a_box_that_says_what_is_given_back(): void
    {
        $this->signInAsMember(['householdId' => A::id('household'), 'household' => self::household('payer')], [self::householdMembership()]);
        $adult = A::id('adult');
        $this->api->answer('GET', '/api/v1/people/'.$adult, 200, ['id' => $adult, 'etag' => '"r161540b270c3afcae0d32a29346d0524"', 'displayName' => 'Sample Adult', 'householdId' => A::id('household'), 'suspended' => false,
            'standing' => 'good', 'plan' => ['id' => A::id('plan'), 'etag' => '"r36ace873438b343dbb86363f1660b795"', 'name' => 'Sample family'], 'paidThrough' => self::day('+12 days')]);
        $this->api->answer('GET', '/api/v1/people/'.$adult.'/recurringItems', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/people/'.$adult.'/eventRegistrations', 200, A::list([
            ['registeredBy' => A::personSummary('signedIn', 'Sample Member'), 'person' => A::personSummary('adult', 'Sample Adult')] + self::registration('mine', 'Sample class I paid for', 'confirmed', '+4 days'),
            ['person' => A::personSummary('adult', 'Sample Adult')] + self::registration('theirs', 'Sample class the payer paid for', 'confirmed', '+6 days'),
        ]));
        $this->api->answer('GET', '/api/v1/events/'.A::id('mineEvent'), 200, C::event('mineEvent', 'Sample class I paid for', CarbonImmutable::now('UTC')->addDays(4), ['priceFor' => 'member']));

        $html = (string) $this->get('/portal/household/people/'.$adult)->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-testid="householdCancel"'), 'Cancel is offered on the registration the adult made, and on no other.');
        $this->assertStringContainsString('action="http://localhost/portal/household/people/'.$adult.'/registrations/'.A::id('mine').'/cancellation"', $html);
        $this->assertStringContainsString("Sample Adult's seat is released, and everything you paid is refunded to the payment method you used.", $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.A::id('theirsEvent')), 'The event of a registration the adult did not make is not read.');

        $id = A::id('mine');
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$id.'/cancel', 200, ['registration' => self::registration('mine', 'Sample class I paid for', 'canceled', '+4 days'), 'givenBack' => S::money(2000), 'heldAsCredit' => null, 'refundOrderId' => null]);
        $this->post('/portal/household/people/'.$adult.'/registrations/'.$id.'/cancellation', ['etag' => '"ra6357daa83dd498b2db5baaf6abb2a9d"', 'idempotencyKey' => str_repeat('cd', 16)])
            ->assertStatus(303)->assertRedirect('http://localhost/portal/household/people/'.$adult)
            ->assertSessionHas('admin.done', CancelHouseholdRegistration::DONE.' $20.00 is being refunded to the payment method you used.');
        $this->assertSame(str_repeat('cd', 16), $this->api->callsTo('POST', '/api/v1/eventRegistrations/'.$id.'/cancel')[0]['headers']['Idempotency-Key']);
    }

    public function test_a_person_under_18_who_names_another_on_the_account_is_given_the_apis_refusal(): void
    {
        $this->signInAsMember(['householdId' => A::id('household'), 'household' => self::household('payer'), 'dateOfBirth' => self::day('-14 years')], [self::householdMembership()]);
        $this->api->answer('GET', '/api/v1/people/'.A::id('adult'), 404, A::refusal('notFound', 'There is no such person.'));

        $page = $this->get('/portal/household/people/'.A::id('adult'));

        self::assertPortalPage($page, 404);
        $page->assertSeeText('There is no such person.')->assertDontSeeText('Recurring');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.A::id('adult').'/recurringItems'));
    }

    public function test_a_person_not_on_the_account_is_refused_and_the_api_is_not_asked(): void
    {
        $this->signInAsMember(['householdId' => A::id('household'), 'household' => self::household('payer')], [self::householdMembership()]);

        $page = $this->get('/portal/household/people/'.A::id('stranger'));

        self::assertPortalPage($page, 403);
        $page->assertSeeText(PortalRefusals::NOT_REACHED);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.A::id('stranger')));
    }

    public function test_a_list_the_person_s_read_could_not_give_on_a_persons_page_says_so_in_its_place_and_the_rest_is_drawn(): void
    {
        $this->signInAsMember(['householdId' => A::id('household'), 'household' => self::household('payer')], [self::householdMembership()]);
        $adult = A::id('adult');
        $this->api->answer('GET', '/api/v1/people/'.$adult, 200, ['id' => $adult, 'etag' => '"r67d5ffe5fff9e6a2457579759a31976f"', 'displayName' => 'Sample Adult', 'standing' => null, 'plan' => null, 'paidThrough' => null]);
        $this->api->answer('GET', '/api/v1/people/'.$adult.'/recurringItems', 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));
        $this->api->answer('GET', '/api/v1/people/'.$adult.'/eventRegistrations', 200, A::list([]));

        $page = $this->get('/portal/household/people/'.$adult);

        self::assertPortalPage($page);
        $page->assertSeeText('No membership')->assertSeeText('The member system gave a response this page cannot read. Try again in a minute.')
            ->assertSeeText('Sample Adult is not registered for anything upcoming.');
    }
}
