<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Enums\Catalogue\RateLimitClass;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;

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

        $this->assertSame([303, 303, 429, 429], $strangers, 'Each fresh source past the hour\'s number is refused.');
        $this->assertSame(303, $owner);
        $this->assertCount(3, $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($person)), 'The owner\'s browser got a link of its own.');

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
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('POST', '/signIn/signOut');
        $own = $this->cookie;
        $strangers = [];
        foreach (range(1, 3) as $source) {
            $this->cookie = null;
            $this->browserAddress = self::randomAddress('2001:db8:42', (string) $source);
            $strangers[] = $this->browse('POST', '/signIn/reset', ['address' => $this->addressOf($person)])->getStatusCode();
            $this->travel(2)->hours();
        }
        $this->cookie = $own;
        $this->browserAddress = self::randomAddress('2001:db8:43', '1');
        $owner = [];
        foreach (range(1, 4) as $asked) {
            $owner[] = $this->browse('POST', '/signIn/reset', ['address' => $this->addressOf($person)])->getStatusCode();
        }

        $this->assertSame([303, 303, 429], $strangers);
        $this->assertSame([303, 303, 303, 429], $owner, 'The owner\'s browser is held to its own day\'s number, and only to that.');
    }

    public function test_an_address_nobody_signs_in_with_is_answered_the_same_past_the_number(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 100);
        $this->settings->set(SignInPagesSettings::LINKS_TO_ADDRESS_PER_HOUR, 1);
        $person = $this->people->withSignIn();
        $answers = [];
        foreach ([$this->addressOf($person), 'nobody-'.bin2hex(random_bytes(5)).'@example.org'] as $index => $address) {
            foreach (range(1, 2) as $asked) {
                $this->cookie = null;
                $this->browserAddress = self::randomAddress('2001:db8:44', $index.$asked);
                $answers[$index][] = $this->browse('POST', '/signIn/link', ['address' => $address])->getStatusCode();
            }
        }

        $this->assertSame([[303, 429], [303, 429]], $answers);
    }
}
