<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Enums\Catalogue\RateLimitClass;
use App\Services\RateLimits\SourceLimiter;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SecondFactorPages\SecondFactorPagesTestCase;

/**
 * The failure limit on the sign-in pages, with the clock stopped (docs/design.md SEC-7, SEC-20, SEC-63):
 * a counted page that sends a form back with what was wrong, a wrong password, a wrong one-time or
 * recovery code, or a form with faults, is one failure of the sign-in class against the browser's
 * address, and past the class's number every counted page from that address is answered over the limit
 * with the time to the minute's end, drawn as a page, while another address is answered as ever. Drawing
 * a page counts nothing, the pages' own step of the public reading class reads no mark, and the wait
 * after too many wrong passwords for one account is what it was. Nothing typed is kept or shown.
 */
final class PageFailuresTest extends SecondFactorPagesTestCase
{
    /** The wrong password the tests type. */
    private const string WRONG = 'a wrong password typed here';

    /** @var array<string, int> The highest id of the security events and of the stored log when the test began, by table. */
    private array $before = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['security_events', 'log_entries'] as $table) {
            $this->before[$table] = (int) DB::table($table)->max('id');
        }
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 100);
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 1000);
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 5);
        $this->travelTo(now()->addMinute()->startOfMinute());
        $this->freezeTime();
    }

    public function test_five_wrong_passwords_from_one_address_hold_it_with_the_time_to_wait_drawn_as_a_page_and_another_address_signs_in(): void
    {
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 10);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $pages = [];
        foreach (range(1, 5) as $guess) {
            $this->cookie = null;
            $wrong = $this->signInWithPassword($this->addressOf($person), self::WRONG);
            $this->assertSame('/signIn', $this->pathOf($wrong), 'A wrong password is sent back to the form.');
            $pages[] = (string) $wrong->getContent();
        }
        $this->assertSame(5, $this->failures(RateLimitClass::SignIn, $this->browserAddress));
        $this->assertSame(0, $this->failures(RateLimitClass::PublicReading, $this->browserAddress), 'The pages\' own step of the public reading class reads no mark.');
        $this->travel(15)->seconds();

        $this->cookie = null;
        $held = $this->signInWithPassword($this->addressOf($person));

        $held->assertStatus(429)->assertSee('Too many attempts from here.');
        $this->assertStringStartsWith('text/html', (string) $held->headers->get('Content-Type'));
        $this->assertSame('45', $held->headers->get('Retry-After'), 'The seconds to the end of the minute of the failures.');
        $this->assertSame([], $this->openSessionsOf($person), 'The right password from the held address signs nobody in.');
        $this->assertSame(5, $this->failures(RateLimitClass::SignIn, $this->browserAddress), 'A held page counts no failure.');

        $this->cookie = null;
        $this->browserAddress = self::randomAddress('2001:db8:21', '7');
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($person))), 'Another address signs in.');
        $this->assertNotTyped([self::WRONG, self::PASSWORD], [...$pages, (string) $held->getContent()]);
    }

    public function test_a_wrong_one_time_code_and_a_wrong_recovery_code_are_each_one_failure_and_past_the_number_the_right_code_is_held(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 2);
        $made = $this->withAuthenticator();
        $this->assertSame('/signIn/secondFactor', $this->pathOf($this->signInWithPassword($this->addressOf($made['person']))));
        $this->assertSame(0, $this->failures(RateLimitClass::SignIn, $this->browserAddress), 'A right password is no failure.');
        $wrongCode = $this->wrongCode($made['secret']);

        $this->assertSame('/signIn/secondFactor', $this->pathOf($this->browse('POST', '/signIn/secondFactor/code', ['code' => $wrongCode])));
        $this->assertSame(1, $this->failures(RateLimitClass::SignIn, $this->browserAddress), 'A wrong one-time code is one failure.');
        $this->assertSame('/signIn/secondFactor', $this->pathOf($this->browse('POST', '/signIn/secondFactor/recoveryCode', ['code' => 'wrong-recovery-code'])));
        $this->assertSame(2, $this->failures(RateLimitClass::SignIn, $this->browserAddress), 'A wrong recovery code is one failure.');
        $held = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($made['secret'])]);

        $held->assertStatus(429)->assertSee('Too many attempts from here.');
        $this->assertSame([], $this->sessionsOf($made['person']), 'The right code from the held address signs nobody in.');
        $this->assertNotTyped([$wrongCode, 'wrong-recovery-code', ...$made['recoveryCodes']], [(string) $held->getContent()]);
    }

    public function test_a_form_sent_back_for_its_faults_is_one_failure_and_drawing_a_page_is_none(): void
    {
        foreach (['/signIn', '/signIn/reset', '/signIn', '/signIn/security'] as $page) {
            $this->browse('GET', $page);
        }
        $this->assertSame(0, $this->failures(RateLimitClass::SignIn, $this->browserAddress), 'Drawing a page counts nothing.');

        $this->browse('POST', '/signIn/password', ['address' => 'someone@example.org'])->assertRedirect()->assertSessionHasErrors('password');
        $this->assertSame(1, $this->failures(RateLimitClass::SignIn, $this->browserAddress), 'A form sent back for its faults is one failure.');
        $this->browse('POST', '/signIn/password', ['address' => 'someone@example.org', 'password' => self::WRONG, 'extra' => 'not declared'])->assertRedirect();

        $this->assertSame(2, $this->failures(RateLimitClass::SignIn, $this->browserAddress), 'A field the form does not declare is a fault too.');
        $this->assertSame(0, $this->failures(RateLimitClass::PublicReading, $this->browserAddress));
    }

    public function test_the_wait_after_too_many_wrong_passwords_for_one_account_is_what_it_was(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 20);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 2);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORD_LONGEST_WAIT_SECONDS, 30);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        foreach (range(1, 3) as $guess) {
            $this->cookie = null;
            $this->signInWithPassword($this->addressOf($person), self::WRONG)->assertStatus(303);
        }

        $this->cookie = null;
        $held = $this->signInWithPassword($this->addressOf($person));

        $this->assertSame('/signIn', $this->pathOf($held), 'The right password is held by the account\'s wait, well under the failure number.');
        $this->follow($held)->assertSee('too many wrong passwords for this address. Wait 2 seconds');
        $this->travel(2)->seconds();
        $this->cookie = null;
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($person))), 'Once the wait ends the right password signs in.');
    }

    /**
     * How many failures of a class the limiter holds against an address in this minute, read by the key
     * the limiter keeps them under.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $address  The address, an IPv6 one counted by its /64.
     */
    private function failures(RateLimitClass $class, string $address): int
    {
        $key = 'rateLimit:'.$class->value.'Failures:address:'.hash('sha256', SourceLimiter::countedAs($address)).':'.intdiv(now()->getTimestamp(), 60);

        return (int) $this->app->make(CacheFactory::class)->store(is_string($store = config('cache.limiter')) ? $store : null)->get($key, 0);
    }

    /**
     * Fail if anything typed is in a log line, a security event, the stored log or a page, with a message
     * that does not repeat it. Only the rows this test stored are searched, and a value is looked for as a
     * whole word, not inside a longer run of letters and digits: a six-digit code turns up by chance among
     * the ids and times of other rows.
     *
     * @param  list<string>  $typed  What was typed.
     * @param  list<string>  $pages  Bodies of pages.
     */
    private function assertNotTyped(array $typed, array $pages): void
    {
        $everything = ['a log line or a page' => [(string) json_encode($this->log->entries()), ...$pages]];
        foreach (['a security event' => 'security_events', 'the stored log' => 'log_entries'] as $where => $table) {
            $everything[$where] = [(string) json_encode(DB::table($table)->where('id', '>', $this->before[$table])->get())];
        }
        foreach ($typed as $index => $value) {
            $word = '/(?<![A-Za-z0-9])'.preg_quote($value, '/').'(?![A-Za-z0-9])/';
            foreach ($everything as $where => $texts) {
                foreach ($texts as $text) {
                    $this->assertSame(0, preg_match($word, $text), "Typed value {$index} is in {$where}.");
                }
            }
        }
    }
}
