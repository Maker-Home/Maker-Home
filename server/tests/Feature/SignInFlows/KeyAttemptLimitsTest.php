<?php

declare(strict_types=1);

namespace Tests\Feature\SignInFlows;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\SignInPages\LinkType;
use App\Services\SignInPages\KeyAttemptLimits;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;
use App\Support\SignInPages\KeyAttemptSettings;
use App\Support\SignInPages\SignInOutcome;
use Illuminate\Support\Facades\DB;

/**
 * The numbers a frontend's key is held to whatever it states (docs/design.md SEC-28, SEC-63): password
 * checks a minute and links an hour for browsers not known to the address typed, refused past the
 * number with a security event of their own type against the key and an error line, while a browser
 * known to the address goes on; a call of the server's pages is never counted by a key.
 */
final class KeyAttemptLimitsTest extends SignInFlowsTestCase
{
    public function test_past_its_password_checks_a_key_is_refused_and_a_browser_known_to_the_address_goes_on(): void
    {
        $this->settings->set(KeyAttemptSettings::PASSWORD_CHECKS_PER_MINUTE, 1);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $address = $this->addressOf($person);
        $key = self::newKey();
        $request = $this->flowRequest($key);
        $this->flows()->byPassword($request, $address, self::PASSWORD, null);
        $this->finish($request);
        $known = $this->cookie;

        $this->cookie = null;
        $stranger = $this->flows()->byPassword($this->flowRequest($key), $address, self::PASSWORD, null);
        $this->cookie = $known;
        $again = $this->flows()->byPassword($this->flowRequest($key), $address, self::PASSWORD, null);

        $this->assertInstanceOf(RefusalResponse::class, $stranger);
        $this->assertSame(RefusalCode::OverLimit, $stranger->refusal->code);
        $this->assertGreaterThan(0, (int) $stranger->headers->get('Retry-After'));
        $this->assertInstanceOf(SignInOutcome::class, $again, 'A browser known to the address is not held by the key\'s number.');
        $this->assertSame(FrontendSignInState::SignedIn, $again->state);
        $this->assertSame(1, $this->eventsAbout(SecurityEventType::KeyPasswordChecksOverLimit, $key->value));
        $this->assertCount(1, $this->log->messages('error'));
    }

    public function test_past_its_link_requests_a_key_from_elsewhere_is_refused_but_for_each_address_last_way(): void
    {
        $this->settings->set(KeyAttemptSettings::LINK_REQUESTS_PER_HOUR, 1);
        $key = self::newKey();
        $first = 'someone-'.bin2hex(random_bytes(4)).'@example.org';
        $second = 'someone-else-'.bin2hex(random_bytes(4)).'@example.org';

        $this->assertTrue($this->flows()->askLink($this->flowRequest($key), $first, LinkType::SignIn, null, null));
        $this->cookie = null;
        $lastWay = $this->flows()->askLink($this->flowRequest($key), $second, LinkType::Reset, null, null);
        $refused = $this->flows()->askLink($this->flowRequest($key), $second, LinkType::Reset, null, null);
        $other = $this->flows()->askLink($this->flowRequest(self::newKey()), $first, LinkType::Reset, null, null);

        $this->assertTrue($lastWay, 'The address\'s one link an interval goes past the key\'s number.');
        $this->assertInstanceOf(RefusalResponse::class, $refused);
        $this->assertSame(RefusalCode::OverLimit, $refused->refusal->code);
        $this->assertTrue($other, 'Another key has a number of its own.');
        $this->assertSame(3, $this->waitingJobs());
        $this->assertSame(2, $this->eventsAbout(SecurityEventType::KeyLinkRequestsOverLimit, $key->value));
    }

    public function test_past_its_number_a_key_writes_one_error_line_a_window_and_warnings_after(): void
    {
        $this->settings->set(KeyAttemptSettings::PASSWORD_CHECKS_PER_MINUTE, 1);
        $key = self::newKey();
        $address = 'nobody-'.bin2hex(random_bytes(4)).'@example.org';

        foreach (range(1, 4) as $try) {
            $this->cookie = null;
            $this->flows()->byPassword($this->flowRequest($key), $address, self::PASSWORD, null);
        }
        $this->travel(61)->seconds();
        foreach (range(1, 2) as $try) {
            $this->cookie = null;
            $this->flows()->byPassword($this->flowRequest($key), $address, self::PASSWORD, null);
        }

        $words = 'A frontend\'s key is past its number of password checks for browsers not known to the address';
        $this->assertSame([$words, $words], array_values(array_filter($this->log->messages('error'), static fn (string $line): bool => $line === $words)), 'One error line in each window.');
        $this->assertSame([$words, $words], array_values(array_filter($this->log->messages('warning'), static fn (string $line): bool => $line === $words)));
        $this->assertSame(4, $this->eventsAbout(SecurityEventType::KeyPasswordChecksOverLimit, $key->value), 'The event counts every call past the number.');
    }

    public function test_a_call_of_the_server_pages_is_never_counted_by_a_key(): void
    {
        $this->settings->set(KeyAttemptSettings::PASSWORD_CHECKS_PER_MINUTE, 1);
        $this->settings->set(KeyAttemptSettings::LINK_REQUESTS_PER_HOUR, 1);
        $limits = $this->app->make(KeyAttemptLimits::class);

        foreach ([1, 2, 3] as $try) {
            $this->cookie = null;
            $request = $this->flowRequest();
            $this->assertNull($limits->keyOf($request));
            $this->assertNull($limits->passwordCheck($request), "Try {$try}");
            $this->assertNull($limits->linkRequest($request), "Try {$try}");
            $refused = $this->flows()->byPassword($request, 'nobody-'.bin2hex(random_bytes(4)).'@example.org', self::PASSWORD, null);
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::SignInRefused, $refused->code);
        }
        $this->assertSame([], $this->log->messages('error'));
    }

    /**
     * The count of the security events of a type against a key.
     *
     * @param  SecurityEventType  $type  The type.
     * @param  string  $keyId  The key's public id.
     */
    private function eventsAbout(SecurityEventType $type, string $keyId): int
    {
        return (int) DB::table('security_events')->where('type', $type->value)->where('subject', $keyId)->sum('count');
    }
}
