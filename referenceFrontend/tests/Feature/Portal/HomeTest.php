<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use App\Support\Portal\PortalSlots;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The portal's home (App\Http\Controllers\Portal\Home\ShowHome): the person's name, their standing in
 * plain words, the cards and banners later packages add, the menu, and what the page hands the portal's
 * script to keep for the offline page.
 */
final class HomeTest extends PortalTestCase
{
    public function test_nobody_signed_in_is_sent_to_sign_in_and_back(): void
    {
        $this->get('/portal')->assertRedirect('http://localhost/signIn?returnTo=%2Fportal');
        $this->assertSame([], $this->api->calls);
    }

    public function test_the_home_greets_the_person_and_says_where_their_membership_stands(): void
    {
        $this->signInAsMember(['name' => 'Ada Sample'], [self::membershipAnswer('good', 'Sample monthly')]);

        $response = $this->get('/portal');

        self::assertPortalPage($response);
        $response->assertSee('Hello, Ada Sample');
        $response->assertSee('Your membership is in good standing.');
        $response->assertSee('Plan: Sample monthly');
        $response->assertSee('data-mh-keep data-name="Ada Sample" data-standing="Your membership is in good standing."', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/people/'.$this->personId));
    }

    /**
     * Each standing the API derives, and the sentence the home says for it.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function standings(): array
    {
        return [
            'good' => ['good', 'Your membership is in good standing.'],
            'grace' => ['grace', 'A payment is late. Your membership is in its grace period and still counts until the grace period ends.'],
            'pending' => ['pending', 'Your membership has not started yet.'],
            'lapsed' => ['lapsed', 'Your membership has lapsed: it is no longer paid for.'],
            'paused' => ['paused', 'Your membership is paused.'],
            'suspended' => ['suspended', 'Your membership is suspended.'],
            'ended' => ['ended', 'Your membership has ended.'],
        ];
    }

    /**
     * @param  string  $standing  The standing the API answers.
     * @param  string  $sentence  What the home says.
     */
    #[DataProvider('standings')]
    public function test_each_standing_is_told_in_plain_words(string $standing, string $sentence): void
    {
        $this->signInAsMember([], [self::membershipAnswer($standing)]);

        $this->get('/portal')->assertOk()->assertSee($sentence);
    }

    public function test_the_newest_membership_that_has_not_ended_is_the_one_told(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('ended', 'Old plan'), self::membershipAnswer('grace', 'Current plan')]);

        $this->get('/portal')->assertOk()->assertSee('Plan: Current plan')->assertSee('grace period')->assertDontSee('Old plan');
    }

    public function test_a_person_with_no_membership_is_told_so(): void
    {
        $this->signInAsMember();

        $this->get('/portal')->assertOk()->assertSee('You have no membership.')->assertDontSee('Plan:');
    }

    public function test_a_refused_record_is_shown_in_the_apis_words_and_nothing_is_kept(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 429, A::refusal('overLimit', 'Too many requests just now. Wait a minute.'));

        $response = $this->get('/portal');

        self::assertPortalPage($response);
        $response->assertSee('Too many requests just now. Wait a minute.')->assertSee('data-testid="refusal"', false);
        $response->assertDontSee('A developer\'s message the page never shows.');
        $response->assertDontSee('data-mh-keep', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/memberships'));
    }

    public function test_refused_memberships_are_shown_in_the_apis_words_and_nothing_is_kept(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['name' => 'Ada Sample']));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/memberships', 503, A::refusal('unavailable', 'The member system is busy. Try again soon.'));

        $response = $this->get('/portal');

        $response->assertOk()->assertSee('Hello, Ada Sample')->assertSee('The member system is busy. Try again soon.');
        $response->assertDontSee('data-mh-keep', false);
    }

    public function test_the_page_loads_the_portals_script_names_the_manifest_and_the_worker(): void
    {
        $this->signInAsMember();

        $html = (string) $this->get('/portal')->getContent();

        $this->assertMatchesRegularExpression('#<link rel="manifest" href="/portal/manifest\.webmanifest">#', $html);
        $this->assertMatchesRegularExpression('#<script src="/assets/portal/portal\.js\?v=\d+" data-service-worker="/portal/serviceWorker\.js\?v=\d+" data-worker-scope="/portal" data-update-browser="/portal/updateBrowser" defer></script>#', $html);
    }

    public function test_the_menu_offers_the_portals_pages_in_order_and_marks_the_one_shown(): void
    {
        $this->signInAsMember();

        $html = (string) $this->get('/portal/profile')->getContent();

        $this->assertMatchesRegularExpression('#<span class="nav-link-title">Home</span>.*<span class="nav-link-title">Profile</span>.*<span class="nav-link-title">Security</span>#s', $html);
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/portal/profile"\s+aria-current="page"\s*>#', $html);
        $this->assertDoesNotMatchRegularExpression('#href="http://localhost/portal"\s+aria-current#', $html);
        $this->assertStringContainsString('data-mh-sign-out', $html);
    }

    public function test_an_entry_whose_page_is_not_for_the_person_is_not_offered(): void
    {
        $this->app->afterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('For guardians', 'portal.security', 15, static fn (PortalPerson $person): bool => $person->children() !== []));
        });

        $this->signInAsMember();

        $this->assertStringNotContainsString('For guardians', (string) $this->get('/portal')->getContent());
    }

    public function test_the_cards_and_banners_later_packages_add_are_drawn_in_their_order(): void
    {
        View::addNamespace('portalTest', __DIR__.'/views');
        $this->app->afterResolving(PortalSlots::class, static function (PortalSlots $slots): void {
            $slots->addCard('portalTest::secondCard', 20);
            $slots->addCard('portalTest::firstCard', 10);
            $slots->addBanner('portalTest::banner', 10);
        });
        $this->signInAsMember();

        $html = (string) $this->get('/portal')->getContent();

        $this->assertMatchesRegularExpression('#data-testid="testBanner".*data-testid="standing".*data-testid="firstCard".*data-testid="secondCard"#s', $html);
    }
}
