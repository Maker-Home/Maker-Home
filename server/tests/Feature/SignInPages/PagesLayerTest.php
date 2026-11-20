<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Enums\Catalogue\RateLimitClass;
use App\Http\Middleware\SignInPages\PageHeaders;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\ApiTestCase;

/**
 * The layer every sign-in page passes through (docs/design.md SEC-7, SEC-14, SEC-18, SEC-55): an address
 * under `/signIn` that no page answers, and a page asked with a method it does not take, are answered by
 * the pages' own page with every header the pages carry; every page is limited by source before a
 * browser session is opened; and a page that emails a link from a signed-in browser is counted by the
 * address the link goes to, the new address typed or the person's own, from every source.
 */
final class PagesLayerTest extends SignInPagesTestCase
{
    public function test_an_address_no_page_answers_and_a_wrong_method_carry_the_pages_headers_and_words(): void
    {
        foreach ([['GET', '/signIn/nowhere'], ['POST', '/signIn/nowhere/at/all'], ['GET', '/signIn/password'], ['PUT', '/signIn/security'], ['POST', '/signIn'], ['DELETE', '/signIn']] as [$method, $path]) {
            $this->cookie = null;
            $answer = $this->browse($method, $path);

            $answer->assertStatus(404);
            $this->assertStringStartsWith(PageHeaders::POLICY, (string) $answer->headers->get(PageHeaders::POLICY_HEADER), "{$method} {$path} carries the policy.");
            $this->assertSame(PageHeaders::TRANSPORT_SECURITY, $answer->headers->get('Strict-Transport-Security'));
            $this->assertSame('DENY', $answer->headers->get('X-Frame-Options'));
            $this->assertSame('no-referrer', $answer->headers->get('Referrer-Policy'));
            $answer->assertSee('There is no page at this address.');
        }
        $this->assertSame(PageHeaders::TRANSPORT_SECURITY, $this->browse('GET', '/signIn')->headers->get('Strict-Transport-Security'));
    }

    public function test_every_page_is_headed_by_the_organizations_name_from_its_settings(): void
    {
        $this->settings->set(SystemSettings::ORGANIZATION_NAME, 'A Sample Workshop Of Its Own');

        foreach (['/signIn', '/signIn/reset', '/signIn/nowhere'] as $path) {
            $this->cookie = null;
            $page = (string) $this->browse('GET', $path)->getContent();
            $this->assertStringContainsString('data-testid="organization">A Sample Workshop Of Its Own</p>', $page, $path);
            $this->assertMatchesRegularExpression('#<title>[^<]+ · A Sample Workshop Of Its Own</title>#', $page, $path);
        }
    }

    public function test_a_source_over_the_pages_limit_is_refused_before_any_browser_session_is_opened(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 3);
        foreach (range(1, 3) as $visit) {
            $this->cookie = null;
            $this->browse('GET', '/signIn')->assertStatus(200);
        }
        $sessions = DB::table('sessions')->count();

        $this->cookie = null;
        $refused = $this->browse('GET', '/signIn');

        $refused->assertStatus(429)->assertSee('Too many attempts from here.');
        $this->assertNull($this->cookie, 'No browser session was given.');
        $this->assertSame($sessions, DB::table('sessions')->count(), 'No session row was written.');
        $this->browserAddress = '2001:db8:21::9';
        $this->browse('GET', '/signIn')->assertStatus(200);
    }

    public function test_a_refusal_before_the_browser_session_is_opened_is_the_pages_own_page_in_a_process_of_its_own(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 1);
        $this->browserAddress = '2001:db8:23::1';
        $this->cookie = null;
        $this->browse('GET', '/signIn')->assertStatus(200);
        // A web server's process draws one page and nothing a page before it shared with the views.
        $this->app->forgetInstance('view');

        $this->cookie = null;
        $this->browse('GET', '/signIn')->assertStatus(429)->assertSee('Too many attempts from here.');
    }

    public function test_links_asked_for_a_new_sign_in_address_are_counted_by_that_address_from_every_source(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 2);
        $new = 'counted-'.Str::lower(Str::random(10)).'@example.org';
        $answers = [];
        foreach (['2001:db8:22::1', '2001:db8:22::2', '2001:db8:22::3'] as $source) {
            $this->browserAddress = $source;
            $this->cookie = null;
            $person = $this->people->withSignIn();
            $this->givePassword($person);
            $this->signInWithPassword($this->addressOf($person));
            $answers[] = $this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => self::PASSWORD, 'address' => $new])->getStatusCode();
        }

        $this->assertSame([303, 303, 429], $answers);
        $this->workQueue();
        $this->assertCount(2, $this->notifier->to(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new));
    }

    public function test_a_link_to_a_signed_in_persons_own_address_is_counted_by_their_sign_in_session_and_never_by_what_strangers_spent(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 2);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $own = $this->cookie;
        $strangers = [];
        foreach (['2001:db8:23::1', '2001:db8:23::2', '2001:db8:23::3'] as $source) {
            $this->browserAddress = $source;
            $this->cookie = null;
            $strangers[] = $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)])->getStatusCode();
        }
        $this->assertSame([303, 303, 429], $strangers, 'Strangers spent the address\'s count.');

        $this->browserAddress = '2001:db8:23::9';
        $this->cookie = $own;
        $answers = [];
        foreach (range(1, 3) as $asked) {
            $answers[] = $this->browse('POST', '/signIn/security/link', ['change' => 'password'])->getStatusCode();
        }

        $this->assertSame([303, 303, 429], $answers, 'The person\'s own browser is counted on its own.');
        $this->assertCount(2, $this->notifier->to(SignInPagesNotices::SECURITY_REAUTHENTICATION_LINK, $this->addressOf($person)));
    }

    public function test_the_message_that_confirms_a_new_address_carries_no_name_the_person_chose(): void
    {
        $entry = collect(SignInPagesNotices::entries())->firstWhere('key', SignInPagesNotices::SIGN_IN_ADDRESS_LINK);
        $this->assertNotNull($entry);

        $this->assertSame(['name' => 'there'], ApiTestCase::withoutTags($entry->typedParameters), 'The name is put out for its neutral word wherever the address was never confirmed.');
        $this->assertSame('there', $entry->neutralized(['name' => 'A name somebody chose'])['name']);
        $undo = collect(SignInPagesNotices::entries())->firstWhere('key', SignInPagesNotices::UNDO_LINK);
        $this->assertNotNull($undo);
        $this->assertStringNotContainsString('{name}', $undo->defaults[0]->body, 'The undo, sent to an address that may be nobody\'s now, names nobody.');
    }
}
