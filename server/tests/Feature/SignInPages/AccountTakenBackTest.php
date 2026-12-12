<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\People\SuppressionReason;
use App\Services\Notifications\SuppressionListService;
use App\Services\SignInPages\PasswordChanges;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What one address is, and who may still reach it, once others have spent its counts (docs/design.md
 * SEC-14, SEC-16, SEC-20, SEC-63, MSG-6, R79, R240): a spelling the counts take for another address
 * finds nobody; a new password makes a stranger of a browser that knew the address; a person's own asks
 * for a new sign-in address are held to a day's number; and an address on the do-not-send list is sent
 * a stranger's link once a day at most.
 */
final class AccountTakenBackTest extends SignInPagesTestCase
{
    public function test_an_address_typed_with_a_dotted_capital_i_for_an_i_finds_nobody(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $address = $this->addressOf($person);
        $this->assertStringContainsString('i', $address);
        $spelled = preg_replace('/i/', 'İ', $address, 1);
        $this->assertIsString($spelled);

        $this->assertSame('/signIn', $this->pathOf($this->signInWithPassword($spelled)), 'The right password for that spelling signs nobody in.');
        $this->assertSame([], $this->openSessionsOf($person));
        $this->browse('POST', '/signIn/link', ['address' => $spelled]);
        $this->workQueue();
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address), 'No link is sent for it.');
    }

    public function test_after_a_new_password_the_browser_that_knew_the_address_is_a_stranger_past_the_ceiling(): void
    {
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_PER_ADDRESS_PER_DAY, 2);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $address = $this->addressOf($person);
        $this->signInWithPassword($address);
        $this->browse('POST', '/signIn/signOut');
        $intruder = $this->cookie;
        foreach (range(1, 3) as $source) {
            $this->cookie = null;
            $this->browserAddress = self::randomAddress('2001:db8:70', (string) $source);
            $this->signInWithPassword($address, 'a wrong password tried');
        }
        $this->app->make(PasswordChanges::class)->change($person, 'the owners new password', null, Request::create('/signIn/newPassword', 'POST'));

        $this->cookie = $intruder;
        $this->browserAddress = self::randomAddress('2001:db8:71', '1');
        $this->assertSame('/signIn', $this->pathOf($this->signInWithPassword($address, 'the owners new password')), 'Past the ceiling its password is not checked any more.');
        $this->assertSame([], $this->openSessionsOf($person));
    }

    public function test_past_the_days_number_of_own_asks_a_newly_typed_sign_in_address_gets_no_message(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 100);
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 100);
        $this->settings->set(SignInPagesSettings::OWN_SIGN_IN_ADDRESS_ASKS_PER_DAY, 2);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $typed = [];
        $responses = [];
        foreach (range(1, 3) as $ask) {
            $typed[] = $address = 'typed-'.$ask.'-'.Str::lower(Str::random(8)).'@example.org';
            $responses[] = $this->pathOf($this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => self::PASSWORD, 'address' => $address]));
        }
        $this->workQueue();

        $this->assertCount(1, array_unique($responses), 'Every ask is answered the same.');
        $this->assertSame([1, 1, 0], array_map(fn (string $address): int => count($this->notifier->to(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $address)), $typed));
    }

    public function test_an_address_on_the_do_not_send_list_gets_a_strangers_link_once_a_day_and_its_own_browsers_every_time(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 100);
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 100);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $address = $this->addressOf($person);
        $this->signInWithPassword($address);
        $this->browse('POST', '/signIn/signOut');
        $own = $this->cookie;
        DB::transaction(fn (): bool => $this->app->make(SuppressionListService::class)->add($address, SuppressionReason::Complained, null));
        $responses = [];
        foreach (range(1, 3) as $source) {
            $this->cookie = null;
            $this->browserAddress = self::randomAddress('2001:db8:72', (string) $source);
            $responses[] = $this->browse('POST', '/signIn/link', ['address' => $address])->getStatusCode();
        }
        $this->workQueue();
        $fromStrangers = count($this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address));
        $this->cookie = $own;
        $this->browserAddress = self::randomAddress('2001:db8:73', '1');
        foreach (range(1, 2) as $asked) {
            $responses[] = $this->browse('POST', '/signIn/link', ['address' => $address])->getStatusCode();
        }
        $this->workQueue();

        $this->assertSame([303, 303, 303, 303, 303], $responses, 'The page answers the same.');
        $this->assertSame(1, $fromStrangers, 'Strangers bring it one link a day.');
        $this->assertCount(3, $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address), 'Its own browser is sent every one it asks.');
        $this->travel(1)->days();
        $this->travel(1)->seconds();
        $this->cookie = null;
        $this->browserAddress = self::randomAddress('2001:db8:72', '9');
        $this->browse('POST', '/signIn/link', ['address' => $address]);
        $this->workQueue();
        $this->assertCount(4, $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address), 'The next day a stranger\'s ask goes again.');
    }
}
