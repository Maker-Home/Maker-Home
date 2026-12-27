<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Money\DiscountCodes\DiscountCodeClaimList;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListRegistry;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\IncludedPages;
use Tests\Support\InPlace;

/**
 * The admin's discount codes, with the client faked: the list with each code's status, one code's page with every claim
 * of it on the list's bar, a claim released through a reauthentication, and a code created on its page, saved and ended
 * now (PAY-17, ADM-1).
 */
final class DiscountCodesScreensTest extends AdminScreenTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // A code's page lists its claims under its summary, read with it: none here unless a test says.
        $this->api->fallback('GET', '/api/v1/discountCodes/'.A::id('code').'/claims', 200, A::list([]));
    }

    /** Everything the treasurer does with discount codes. */
    private const array TREASURER = ['money.discountCode.view', 'money.discountCodeClaim.view', 'money.discountCode.create', 'money.discountCode.edit', 'money.discountCode.delete', 'money.discountCodeClaim.delete'];

    public function test_the_list_shows_each_code_what_it_takes_off_its_uses_and_its_status(): void
    {
        $this->travelTo(new \DateTimeImmutable(M::DAY.'T12:00:00Z'));
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/discountCodes', 200, A::list([
            B::discountCode('code'),
            B::discountCode('share', ['code' => 'QUARTER-OFF', 'amountOff' => null, 'shareOffMillionths' => 250000, 'lineType' => null, 'usesAllowed' => null, 'endedAt' => A::MOMENT]),
        ], 'nextCodes'));

        $page = $this->get('/admin/discount-codes');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Discount codes');
        $page->assertSeeInOrder(['Code', 'Description', 'Discount', 'Applies to', 'Uses', 'Valid', 'Status',
            'SAMPLE-CODE', 'Sample discount', '$10.00', 'Membership dues', '3 of 10', 'no end', 'Active',
            'QUARTER-OFF', '25%', 'Any but a donation', '3', 'Ended']);
        $page->assertSee('href="http://localhost/admin/discount-codes/'.A::id('code').'?from=%2Fadmin%2Fdiscount-codes"', false)->assertSee('New discount code')
            ->assertSee('href="http://localhost/admin/discount-codes?cursor=nextCodes"', false)->assertSee('data-testid="createCode"', false);
    }

    public function test_a_person_who_may_only_view_is_drawn_every_change_disabled(): void
    {
        $this->signInHolding(['money.discountCode.view', 'money.discountCodeClaim.view']);
        $this->api->respond('GET', '/api/v1/affiliationTypes', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/discountCodes', 200, A::list([B::discountCode('code')]));
        $this->api->respond('GET', '/api/v1/discountCodes/'.A::id('code'), 200, IncludedPages::fold(['etag' => '"ra4ff130a584e7555052e2277890c06ee"', ...B::discountCode('code'), 'claims' => [B::claim('claim')]], ['claims']));
        $this->api->respond('GET', '/api/v1/discountCodes/'.A::id('code').'/claims', 200, A::list([B::claim('claim')]));

        self::assertControlDisabled($this->get('/admin/discount-codes'), 'createCode');
        $code = $this->get('/admin/discount-codes/'.A::id('code'));
        foreach (['save', 'endCode', 'releaseClaim'] as $control) {
            self::assertControlDisabled($code, $control);
        }
        $code->assertDontSee('/admin/discount-codes/'.A::id('code').'/edit', false);
        $this->assertControlsDisabledNotLeftOut('/admin/discount-codes', [PermissionKey::MoneyDiscountCodeView, PermissionKey::MoneyDiscountCodeClaimView], function (): void {
            $this->api->respond('GET', '/api/v1/discountCodes', 200, A::list([B::discountCode('code')]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/discount-codes/'.A::id('code'), [PermissionKey::MoneyDiscountCodeView, PermissionKey::MoneyDiscountCodeClaimView], function (): void {
            $this->api->respond('GET', '/api/v1/affiliationTypes', 200, A::list([]));
            $this->api->respond('GET', '/api/v1/discountCodes/'.A::id('code'), 200, IncludedPages::fold(['etag' => '"ra4ff130a584e7555052e2277890c06ee"', ...B::discountCode('code'), 'claims' => [B::claim('claim')]], ['claims']));
            $this->api->respond('GET', '/api/v1/discountCodes/'.A::id('code').'/claims', 200, A::list([B::claim('claim')]));
        }, ['discard', 'discardItem']);
    }

    public function test_a_code_shows_its_limits_and_its_claims_and_offers_save_end_and_release(): void
    {
        $this->travelTo(new \DateTimeImmutable(M::DAY.'T12:00:00Z'));
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/discountCodes/'.A::id('code'), 200, IncludedPages::fold(['etag' => '"r65d8bb8b3c99ff3dcfd6649d492e7531"', ...B::discountCode('code', ['forPersonId' => A::id('member')]), 'claims' => [B::claim('claim')]], ['claims']));
        $this->api->respond('GET', '/api/v1/discountCodes/'.A::id('code').'/claims', 200, A::list([
            B::claim('claim'),
            B::claim('old', ['counts' => false, 'orderType' => 'registration', 'orderReference' => A::id('registration')]),
            B::claim('unknown', ['payerId' => null, 'orderReference' => A::id('open')]),
        ]));

        $page = $this->get('/admin/discount-codes/'.A::id('code'));

        self::assertAdminPage($page);
        $page->assertSee('Discount code SAMPLE-CODE')->assertSee('Active');
        $page->assertSeeInOrder(['Description', 'Uses in all', 'Uses for each person', 'First day', 'Last day', 'Discount', '$10.00, once across the lines it applies to', 'Applies to', 'Membership dues', 'Who may use it', 'One person', 'Used 3 times of 10.']);
        $html = (string) $page->getContent();
        $head = InPlace::part($html, 'codeHead');
        $this->assertStringContainsString('<a href="#codeDetailsSection" id="codeDetailsSectionTab" role="tab" aria-controls="codeDetailsSection" aria-selected="true" data-mh-record-link="codeDetailsSection">Details', $head);
        $this->assertStringContainsString('<a href="#codeClaims" id="codeClaimsTab" role="tab" aria-controls="codeClaims" aria-selected="false" data-mh-record-link="codeClaims">Claims', $head);
        $this->assertStringContainsString('data-testid="save"', $head);
        $this->assertStringNotContainsString('mh-tabs', $html, 'A record\'s page has no tabs.');
        $this->assertSame(1, substr_count($html, 'data-testid="listBar"'), 'The page holds one list.');
        $this->assertSame([['readOrganization', 'readDiscountCode', 'listDiscountCodeClaims']], $this->api->sentTogether, 'The code and its claims are read in one round.');
        $page->assertSeeInOrder(['id="codeDetails"', 'id="codeClaims"', 'data-testid="listBar"', 'The payer', 'Purchase', A::id('purchase'), 'Counts', 'Release',
            'The payer', 'Registration', A::id('registration'), 'Does not count', 'Not on record yet', 'Purchase', A::id('open'), 'Counts', 'Release'], false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="releaseClaim"'), 'Only a claim that counts is released.');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'href="http://localhost/admin/people/'.A::id('payer').'"'), 'A claim with no payer links to nobody.');
        $page->assertDontSee('/admin/charges/', false);
        $page->assertDontSee('data-testid="editCode"', false)->assertSee('data-testid="endCode"', false);
    }

    public function test_every_claim_of_a_code_is_listed_and_filtered_by_its_order(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/discountCodes/'.A::id('code').'/claims';
        $this->api->respond('GET', '/api/v1/discountCodes/'.A::id('code'), 200, IncludedPages::fold(['etag' => '"ra4ff130a584e7555052e2277890c06ee"', ...B::discountCode('code'), 'claims' => []], ['claims']));
        $this->api->respond('GET', $path, 200, A::list([
            B::claim('claim', ['counts' => false, 'releasedAt' => A::MOMENT]),
            B::claim('seat', ['payerId' => null, 'orderType' => 'registration', 'orderReference' => A::id('registration')]),
        ], 'nextClaims'));

        $page = $this->get('/admin/discount-codes/'.A::id('code').'?orderReference=ORDER-1');

        self::assertAdminPage($page);
        $this->assertSame(['orderReference' => 'ORDER-1', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', $path)[0]['query']);
        $page->assertSeeInOrder(['The payer', 'Purchase', A::id('purchase'), 'Released', 'Not on record yet', 'Registration', A::id('registration'), 'Counts']);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'href="http://localhost/admin/people/'), 'A claim with no payer links to nobody.');
        $page->assertSee('href="http://localhost/admin/discount-codes/'.A::id('code').'?orderReference=ORDER-1&amp;cursor=nextClaims"', false);
        $page->assertSee('>Order: ORDER-1<', false)->assertDontSee('data-testid="claimFilters"', false);
        $page->assertSee('<form method="get" action="http://localhost/admin/discount-codes/'.A::id('code').'"', false);
        $page->assertSee('href="http://localhost/admin/discount-codes/'.A::id('code').'" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', false);
        $page->assertSee('Discount code SAMPLE-CODE')->assertSee('data-testid="summary"', false);
    }

    public function test_the_claims_declare_order_from_the_start_and_their_route_takes_the_codes_id(): void
    {
        $list = app(ListRegistry::class)->named(DiscountCodeClaimList::ROUTE, DiscountCodeClaimList::OPERATION);

        $this->assertEquals(DiscountCodeClaimList::declaration(), $list);
        $this->assertSame(['listDiscountCodeClaims', null, null, null, [], []], [$list->operation, $list->neighbors, $list->report, $list->search, $list->orders, $list->views]);
        $this->assertSame(['discountCodeId'], $list->routeParameters);
        $this->assertSame([['orderReference', 'Order', true, [], false], ['discountCodeId', 'Discount code', false, [], true]], array_map(static fn (ListFilter $filter): array => [$filter->field, $filter->label, $filter->shown, $filter->shownWith, $filter->elsewhere], $list->filters));
        $this->assertNull($this->app->make(ListRegistry::class)->steppable('/admin/discount-codes/'.A::id('code'), DiscountCodeClaimList::ROUTE, DiscountCodeClaimList::OPERATION), 'No record\'s page steps through it.');
    }

    public function test_the_claims_open_with_order_not_set_and_a_mended_address_keeps_the_code(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/discountCodes/'.A::id('code').'/claims';
        $this->api->respond('GET', '/api/v1/discountCodes/'.A::id('code'), 200, IncludedPages::fold(['etag' => '"ra4ff130a584e7555052e2277890c06ee"', ...B::discountCode('code'), 'claims' => []], ['claims']));
        $this->api->respond('GET', $path, 200, A::list([]));

        $html = (string) $this->get('/admin/discount-codes/'.A::id('code'))->assertOk()->getContent();
        $this->get('/admin/discount-codes/'.A::id('code').'?orderReference=&bogus=1')->assertStatus(303)->assertRedirect('http://localhost/admin/discount-codes/'.A::id('code'));

        $this->assertSame([['returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', $path), 'query'), 'The mended address is not read.');
        $this->assertMatchesRegularExpression('#data-testid="pill-orderReference".*?<summary class="btn mh-btn--soft mh-pill">Order<#s', $html);
        $this->assertStringNotContainsString('data-testid="clearAll"', $html);
    }

    public function test_a_refusal_of_the_claims_is_shown_above_the_rows_under_the_bar_and_the_summary_stands(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/discountCodes/'.A::id('code'), 200, IncludedPages::fold(['etag' => '"ra4ff130a584e7555052e2277890c06ee"', ...B::discountCode('code'), 'claims' => []], ['claims']));
        $this->api->respond('GET', '/api/v1/discountCodes/'.A::id('code').'/claims', 404, A::refusal('notFound', 'There is no such discount code.'));

        $page = $this->get('/admin/discount-codes/'.A::id('code'));

        self::assertAdminPage($page);
        $page->assertSee('data-testid="summary"', false);
        $html = (string) $page->getContent();
        $this->assertLessThan(strpos($html, 'There is no such discount code.'), strpos($html, 'data-testid="listBar"'));
        $page->assertDontSee('data-testid="noClaims"', false);
    }

    public function test_the_claims_tabs_address_is_gone(): void
    {
        $this->signInHolding(self::TREASURER);

        $this->get('/admin/discount-codes/'.A::id('code').'/claims')->assertNotFound();
    }

    public function test_a_claim_is_released_through_a_reauthentication(): void
    {
        $this->signInHolding(self::TREASURER);
        $from = '/admin/discount-codes/'.A::id('code');

        $again = $this->sendThroughReauthentication('DELETE', '/api/v1/discountCodeClaims/'.A::id('claim'), 200, B::claim('claim', ['counts' => false, 'releasedAt' => A::MOMENT]),
            $from, 'POST', $from.'/claims/'.A::id('claim').'/release', ['etag' => '"rTestTag"'], 'endDiscountCodeClaim', ['discountCodeClaimId' => A::id('claim')]);

        $again->assertRedirect('http://localhost'.$from);
        $this->assertNull(session('admin.done'));
    }

    public function test_a_code_is_created_with_an_amount_off_and_a_field_that_cannot_be_sent_sends_nothing(): void
    {
        $this->travelTo(new \DateTimeImmutable(M::DAY.'T12:00:00Z'));
        $this->signInHolding(self::TREASURER);
        $this->api->respond('POST', '/api/v1/discountCodes', 201, B::discountCode('new'));

        $form = $this->get('/admin/discount-codes/new');
        self::assertAdminPage($form);
        $form->assertSee('New discount code')->assertSee('value="'.M::DAY.'"', false)->assertSee('name="idempotencyKey"', false);

        $this->post('/admin/discount-codes', ['code' => 'ab', 'words' => 'Sample discount', 'off' => 'amount', 'amountOff' => '10', 'usesAllowed' => 'none'])
            ->assertRedirect('http://localhost/admin/discount-codes/new');
        $this->get('/admin/discount-codes/new')->assertSee('Enter six to forty letters, digits and dashes.')->assertSee('Enter a whole number from 1, or leave it empty for no limit.');
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/discountCodes'));

        $this->post('/admin/discount-codes', ['code' => 'sample-code', 'words' => 'Sample discount', 'lineType' => 'membershipTerm', 'off' => 'amount', 'amountOff' => '10.00',
            'currency' => 'USD', 'usesAllowed' => '10', 'usesPerPerson' => '', 'startsOn' => M::DAY, 'endsOn' => '', 'idempotencyKey' => str_repeat('d', 32)])
            ->assertRedirect('http://localhost/admin/discount-codes/'.A::id('new'));
        $this->assertSame(str_repeat('d', 32), $this->api->callsTo('POST', '/api/v1/discountCodes')[0]['headers']['Idempotency-Key'] ?? null, 'It goes with the key the form carries.');
        $this->assertSame(['code' => 'sample-code', 'words' => 'Sample discount', 'lineType' => 'membershipTerm', 'amountOff' => ['amount' => 1000, 'currency' => 'USD'],
            'usesAllowed' => 10, 'usesPerPerson' => null, 'startsOn' => M::DAY, 'endsOn' => null], $this->api->callsTo('POST', '/api/v1/discountCodes')[0]['body']);
        $this->assertNull(session('admin.done'));
    }

    public function test_where_the_organizations_currency_cannot_be_read_the_form_is_refused_and_no_currency_is_assumed(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->forgetResponses();
        $this->api->respond('GET', '/api/v1/tokens/current', 200, A::currentToken($this->personId, $this->signInSessionId, self::TREASURER, self::ACCOUNT_NAME, self::ACCOUNT_ADDRESS));
        $this->api->respond('GET', '/api/v1/organization', 503, A::refusal('unavailable', 'Later.'));

        $this->get('/admin/discount-codes/new')->assertStatus(503)->assertSee(OrganizationTime::NO_CURRENCY)->assertDontSee('data-testid="createCodeForm"', false);
    }

    public function test_a_code_with_a_share_off_sends_millionths_and_a_code_taken_is_refused_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('POST', '/api/v1/discountCodes', 409, A::refusal('codeTaken', 'That code is taken. Choose another.'));

        $this->assertBackWithRefusal($this->post('/admin/discount-codes', ['code' => 'QUARTER-OFF', 'words' => 'A quarter off', 'off' => 'share', 'shareOff' => '25']),
            '/admin/discount-codes/new', 'That code is taken. Choose another.');
        $this->assertSame(['code' => 'QUARTER-OFF', 'words' => 'A quarter off', 'lineType' => null, 'shareOffMillionths' => 250000, 'usesAllowed' => null, 'usesPerPerson' => null, 'endsOn' => null],
            $this->api->callsTo('POST', '/api/v1/discountCodes')[0]['body']);
    }

    public function test_a_code_is_saved_with_a_limit_lifted_and_ended_now(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/discountCodes/'.A::id('code');
        $this->api->fallback('GET', $path, 200, IncludedPages::fold(['etag' => '"ra4ff130a584e7555052e2277890c06ee"', ...B::discountCode('code'), 'claims' => []], ['claims']));
        $this->api->respond('PATCH', $path, 200, IncludedPages::fold(['etag' => '"rb7200b7dc86bb1e144486b41ad4937a5"', ...B::discountCode('code', ['usesAllowed' => null]), 'claims' => []], ['claims']));
        $this->api->respond('DELETE', $path, 200, IncludedPages::fold(['etag' => '"r8ecff08afb0dd6a74c3e6ee1eded8f72"', ...B::discountCode('code', ['endedAt' => A::MOMENT]), 'claims' => []], ['claims']));

        $this->get('/admin/discount-codes/'.A::id('code').'/edit')->assertNotFound();
        $this->patch('/admin/discount-codes/'.A::id('code'), ['etag' => '"rTestTag"', 'words' => 'Sample discount', 'usesAllowed' => '', 'usesPerPerson' => '1', 'startsOn' => '2000-01-01', 'endsOn' => '2030-12-31'])
            ->assertRedirect('http://localhost/admin/discount-codes/'.A::id('code'));
        $this->post('/admin/discount-codes/'.A::id('code').'/end', ['etag' => '"rTestTag"'])->assertRedirect('http://localhost/admin/discount-codes/'.A::id('code'));

        $calls = $this->api->callsTo('PATCH', $path);
        $this->assertSame(['usesAllowed' => null, 'endsOn' => '2030-12-31'], $calls[0]['body']);
        $this->assertCount(1, $calls, 'Saving sends the change; End now sends no change.');
        $this->assertCount(1, $this->api->callsTo('DELETE', $path), 'End now ends the code.');
        $this->assertNull(session('admin.done'));
    }
}
