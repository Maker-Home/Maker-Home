<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\DevBar\DevBarChoice;
use App\Services\Theme\ThemeChoice;
use App\Support\FrontendWiring;

/**
 * Preferences (`docs/reference/architecture.md`), with the client faked: the account menu's entry opens it in the
 * modal; it is a page of its own that draws Appearance with the theme's control and Advanced with the
 * development bar's, the present choice of each pressed, and Close in place of Save; a choice of the bar
 * sets its cookie, sends one merge of the frontend's app data naming the bar alone and goes back to the
 * page it was sent from; and a page for nobody signed in is the sign-in's.
 */
final class PreferencesTest extends PortalTestCase
{
    public function test_the_page_draws_appearance_and_advanced_each_choice_pressed_and_close_in_place_of_save(): void
    {
        $this->signInAsMember();
        $this->withSession([ThemeChoice::CHECKED => true, DevBarChoice::CHECKED => true]);

        $page = $this->withCookie(ThemeChoice::COOKIE, 'auto')->from('http://localhost/portal/lists')->get('/preferences');

        self::assertPortalPage($page);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#data-mh-modal-body data-mh-modal-title="Preferences"#', $html);
        $this->assertStringContainsString('<p class="mh-modal__line">Your own choices for this site.</p>', $html);
        $this->assertMatchesRegularExpression('#data-testid="preferencesAppearance".*Appearance.*data-testid="themeChoice".*data-testid="preferencesAdvanced".*Advanced.*data-testid="devBarChoice"#s', $html);
        $this->assertMatchesRegularExpression('#value="auto" aria-pressed="true" data-mh-theme-choice#', $html);
        $this->assertStringContainsString('Lists the calls each page makes to the member system, at the foot of the page.', $html);
        $this->assertMatchesRegularExpression('#value="on" aria-pressed="true" data-testid="devBar-on"#', $html, 'On from the start on a development site.');
        $this->assertMatchesRegularExpression('#value="off" aria-pressed="false" data-testid="devBar-off"#', $html);
        $this->assertMatchesRegularExpression('#href="/portal/lists" data-mh-modal-close data-testid="modalClose"#', $html, 'Close goes back to the page it was opened from.');
        $this->assertStringNotContainsString('data-testid="modalSave"', $html);
        $this->assertMatchesRegularExpression('#href="http://localhost/preferences" data-mh-modal data-mh-target="devBar" data-testid="preferencesEntry"#', self::accountMenuOf($page), 'The account menu opens it in the modal.');
    }

    public function test_a_choice_of_the_bar_sets_its_cookie_sends_one_merge_naming_it_alone_and_goes_back(): void
    {
        $this->readAppData();
        $this->signInAsMember();
        $this->api->respond('PATCH', $this->appData(), 200, $this->appDataResponse(['devBar' => 'off']));
        $this->api->respond('PATCH', $this->appData(), 200, $this->appDataResponse(['devBar' => 'on']));

        $this->from('http://localhost/portal/lists?page=2')->post('/dev-bar', ['devBar' => 'off'])->assertRedirect('/portal/lists?page=2')->assertCookie(DevBarChoice::COOKIE, 'off');
        $this->from('http://localhost/preferences')->post('/dev-bar', ['devBar' => 'on'])->assertRedirect('/preferences')->assertCookie(DevBarChoice::COOKIE, 'on');

        $this->assertSame(
            ['{"data":{"devBar":"off"}}', '{"data":{"devBar":"on"}}'],
            array_map(static fn (array $call): string => json_encode($call['body'], JSON_THROW_ON_ERROR), $this->api->callsTo('PATCH', $this->appData())),
        );
    }

    public function test_a_word_that_is_neither_on_nor_off_is_refused_and_keeps_nothing(): void
    {
        $this->signInAsMember();

        $this->from('http://localhost/portal/lists')->post('/dev-bar', ['devBar' => 'maybe'])->assertStatus(422)->assertCookieMissing(DevBarChoice::COOKIE);
    }

    public function test_nobody_signed_in_is_sent_to_sign_in(): void
    {
        $this->get('/preferences')->assertRedirect('/sign-in?returnTo=%2Fpreferences');
        $this->post('/dev-bar', ['devBar' => 'on'])->assertRedirect()->assertCookieMissing(DevBarChoice::COOKIE);
    }

    /**
     * The path of the frontend's app data for the signed-in person.
     */
    private function appData(): string
    {
        return '/api/v1/people/'.$this->personId.'/appData/'.$this->app->make(FrontendWiring::class)->clientId();
    }

    /**
     * The frontend's app data for the signed-in person, as the API answers it.
     *
     * @param  array<string, mixed>  $data  What it holds.
     * @return array<string, mixed>
     */
    private function appDataResponse(array $data): array
    {
        $clientId = $this->app->make(FrontendWiring::class)->clientId();

        return ['etag' => '"r5d1c0a4e3b2f19087a6c5d4e3f2a1b0c"', 'personId' => $this->personId, 'client' => ['etag' => '"r0b1a2c3d4e5f60718293a4b5c6d7e8f9"', 'id' => $clientId, 'name' => 'Reference frontend'], 'data' => (object) $data];
    }
}
