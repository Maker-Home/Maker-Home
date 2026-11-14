<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Enums\Catalogue\RateLimitClass;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Services\SignInPages\SignInLinks;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * Signing in with an emailed link (docs/design.md SEC-7, SEC-14, SEC-16, SEC-20, SEC-32, LOG-3): asking
 * answers the same and does the same work for every address, and only the worker decides whether a link
 * goes; opening a link acts on nothing, and the press signs in the browser that makes it, once; a new
 * link leaves an older one working; a link that has run out is refused; links to one address are
 * limited by that address from every source, but for a browser that has signed in as its person before;
 * and the link's secret is kept in no record, log line, audit entry or page.
 */
final class EmailedLinkTest extends SignInPagesTestCase
{
    public function test_asking_for_a_link_answers_the_same_and_does_the_same_work_for_a_known_and_an_unknown_address(): void
    {
        $known = $this->people->withSignIn();
        $unknown = 'nobody-'.Str::lower(Str::random(10)).'@example.org';
        $answers = [];
        foreach ([$this->addressOf($known), $unknown] as $address) {
            $this->cookie = null;
            $this->hasher->checks = 0;
            $answer = $this->browse('POST', '/signIn/link', ['address' => $address]);
            $page = $this->follow($answer);
            $answers[] = [$answer->getStatusCode(), $this->pathOf($answer), (string) preg_replace('/name="_token" value="[^"]+"/', '', (string) $page->getContent()), $this->waitingJobs(), $this->hasher->checks];
        }

        $this->assertSame($answers[0][0], $answers[1][0]);
        $this->assertSame($answers[0][1], $answers[1][1]);
        $this->assertSame($answers[0][2], $answers[1][2], 'The page says the same.');
        $this->assertSame([1, 2], [$answers[0][3], $answers[1][3]], 'Each answer pushed one job, and nothing else was done there.');
        $this->assertSame([0, 0], [$answers[0][4], $answers[1][4]]);
        $this->assertSame([], $this->notifier->sent, 'Nothing is sent by the page itself.');
        $this->workQueue();
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($known)));
        $this->assertCount(1, $this->notifier->sent, 'Nothing goes to the address nobody signs in with.');
    }

    public function test_opening_a_link_acts_on_nothing_and_the_press_signs_in_that_browser_once(): void
    {
        $person = $this->people->withSignIn();
        $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $link = $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($person));
        $this->cookie = null;

        $opened = $this->browse('GET', $link);
        $this->assertSame('/signIn/emailedLink', $this->pathOf($opened));
        $this->follow($opened)->assertStatus(200)->assertSee('Press the button to sign in on this browser.');
        $this->assertSame([], $this->openSessionsOf($person), 'Opening the link signed nobody in.');
        $pressed = $this->browse('POST', '/signIn/emailedLink');

        $this->assertSame('/signIn/security', $this->pathOf($pressed));
        $sessions = $this->openSessionsOf($person);
        $this->assertCount(1, $sessions);
        $this->assertNotNull($sessions[0]->emailed_link_proven_at);
        $this->assertNull($sessions[0]->password_proven_at);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $link)), 'The link works once.');
        $this->travel(SignInLinks::SECOND_PRESS_SECONDS + 1)->seconds();
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/emailedLink')));
        $this->assertCount(1, $this->openSessionsOf($person));
    }

    public function test_a_new_link_leaves_an_older_one_working(): void
    {
        $person = $this->people->withSignIn();
        $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)]);
        $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $sent = $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($person));
        $this->assertCount(2, $sent);
        $older = (string) parse_url($sent[0]->secrets['link'], PHP_URL_PATH);

        $this->cookie = null;
        $this->browse('GET', $older);
        $pressed = $this->browse('POST', '/signIn/emailedLink');

        $this->assertSame('/signIn/security', $this->pathOf($pressed));
        $this->assertCount(1, $this->openSessionsOf($person));
    }

    public function test_a_link_that_has_run_out_is_refused(): void
    {
        $person = $this->people->withSignIn();
        $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $link = $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($person));
        $this->browse('GET', $link);

        $this->travel($this->settings->integer(SignInPagesSettings::SIGN_IN_LINK_SECONDS) + 1)->seconds();

        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/emailedLink')));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $link)));
        $this->follow($this->browse('GET', $link))->assertStatus(200)->assertSee('This link has been used already, has run out, or was not one we sent.');
        $this->assertSame([], $this->openSessionsOf($person));
    }

    public function test_links_to_one_address_are_limited_by_that_address_from_every_source_but_for_a_browser_signed_in_as_its_person(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 2);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $address = $this->addressOf($person);
        $answers = [];
        foreach (['2001:db8:40::1', '2001:db8:41::1', '2001:db8:42::1'] as $source) {
            $this->cookie = null;
            $this->browserAddress = $source;
            $answers[] = $this->browse('POST', '/signIn/link', ['address' => $address])->getStatusCode();
        }

        $this->assertSame([303, 303, 429], $answers, 'The third link to the address is refused, from a source of its own.');
        $this->cookie = null;
        $this->browserAddress = '2001:db8:43::1';
        $this->signInWithPassword($address);
        $this->assertSame(303, $this->browse('POST', '/signIn/link', ['address' => $address])->getStatusCode(), 'A browser that has signed in as the person is not held to it.');
        $this->assertSame(303, $this->browse('POST', '/signIn/link', ['address' => 'another-'.$address])->getStatusCode(), 'Another address is counted on its own.');
    }

    public function test_a_link_s_secret_is_kept_in_no_record_log_line_audit_entry_or_page(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $person = $this->people->withSignIn();
        $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $target = $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($person))[0];
        $link = $target->secrets['link'];
        $secret = substr((string) parse_url($link, PHP_URL_PATH), strlen('/signIn/links/'));
        $this->assertSame(43, strlen($secret));

        $pages = [$this->browse('GET', '/signIn/links/'.$secret)];
        $pages[] = $this->follow($pages[0]);
        $pages[] = $this->browse('POST', '/signIn/emailedLink');
        $pages[] = $this->follow($pages[2]);

        $this->assertNotContains($link, $target->parameters, 'The message\'s plain parameters, which its record keeps, do not hold the link.');
        foreach ($target->parameters as $value) {
            $this->assertStringNotContainsString($secret, $value);
        }
        $stored = (new SignInLink)->newQuery()->where('person_id', $person->id)->firstOrFail();
        $this->assertSame(hash('sha256', $secret), $stored->fingerprint);
        foreach ($stored->getAttributes() as $value) {
            $this->assertStringNotContainsString($secret, (string) $value);
        }
        foreach (['audit_entries', 'audit_sensitive_values', 'jobs', 'failed_jobs', 'sessions'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($secret, (string) json_encode($row), "No row of {$table} holds the secret.");
            }
        }
        $this->assertStringNotContainsString($secret, (string) json_encode($log->entries()), 'No log line holds the secret.');
        foreach ($pages as $page) {
            $this->assertStringNotContainsString($secret, (string) $page->getContent());
            $this->assertStringNotContainsString($secret, (string) $page->headers->get('Location'));
        }
        $this->assertSame('no-referrer', $pages[0]->headers->get('Referrer-Policy'));
        $this->assertCount(1, (new SignInSession)->newQuery()->where('person_id', $person->id)->whereNull('ended_at')->get());
    }
}
