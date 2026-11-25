<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Limits\ShowPublicCheckout;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin's public checkout page (docs/design.md SEC-12, SEC-29): how public checkout stands, since when
 * and why, with the guard's alerts a page at a time; pausing it with a reason by a form of its own that
 * opens in a modal, the API's refusal in its words; resuming it with one press; and nothing offered to a
 * person who may not manage it.
 */
final class PublicCheckoutScreensTest extends AdminScreenTestCase
{
    public function test_an_open_checkout_says_so_offers_a_pause_and_lists_no_alerts(): void
    {
        $this->signInHolding(['system.checkoutAlert.view', 'system.checkoutState.pause', 'system.checkoutState.resume']);
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::state('open'));
        $this->api->answer('GET', '/api/v1/checkoutAlerts', 200, A::list([]));

        $page = $this->get('/admin/limits/checkout');

        self::assertAdminPage($page);
        $page->assertDontSee('<span class="nav-link-title">Public checkout</span>', false);
        $page->assertSeeInOrder(['Status', 'Open', 'Why', 'Payments on the public pages are taken as usual.']);
        $page->assertDontSee('data-testid="checkoutSince"', false)->assertDontSee('data-testid="resumeForm"', false);
        $page->assertSee('href="http://localhost/admin/limits/checkout/pause" data-mh-modal data-mh-target="'.ShowPublicCheckout::PARTS.'" data-testid="openPauseForm"', false);
        $page->assertSee('No alerts. No source has reached a limit.');
        $this->assertSame(['/api/v1/checkoutState', '/api/v1/checkoutAlerts'], array_values(array_filter(
            array_column($this->api->callsBesideTheOrganization(), 'path'),
            static fn (string $path): bool => str_starts_with($path, '/api/v1/checkout'),
        )));
    }

    public function test_a_pause_shows_since_when_and_why_offers_resume_and_lists_the_alerts_a_page_at_a_time(): void
    {
        $this->signInHolding(['system.checkoutAlert.view', 'system.checkoutState.pause', 'system.checkoutState.resume', 'members.person.view']);
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::state('paused', A::MOMENT, 'declines'));
        $this->api->answer('GET', '/api/v1/checkoutAlerts', 200, A::list([
            self::alert('allTogether', null, null, 'pauseNumber'),
            self::alert('address', '203.0.113.0/64', null, 'ownNumber'),
            self::alert('emailAddress', null, null, 'ownNumber'),
            self::alert('payer', null, A::personSummary('payer', 'Sample Payer'), 'ownNumber'),
            self::alert('event', A::id('event'), null, 'ownNumber'),
        ], 'nextAlerts'));

        $page = $this->get('/admin/limits/checkout?cursor=thisPage');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Paused', 'Since', '15 Jan 2030, 09:30 UTC', 'Why', 'Too many payments were declined, so it paused by itself.']);
        $page->assertSee('data-testid="resumeForm"', false)->assertSee('>Resume checkout</button>', false)->assertDontSee('data-testid="openPauseForm"', false);
        $page->assertSeeInOrder(['All public forms', 'Pause limit', 'IP address', '203.0.113.0/64', 'Its own limit', 'Email address', 'Not shown', 'Signed-in payer', 'Sample Payer', 'Event'], false);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('payer').'"', false)->assertSee('href="http://localhost/admin/events/'.A::id('event').'"', false);
        $page->assertSee('cursor=nextAlerts', false)->assertDontSee('>allTogether<', false)->assertDontSee('>pauseNumber<', false);
        $this->assertSame('thisPage', $this->api->callsTo('GET', '/api/v1/checkoutAlerts')[0]['query']['cursor']);
    }

    public function test_a_challenge_and_a_pause_by_an_admin_read_in_words(): void
    {
        $this->signInHolding(['system.checkoutAlert.view', 'system.checkoutState.pause', 'system.checkoutState.resume']);
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::state('challenged'));
        $this->api->answer('GET', '/api/v1/checkoutAlerts', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::state('paused', A::MOMENT, 'byHand'));
        $this->api->answer('GET', '/api/v1/checkoutAlerts', 200, A::list([]));

        $this->get('/admin/limits/checkout')->assertOk()->assertSeeInOrder(['Challenge', 'every payment on the public pages asks a challenge first.'])->assertSee('data-testid="openPauseForm"', false);
        $this->get('/admin/limits/checkout')->assertOk()->assertSeeInOrder(['Paused', 'An admin paused it.'])->assertSee('data-testid="resumeForm"', false);
    }

    public function test_a_person_who_may_only_look_is_drawn_pause_and_resume_disabled(): void
    {
        $this->signInHolding(['system.checkoutAlert.view']);
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::state('paused', A::MOMENT, 'byHand'));
        $this->api->answer('GET', '/api/v1/checkoutAlerts', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::state('open'));
        $this->api->answer('GET', '/api/v1/checkoutAlerts', 200, A::list([]));

        $paused = $this->get('/admin/limits/checkout');
        $open = $this->get('/admin/limits/checkout');

        self::assertAdminPage($paused);
        $paused->assertDontSee('<span class="nav-link-title">Public checkout</span>', false);
        $paused->assertSee('Paused')->assertDontSee('data-testid="openPauseForm"', false);
        $this->assertDoesNotMatchRegularExpression('/<form [^>]*data-testid="resumeForm"/', (string) $paused->getContent());
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="resumeForm">Resume checkout/', (string) $paused->getContent());
        $open->assertOk()->assertSee('Open')->assertDontSee('data-testid="resumeForm"', false);
        $this->assertDoesNotMatchRegularExpression('/<a [^>]*data-testid="openPauseForm"/', (string) $open->getContent());
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="openPauseForm">Pause checkout/', (string) $open->getContent());
    }

    public function test_the_page_drawn_with_the_view_permission_alone_leaves_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/limits/checkout', [PermissionKey::SystemCheckoutAlertView], function (): void {
            $this->api->answer('GET', '/api/v1/checkoutState', 200, self::state('paused', A::MOMENT, 'byHand'));
            $this->api->answer('GET', '/api/v1/checkoutAlerts', 200, A::list([]));
        });
    }

    public function test_a_person_who_may_not_see_the_alerts_is_shown_the_refusal(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::state('open'));
        $this->api->answer('GET', '/api/v1/checkoutAlerts', 403, A::refusal('permissionMissing', 'You may not see the checkout alerts.', [], 'system.checkoutAlert.view'));

        $page = $this->get('/admin/limits/checkout');

        self::assertAdminPage($page, 403);
        $page->assertDontSee('<span class="nav-link-title">Public checkout</span>', false);
        $page->assertSee('You may not see the checkout alerts.');
    }

    public function test_pausing_sends_the_reason_and_comes_back_to_the_page_saying_so(): void
    {
        $this->signInHolding(['system.checkoutAlert.view', 'system.checkoutState.pause', 'system.checkoutState.resume']);
        $this->api->answer('POST', '/api/v1/checkoutState/pause', 200, self::state('paused', A::MOMENT, 'byHand'));

        $this->put('/admin/limits/checkout/pause', ['etag' => '"rTestTag"', 'reason' => 'Declines from many addresses at once.'])
            ->assertRedirect('/admin/limits/checkout')->assertSessionHas(AdminFeedback::DONE, 'Public checkout is paused. Nobody can pay on the public pages until it is resumed.');
        $this->assertSame(['reason' => 'Declines from many addresses at once.'], $this->api->callsTo('POST', '/api/v1/checkoutState/pause')[0]['body']);
    }

    public function test_a_refused_pause_goes_back_to_its_form_in_the_apis_words_with_the_reason_kept(): void
    {
        $this->signInHolding(['system.checkoutAlert.view', 'system.checkoutState.pause', 'system.checkoutState.resume']);
        $this->api->answer('POST', '/api/v1/checkoutState/pause', 400, A::refusal('malformed', 'Say why checkout is paused.', ['reason' => 'Say why.']));

        $refused = $this->from('/admin/limits/checkout/pause')->put('/admin/limits/checkout/pause', ['etag' => '"rTestTag"', 'reason' => ' ']);

        $this->assertBackWithRefusal($refused, '/admin/limits/checkout/pause', 'Say why checkout is paused.', 'pauseReason');
    }

    public function test_the_pause_form_in_the_modal_is_one_body_takes_a_reason_as_long_as_the_contract_allows_and_a_pause_closes_it(): void
    {
        $this->signInHolding(['system.checkoutAlert.view', 'system.checkoutState.pause', 'system.checkoutState.resume']);
        $this->api->answer('POST', '/api/v1/checkoutState/pause', 200, self::state('paused', A::MOMENT, 'byHand'));
        $modal = [AnswerModal::HEADER => '1'];

        $form = $this->get('/admin/limits/checkout/pause', $modal)->assertOk();
        $saved = $this->from('/admin/limits/checkout')->put('/admin/limits/checkout/pause', ['etag' => '"rTestTag"', 'reason' => 'Testing'], $modal);

        $this->assertSame(1, substr_count((string) $form->getContent(), 'data-mh-modal-body'));
        $form->assertSee('data-mh-modal-title="Pause checkout"', false)->assertSee('>Pause checkout</button>', false)->assertSee('name="_method" value="PUT"', false);
        $form->assertSee('name="reason" value="" required maxlength="500"', false)->assertSee('href="http://localhost/admin/limits/checkout" data-mh-modal-close>Cancel</a>', false);
        $saved->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/limits/checkout');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/checkoutState/pause'));
    }

    public function test_resuming_is_one_press_and_a_refusal_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(['system.checkoutAlert.view', 'system.checkoutState.pause', 'system.checkoutState.resume']);
        $this->api->answer('POST', '/api/v1/checkoutState/resume', 200, self::state('open'));
        $this->api->answer('POST', '/api/v1/checkoutState/resume', 403, A::refusal('permissionMissing', 'You may not resume public checkout.', [], 'system.checkoutState.resume'));
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::state('open'));
        $this->api->answer('GET', '/api/v1/checkoutAlerts', 200, A::list([]));

        $this->delete('/admin/limits/checkout/pause', ['etag' => '"rTestTag"'])->assertRedirect('/admin/limits/checkout')->assertSessionHas(AdminFeedback::DONE, 'Public checkout is resumed.');
        $this->assertBackWithRefusal($this->from('/admin/limits/checkout')->delete('/admin/limits/checkout/pause', ['etag' => '"rTestTag"']), '/admin/limits/checkout', 'You may not resume public checkout.');
        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/checkoutState/resume'));
    }

    public function test_resume_in_place_redraws_the_head_with_pause_and_the_status_open(): void
    {
        $this->signInHolding(['system.checkoutAlert.view', 'system.checkoutState.pause', 'system.checkoutState.resume']);
        $page = 'http://localhost/admin/limits/checkout';
        $this->api->answer('POST', '/api/v1/checkoutState/resume', 200, self::state('open'));

        $this->call('DELETE', '/admin/limits/checkout/pause', ['etag' => '"rTestTag"'], [], [], InPlace::pressed(ShowPublicCheckout::PARTS, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/checkoutState/resume'));
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::state('open'));
        $this->api->answer('GET', '/api/v1/checkoutAlerts', 200, A::list([]));
        $html = (string) $this->get($page, InPlace::read(ShowPublicCheckout::PARTS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowPublicCheckout::PARTS);
        $this->assertStringContainsString('data-testid="openPauseForm">Pause checkout</a>', $parts['checkoutHead']);
        $this->assertStringNotContainsString('resumeForm', $parts['checkoutHead']);
        $this->assertStringContainsString('Open', $parts['checkoutState']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Public checkout is resumed.</div>', $html);
    }

    public function test_a_pause_saved_in_the_modal_closes_into_the_head_with_resume_and_the_status_paused(): void
    {
        $this->signInHolding(['system.checkoutAlert.view', 'system.checkoutState.pause', 'system.checkoutState.resume']);
        $page = 'http://localhost/admin/limits/checkout';
        $this->api->answer('POST', '/api/v1/checkoutState/pause', 200, self::state('paused', A::MOMENT, 'byHand'));

        $this->call('PUT', '/admin/limits/checkout/pause', ['etag' => '"rTestTag"', 'reason' => 'Testing'], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::state('paused', A::MOMENT, 'byHand'));
        $this->api->answer('GET', '/api/v1/checkoutAlerts', 200, A::list([]));
        $html = (string) $this->get($page, InPlace::read(ShowPublicCheckout::PARTS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowPublicCheckout::PARTS);
        $this->assertStringContainsString('data-mh-target="'.ShowPublicCheckout::PARTS.'" data-testid="resumeForm">', $parts['checkoutHead']);
        $this->assertStringContainsString('data-testid="checkoutSince"', $parts['checkoutState']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Public checkout is paused.', $html);
    }

    public function test_a_person_who_may_only_look_is_drawn_resume_disabled_inside_the_head(): void
    {
        $this->signInHolding(['system.checkoutAlert.view']);
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::state('paused', A::MOMENT, 'byHand'));
        $this->api->answer('GET', '/api/v1/checkoutAlerts', 200, A::list([]));

        $head = InPlace::part((string) $this->get('/admin/limits/checkout')->assertOk()->getContent(), 'checkoutHead');

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="resumeForm">Resume checkout/', $head);
    }

    /**
     * How public checkout stands, as `readCheckoutState` answers it.
     *
     * @param  string  $state  `open`, `challenged` or `paused`.
     * @param  ?string  $pausedAt  When the pause that holds began; null for none.
     * @param  ?string  $pauseCause  What made it; null for none.
     * @return array<string, mixed>
     */
    private static function state(string $state, ?string $pausedAt = null, ?string $pauseCause = null): array
    {
        return ['etag' => '"re187e936001be638fbb6ebaa51421617"', 'state' => $state, 'challenge' => null, 'pausedAt' => $pausedAt, 'pauseCause' => $pauseCause];
    }

    /**
     * One of the guard's alerts.
     *
     * @param  string  $source  What was counted.
     * @param  ?string  $subject  The address, link or event; null for the others.
     * @param  ?array<string, string>  $payer  The payer counted, for a payer's count.
     * @param  string  $reached  The number it reached.
     * @return array<string, mixed>
     */
    private static function alert(string $source, ?string $subject, ?array $payer, string $reached): array
    {
        return ['etag' => '"rb1905f9b336ef856252317f5e03e7833"', 'source' => $source, 'subject' => $subject, 'payer' => $payer, 'starts' => 0, 'attempts' => 7, 'declines' => 6, 'reached' => $reached, 'firstAt' => A::MOMENT, 'lastAt' => A::MOMENT];
    }
}
