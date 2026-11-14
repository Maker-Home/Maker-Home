<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\AdminFeedback;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The admin screens for rate limits (docs/design.md SEC-7, SEC-28, SEC-29): who is over a limit by class,
 * the blocked addresses, blocking one with its end and the confirmation for one's own address, lifting
 * one, the API's refusals in its words, and the screens not offered to a person who may not view them.
 */
final class LimitsScreensTest extends AdminScreenTestCase
{
    public function test_who_is_over_a_limit_is_listed_and_filtered_by_class(): void
    {
        $this->signInHolding(['system.rateLimit.view']);
        $this->api->answer('GET', '/api/v1/rateLimitHits', 200, A::list([A::rateLimitHit('signIn', '203.0.113.0/64')]));

        $page = $this->get('/admin/limits?rateLimitClass=signIn');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Rate limits');
        $page->assertSeeInOrder(['signIn', 'address', '203.0.113.0/64', '15 Jan 2030, 09:30 UTC', '42 seconds']);
        $page->assertSee('<option value="signIn" selected', false);
        $this->assertSame('signIn', $this->api->callsTo('GET', '/api/v1/rateLimitHits')[0]['query']['rateLimitClass']);
    }

    public function test_a_person_who_may_not_view_limits_is_not_offered_them_and_is_shown_the_refusal(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/rateLimitHits', 403, A::refusal('permissionMissing', 'You may not see the rate limits.'));

        $page = $this->get('/admin/limits');

        self::assertAdminPage($page, 403);
        self::assertMenuLacks($page, 'Rate limits');
        $page->assertSee('You may not see the rate limits.');
    }

    public function test_the_blocked_addresses_are_listed_a_page_at_a_time(): void
    {
        $this->signInHolding(['system.rateLimit.view']);
        $this->api->answer('GET', '/api/v1/blockedAddresses', 200, A::list([A::blockedAddress('block', '198.51.100.0/24', 'Guessing passwords')], 'nextBlocks'));

        $page = $this->get('/admin/limits/blocked');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['198.51.100.0/24', 'Guessing passwords', 'when lifted']);
        $page->assertSee('cursor=nextBlocks', false);
    }

    public function test_blocking_an_address_sends_its_end_and_no_confirmation_unless_ticked(): void
    {
        $this->signInHolding(['system.rateLimit.view', 'system.address.block']);
        $this->api->answer('POST', '/api/v1/blockedAddresses', 201, A::blockedAddress('block', '198.51.100.0/24', 'Guessing passwords'));

        $this->post('/admin/limits/blocked', ['range' => '198.51.100.0/24', 'reason' => 'Guessing passwords', 'endsAt' => '2030-02-01T08:00'])
            ->assertRedirect('/admin/limits/blocked')->assertSessionHas(AdminFeedback::DONE);
        $this->assertSame(['range' => '198.51.100.0/24', 'reason' => 'Guessing passwords', 'endsAt' => '2030-02-01T08:00:00Z'], $this->api->callsTo('POST', '/api/v1/blockedAddresses')[0]['body']);
    }

    public function test_ones_own_address_is_refused_in_the_apis_words_and_blocked_once_confirmed(): void
    {
        $this->signInHolding(['system.rateLimit.view', 'system.address.block']);
        $this->api->answer('POST', '/api/v1/blockedAddresses', 422, A::refusal('ownAddress', 'This range holds your own address.', ['range' => 'It holds your own address.']));
        $this->api->answer('POST', '/api/v1/blockedAddresses', 201, A::blockedAddress('block', '192.0.2.0/24', 'Testing'));
        $this->api->answer('GET', '/api/v1/blockedAddresses', 200, A::list([]));

        $refused = $this->from('/admin/limits/blocked')->post('/admin/limits/blocked', ['range' => '192.0.2.0/24', 'reason' => 'Testing', 'endsAt' => '']);

        $this->assertBackWithRefusal($refused, '/admin/limits/blocked', 'This range holds your own address.', 'blockRange');
        $this->post('/admin/limits/blocked', ['range' => '192.0.2.0/24', 'reason' => 'Testing', 'endsAt' => '', 'confirmOwnAddress' => '1'])->assertRedirect('/admin/limits/blocked');
        $this->assertSame(['range' => '192.0.2.0/24', 'reason' => 'Testing', 'confirmOwnAddress' => true], $this->api->callsTo('POST', '/api/v1/blockedAddresses')[1]['body']);
    }

    public function test_lifting_a_block_names_it_and_a_block_the_api_does_not_find_is_shown(): void
    {
        $this->signInHolding(['system.rateLimit.view', 'system.address.block']);
        $this->api->answer('DELETE', '/api/v1/blockedAddresses/'.A::id('block'), 204);
        $this->api->answer('DELETE', '/api/v1/blockedAddresses/'.A::id('gone'), 404, A::refusal('notFound', 'There is no such block.'));
        $this->api->answer('GET', '/api/v1/blockedAddresses', 200, A::list([]));

        $this->delete('/admin/limits/blocked/'.A::id('block'))->assertRedirect('/admin/limits/blocked')->assertSessionHas(AdminFeedback::DONE, 'The block was lifted.');
        $this->assertBackWithRefusal($this->from('/admin/limits/blocked')->delete('/admin/limits/blocked/'.A::id('gone')), '/admin/limits/blocked', 'There is no such block.');
    }

    public function test_the_block_form_takes_a_range_as_long_as_the_contract_allows_and_no_longer(): void
    {
        $this->signInHolding(['system.rateLimit.view', 'system.address.block']);
        $this->api->answer('GET', '/api/v1/blockedAddresses', 200, A::list([]));

        $page = $this->get('/admin/limits/blocked');

        self::assertAdminPage($page);
        $page->assertSee('name="range" value="" required minlength="2" maxlength="49"', false)->assertSee('at least 2 and at most 49 characters');
    }
}
