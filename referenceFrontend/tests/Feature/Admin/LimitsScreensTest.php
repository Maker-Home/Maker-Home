<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin screens for rate limits (docs/design.md SEC-7, SEC-28, SEC-29): who is over a limit by class,
 * the blocked addresses, blocking one with its end and the confirmation for one's own address, lifting
 * one, the API's refusals in its words, and the screens not offered to a person who may not view them.
 */
final class LimitsScreensTest extends AdminScreenTestCase
{
    public function test_who_is_over_a_limit_is_listed_and_filtered_by_class(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view']);
        $this->api->answer('GET', '/api/v1/rateLimitHits', 200, A::list([A::rateLimitHit('signIn', '203.0.113.0/64')]));

        $page = $this->get('/admin/limits?rateLimitClass=signIn');
        $page->assertSee('aria-label="Show by limit type"', false);

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Limits and blocks');
        $page->assertSeeInOrder(['203.0.113.0/64', 'Signing in', 'IP address', '15 Jan 2030, 09:30 UTC', '42 seconds']);
        $page->assertSee('<a class="mh-chip" href="http://localhost/admin/limits?rateLimitClass=signIn" data-mh-target="limitChips hitsList"  aria-current="true" >Signing in</a>', false);
        $page->assertDontSee('<select', false)->assertDontSee('>signIn<', false)->assertSee('data-label="Per"', false);
        $this->assertSame('signIn', $this->api->callsTo('GET', '/api/v1/rateLimitHits')[0]['query']['rateLimitClass']);
    }

    public function test_a_chip_redraws_the_choices_and_the_list_in_place_with_the_chip_pressed_chosen(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view']);
        $this->api->answer('GET', '/api/v1/rateLimitHits', 200, A::list([A::rateLimitHit('signIn', '203.0.113.0/64')]));
        $all = (string) $this->get('/admin/limits')->assertOk()->getContent();
        $this->assertStringContainsString('<a class="mh-chip" href="http://localhost/admin/limits?rateLimitClass=signIn" data-mh-target="limitChips hitsList">Signing in</a>', InPlace::part($all, 'limitChips'));

        $parts = InPlace::parts((string) $this->get('/admin/limits?rateLimitClass=signIn', InPlace::read('limitChips hitsList'))->assertOk()->getContent(), 'limitChips hitsList');

        $this->assertMatchesRegularExpression('#rateLimitClass=signIn" data-mh-target="limitChips hitsList" aria-current="true">Signing in</a>#', $parts['limitChips']);
        $this->assertMatchesRegularExpression('#href="http://localhost/admin/limits" data-mh-target="limitChips hitsList">All</a>#', $parts['limitChips'], 'All is no longer the chosen one.');
        $this->assertStringContainsString('203.0.113.0/64', $parts['hitsList']);
        $this->assertSame('signIn', $this->api->callsTo('GET', '/api/v1/rateLimitHits')[1]['query']['rateLimitClass']);
    }

    public function test_a_person_who_may_not_view_limits_is_not_offered_them_and_is_shown_the_refusal(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/rateLimitHits', 403, A::refusal('permissionMissing', 'You may not see the rate limits.'));

        $page = $this->get('/admin/limits');

        self::assertAdminPage($page, 403);
        self::assertMenuDisables($page, 'Limits and blocks');
        $page->assertSee('You may not see the rate limits.');
    }

    public function test_the_blocked_addresses_are_listed_a_page_at_a_time(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view']);
        $this->api->answer('GET', '/api/v1/blockedAddresses', 200, A::list([A::blockedAddress('block', '198.51.100.0/24', 'Guessing passwords')], 'nextBlocks'));

        $page = $this->get('/admin/limits/blocked');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['198.51.100.0/24', 'Guessing passwords', 'Stays until an admin unblocks it']);
        $page->assertSee('cursor=nextBlocks', false);
    }

    public function test_blocking_an_address_sends_its_end_and_no_confirmation_unless_ticked(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view', 'system.blockedAddress.create', 'system.blockedAddress.delete']);
        $this->api->answer('POST', '/api/v1/blockedAddresses', 201, A::blockedAddress('block', '198.51.100.0/24', 'Guessing passwords'));

        $this->post('/admin/limits/blocked', ['range' => '198.51.100.0/24', 'reason' => 'Guessing passwords', 'endsAt' => '2030-02-01T08:00'])
            ->assertRedirect('/admin/limits/blocked')->assertSessionHas(AdminFeedback::DONE);
        $this->assertSame(['range' => '198.51.100.0/24', 'reason' => 'Guessing passwords', 'endsAt' => '2030-02-01T08:00:00Z'], $this->api->callsTo('POST', '/api/v1/blockedAddresses')[0]['body']);
    }

    public function test_ones_own_address_is_refused_in_the_apis_words_and_blocked_once_confirmed(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view', 'system.blockedAddress.create', 'system.blockedAddress.delete']);
        $this->api->answer('POST', '/api/v1/blockedAddresses', 422, A::refusal('ownAddress', 'This range holds your own address.', ['range' => 'It holds your own address.']));
        $this->api->answer('POST', '/api/v1/blockedAddresses', 201, A::blockedAddress('block', '192.0.2.0/24', 'Testing'));
        $this->api->answer('GET', '/api/v1/blockedAddresses', 200, A::list([]));

        $refused = $this->from('/admin/limits/blocked/new')->post('/admin/limits/blocked', ['range' => '192.0.2.0/24', 'reason' => 'Testing', 'endsAt' => '']);

        $this->assertBackWithRefusal($refused, '/admin/limits/blocked/new', 'This range holds your own address.', 'blockRange');
        $this->post('/admin/limits/blocked', ['range' => '192.0.2.0/24', 'reason' => 'Testing', 'endsAt' => '', 'confirmOwnAddress' => '1'])->assertRedirect('/admin/limits/blocked');
        $this->assertSame(['range' => '192.0.2.0/24', 'reason' => 'Testing', 'confirmOwnAddress' => true], $this->api->callsTo('POST', '/api/v1/blockedAddresses')[1]['body']);
    }

    public function test_lifting_a_block_names_it_and_a_block_the_api_does_not_find_is_shown_on_the_list_whatever_page_the_browser_names(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view', 'system.blockedAddress.create', 'system.blockedAddress.delete']);
        $this->api->answer('DELETE', '/api/v1/blockedAddresses/'.A::id('block'), 204);
        $this->api->answer('DELETE', '/api/v1/blockedAddresses/'.A::id('gone'), 404, A::refusal('notFound', 'There is no such block.'));
        $this->api->answer('GET', '/api/v1/blockedAddresses', 200, A::list([]));

        $this->delete('/admin/limits/blocked/'.A::id('block'))->assertRedirect('/admin/limits/blocked')->assertSessionHas(AdminFeedback::DONE, 'The IP address was unblocked.');
        $this->assertBackWithRefusal($this->from('/admin/people')->delete('/admin/limits/blocked/'.A::id('gone')), '/admin/limits/blocked', 'There is no such block.');
    }

    public function test_the_block_form_takes_a_range_as_long_as_the_contract_allows_and_no_longer(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view', 'system.blockedAddress.create', 'system.blockedAddress.delete']);

        $page = $this->get('/admin/limits/blocked/new');

        self::assertAdminPage($page);
        $page->assertSee('name="range" value="" required minlength="2" maxlength="49"', false)->assertSee('One IP address, or a range written like 203.0.113.0/24.');
    }

    public function test_the_blocked_addresses_page_opens_the_block_form_in_a_modal_only_for_a_person_who_may_block_and_lifts_behind_a_box(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view', 'system.blockedAddress.create', 'system.blockedAddress.delete']);
        $this->api->answer('GET', '/api/v1/blockedAddresses', 200, A::list([A::blockedAddress('block', '198.51.100.0/24', 'Guessing passwords')]));

        $page = $this->get('/admin/limits/blocked');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['class="mh-page-header__actions"', 'href="http://localhost/admin/limits/blocked/new" data-mh-modal data-mh-target="blockedList" data-testid="openBlockForm"'], false);
        $page->assertSee('data-testid="lift-'.A::id('block').'"', false)->assertSee('Unblock 198.51.100.0/24?')->assertDontSee('data-bs-toggle="modal"', false);
        $page->assertDontSee('data-testid="blockForm"', false);
    }

    public function test_a_person_who_may_only_look_is_drawn_blocking_and_unblocking_disabled(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view']);
        $this->api->answer('GET', '/api/v1/blockedAddresses', 200, A::list([A::blockedAddress('block', '198.51.100.0/24', 'Guessing passwords')]));

        $page = $this->get('/admin/limits/blocked')->assertOk()->assertDontSee('href="http://localhost/admin/limits/blocked/new"', false)->assertDontSee(' id="lift-'.A::id('block').'"', false);

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="openBlockForm">Block an IP address/', (string) $page->getContent());
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="lift-'.A::id('block').'">Unblock/', (string) $page->getContent());
    }

    public function test_the_pages_of_the_limits_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/limits', [PermissionKey::SystemBlockedAddressView, PermissionKey::SystemSecurityEventView], function (): void {
            $this->api->answer('GET', '/api/v1/rateLimitHits', 200, A::list([]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/limits/blocked', [PermissionKey::SystemBlockedAddressView, PermissionKey::SystemSecurityEventView], function (): void {
            $this->api->answer('GET', '/api/v1/blockedAddresses', 200, A::list([A::blockedAddress('block', '198.51.100.0/24', 'Guessing passwords')]));
        });
    }

    public function test_the_block_form_in_the_modal_is_one_body_a_refusal_comes_back_to_it_and_a_block_made_closes_it(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view', 'system.blockedAddress.create', 'system.blockedAddress.delete']);
        $this->api->answer('POST', '/api/v1/blockedAddresses', 422, A::refusal('ownAddress', 'This range holds your own address.', ['range' => 'It holds your own address.']));
        $this->api->answer('POST', '/api/v1/blockedAddresses', 201, A::blockedAddress('block', '192.0.2.0/24', 'Testing'));
        $modal = [AnswerModal::HEADER => '1'];

        $form = $this->get('/admin/limits/blocked/new', $modal)->assertOk();
        $refused = $this->from('/admin/limits/blocked')->post('/admin/limits/blocked', ['range' => '192.0.2.0/24', 'reason' => 'Testing', 'endsAt' => ''], $modal);
        $again = $this->get('/admin/limits/blocked/new', $modal)->assertOk();
        $saved = $this->from('/admin/limits/blocked')->post('/admin/limits/blocked', ['range' => '192.0.2.0/24', 'reason' => 'Testing', 'endsAt' => '', 'confirmOwnAddress' => '1'], $modal);

        $html = (string) $form->getContent();
        $this->assertSame(1, substr_count($html, 'data-mh-modal-body'));
        $form->assertSee('data-mh-modal-title="Block an IP address"', false)->assertSee('>Block it</button>', false)->assertSee('href="http://localhost/admin/limits/blocked" data-mh-modal-close>Cancel</a>', false);
        $refused->assertStatus(303)->assertRedirect('http://localhost/admin/limits/blocked/new');
        $again->assertSee('data-mh-modal-refusal', false)->assertSee('This range holds your own address.')->assertSee('value="192.0.2.0/24"', false)->assertSee('value="Testing"', false);
        $saved->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/limits/blocked');
        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/blockedAddresses'));
    }

    public function test_an_end_that_does_not_read_as_a_time_goes_back_to_the_form_and_nothing_is_sent(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view', 'system.blockedAddress.create', 'system.blockedAddress.delete']);

        $this->from('/admin/limits/blocked')->post('/admin/limits/blocked', ['range' => '192.0.2.0/24', 'reason' => 'Testing', 'endsAt' => 'soon'])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/limits/blocked/new')->assertSessionHas(AdminFeedback::REFUSAL);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/blockedAddresses'));
    }

    public function test_unblock_in_place_redraws_the_list_without_the_block(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view', 'system.blockedAddress.create', 'system.blockedAddress.delete']);
        $page = 'http://localhost/admin/limits/blocked';
        $this->api->answer('DELETE', '/api/v1/blockedAddresses/'.A::id('block'), 204);

        $this->call('DELETE', '/admin/limits/blocked/'.A::id('block'), [], [], [], InPlace::pressed('blockedList', $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $this->api->answer('GET', '/api/v1/blockedAddresses', 200, A::list([]));
        $html = (string) $this->get($page, InPlace::read('blockedList'))->assertOk()->getContent();

        $this->assertStringContainsString('Nothing is blocked.', InPlace::part($html, 'blockedList'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The IP address was unblocked.</div>', $html);
    }

    public function test_a_block_saved_in_the_modal_closes_into_the_list_with_the_block(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view', 'system.blockedAddress.create', 'system.blockedAddress.delete']);
        $page = 'http://localhost/admin/limits/blocked';
        $this->api->answer('POST', '/api/v1/blockedAddresses', 201, A::blockedAddress('block', '192.0.2.0/24', 'Testing'));

        $this->call('POST', '/admin/limits/blocked', ['range' => '192.0.2.0/24', 'reason' => 'Testing', 'endsAt' => ''], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $this->api->answer('GET', '/api/v1/blockedAddresses', 200, A::list([A::blockedAddress('block', '192.0.2.0/24', 'Testing')]));
        $html = (string) $this->get($page, InPlace::read('blockedList'))->assertOk()->getContent();

        $list = InPlace::part($html, 'blockedList');
        $this->assertStringContainsString('<code>192.0.2.0/24</code>', $list);
        $this->assertStringContainsString('data-mh-target="blockedList"', $list);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The IP address is blocked.', $html);
    }

    public function test_unblock_is_drawn_disabled_inside_the_list_for_a_person_who_may_only_look(): void
    {
        $this->signInHolding(['system.blockedAddress.view', 'system.securityEvent.view']);
        $this->api->answer('GET', '/api/v1/blockedAddresses', 200, A::list([A::blockedAddress('block', '192.0.2.0/24', 'Testing')]));

        $looking = InPlace::part((string) $this->get('/admin/limits/blocked')->assertOk()->getContent(), 'blockedList');

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="lift-'.A::id('block').'">Unblock/', $looking);
    }
}
