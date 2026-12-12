<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Enums\Catalogue\RateLimitClass;
use App\Services\SignInPages\AddressFingerprints;
use App\Services\SignInPages\LinkAddressLimits;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Support\Facades\DB;

/**
 * Links emailed to one address at strangers' asking are held to an hour's number and a day's, beside
 * the minute's, and a browser that has signed in with the address has a day's number of its own
 * (docs/design.md SEC-14, NTF-7, SEC-63).
 */
final class LinksToOneAddressTest extends SignInPagesTestCase
{
    public function test_past_the_hours_number_fresh_sources_are_refused_and_the_owners_browser_still_gets_a_link(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 100);
        $this->settings->set(SignInPagesSettings::LINKS_TO_ADDRESS_PER_HOUR, 2);
        $this->settings->set(SignInPagesSettings::LINK_LAST_WAY_INTERVAL_SECONDS, 7_200);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('POST', '/signIn/signOut');
        $own = $this->cookie;
        $strangers = [];
        foreach (range(1, 4) as $source) {
            $this->cookie = null;
            $this->browserAddress = self::randomAddress('2001:db8:40', (string) $source);
            $strangers[] = $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)])->getStatusCode();
        }
        $this->cookie = $own;
        $this->browserAddress = self::randomAddress('2001:db8:41', '1');
        $owner = $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)])->getStatusCode();
        $this->workQueue();

        $this->assertSame([303, 303, 303, 429], $strangers, 'Past the hour\'s number one link goes by the last way in, and each fresh source after it is refused.');
        $this->assertSame(303, $owner);
        $this->assertCount(4, $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($person)), 'The owner\'s browser got a link of its own.');

        $this->travel(61)->minutes();
        $this->cookie = null;
        $this->browserAddress = self::randomAddress('2001:db8:40', '9');
        $this->assertSame(303, $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)])->getStatusCode(), 'The next hour a stranger may ask again.');
    }

    public function test_the_days_number_holds_across_hours_and_a_known_browser_has_a_larger_one_of_its_own(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 100);
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 100);
        $this->settings->set(SignInPagesSettings::LINKS_TO_ADDRESS_PER_HOUR, 100);
        $this->settings->set(SignInPagesSettings::LINKS_TO_ADDRESS_PER_DAY, 2);
        $this->settings->set(SignInPagesSettings::LINKS_FROM_KNOWN_BROWSER_PER_DAY, 3);
        $this->settings->set(SignInPagesSettings::LINK_LAST_WAY_INTERVAL_SECONDS, 60);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('POST', '/signIn/signOut');
        $own = $this->cookie;
        $strangers = [];
        foreach (range(1, 3) as $source) {
            if ($source > 1) {
                $this->travel(2)->hours();
            }
            $this->cookie = null;
            $this->browserAddress = self::randomAddress('2001:db8:42', (string) $source);
            $strangers[] = $this->browse('POST', '/signIn/reset', ['address' => $this->addressOf($person)])->getStatusCode();
        }
        $this->cookie = null;
        $this->browserAddress = self::randomAddress('2001:db8:42', '9');
        $strangers[] = $this->browse('POST', '/signIn/reset', ['address' => $this->addressOf($person)])->getStatusCode();
        $this->cookie = $own;
        $this->browserAddress = self::randomAddress('2001:db8:43', '1');
        $owner = [];
        foreach (range(1, 4) as $asked) {
            $owner[] = $this->browse('POST', '/signIn/reset', ['address' => $this->addressOf($person)])->getStatusCode();
        }

        $this->assertSame([303, 303, 303, 429], $strangers, 'The third, past the day\'s number, goes by the last way in, and the fourth in the same interval is refused.');
        $this->assertSame([303, 303, 303, 429], $owner, 'The owner\'s browser is held to its own day\'s number, and only to that.');
    }

    public function test_an_address_nobody_signs_in_with_is_answered_the_same_past_the_number(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 100);
        $this->settings->set(SignInPagesSettings::LINKS_TO_ADDRESS_PER_HOUR, 1);
        $person = $this->people->withSignIn();
        $responses = [];
        foreach ([$this->addressOf($person), 'nobody-'.bin2hex(random_bytes(5)).'@example.org'] as $index => $address) {
            foreach (range(1, 3) as $asked) {
                $this->cookie = null;
                $this->browserAddress = self::randomAddress('2001:db8:44', $index.$asked);
                $responses[$index][] = $this->browse('POST', '/signIn/link', ['address' => $address])->getStatusCode();
            }
        }

        $this->assertSame([[303, 303, 429], [303, 303, 429]], $responses);
    }

    public function test_a_stranger_who_spends_an_addresss_links_and_wrong_passwords_leaves_the_owner_a_way_in_from_a_new_browser(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 100);
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 100);
        $this->settings->set(SignInPagesSettings::LINKS_TO_ADDRESS_PER_HOUR, 2);
        $this->settings->set(SignInPagesSettings::LINKS_TO_ADDRESS_PER_DAY, 2);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_PER_ADDRESS_PER_DAY, 2);
        $this->settings->set(SignInPagesSettings::LINK_LAST_WAY_INTERVAL_SECONDS, 600);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $address = $this->addressOf($person);
        $this->browserAddress = self::randomAddress('2001:db8:45', '1');
        foreach (range(1, 3) as $guess) {
            $this->signInWithPassword($address, 'a guess that is wrong '.$guess);
        }
        $this->browse('POST', '/signIn/link', ['address' => $address]);
        $this->browse('POST', '/signIn/link', ['address' => $address]);
        $this->travel(11)->minutes();
        $this->assertSame(303, $this->browse('POST', '/signIn/link', ['address' => $address])->getStatusCode(), 'The stranger\'s ask in a new interval still goes, to the owner\'s mailbox.');
        $this->workQueue();
        $sent = count($this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address));

        $this->cookie = null;
        $this->browserAddress = self::randomAddress('2001:db8:46', '1');
        $this->assertSame('/signIn', $this->pathOf($this->signInWithPassword($address)), 'Past the ceiling the owner\'s password is not checked in a new browser.');
        $this->assertSame(429, $this->browse('POST', '/signIn/link', ['address' => $address])->getStatusCode(), 'The stranger took this interval\'s one link.');
        $this->travel(11)->minutes();
        $this->assertSame(303, $this->browse('POST', '/signIn/link', ['address' => $address])->getStatusCode(), 'In the next interval the owner\'s ask goes.');
        $this->workQueue();

        $this->assertCount($sent + 1, $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address));
        $link = $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $address);
        $this->assertSame('/signIn/emailedLink', $this->pathOf($this->browse('GET', $link)));
        $this->browse('POST', '/signIn/emailedLink');
        $this->assertCount(1, $this->openSessionsOf($person), 'The link signs the owner in.');
    }

    public function test_a_signed_in_browsers_links_to_its_own_address_are_held_to_a_days_number(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 100);
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 100);
        $this->settings->set(SignInPagesSettings::LINKS_TO_OWN_ADDRESS_PER_DAY, 2);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $responses = [];
        foreach (range(1, 3) as $asked) {
            $responses[] = $this->browse('POST', '/signIn/security/link', ['change' => 'password'])->getStatusCode();
        }

        $this->assertSame([303, 303, 429], $responses);
        $this->assertCount(2, $this->notifier->to(SignInPagesNotices::SECURITY_REAUTHENTICATION_LINK, $this->addressOf($person)));
        $this->travel(1)->days();
        $this->travel(1)->seconds();
        $this->assertSame(303, $this->browse('POST', '/signIn/security/link', ['change' => 'password'])->getStatusCode(), 'The next day it may ask again.');
    }

    public function test_a_refusal_by_the_minutes_count_names_the_address_by_its_keyed_fingerprint_alone(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 1);
        $address = 'counted-'.bin2hex(random_bytes(5)).'@example.org';
        $responses = [];
        foreach (range(1, 2) as $source) {
            $this->cookie = null;
            $this->browserAddress = self::randomAddress('2001:db8:47', (string) $source);
            $responses[] = $this->browse('POST', '/signIn/link', ['address' => strtoupper($address)])->getStatusCode();
        }

        $this->assertSame([303, 429], $responses);
        $subjects = DB::table('security_events')->where('subject', 'like', LinkAddressLimits::EVENT_SUBJECT.'%')->pluck('subject')->all();
        $this->assertContains(LinkAddressLimits::EVENT_SUBJECT.$this->app->make(AddressFingerprints::class)->of($address), $subjects);
        $this->assertSame(0, DB::table('security_events')->whereRaw('lower(subject) like ?', ['%'.$address.'%'])->count(), 'No event holds the address.');
        $this->assertSame(0, DB::table('security_events')->where('subject', 'like', '%'.hash('sha256', $address).'%')->count(), 'Nor its bare hash.');
    }
}
