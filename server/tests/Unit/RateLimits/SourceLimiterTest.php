<?php

declare(strict_types=1);

namespace Tests\Unit\RateLimits;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\SettingDeclarations;
use Illuminate\Http\Request;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * What a call is counted against (docs/design.md SEC-7, API-18): its source as its class counts it, and
 * its target where the class counts one and the call names one, each with its number from the settings.
 */
final class SourceLimiterTest extends TestCase
{
    private StaticSettings $settings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
    }

    public function test_a_call_with_no_credential_is_counted_by_its_address_an_ipv6_one_by_its_64(): void
    {
        $this->assertSame([[CountedBy::Address, '203.0.113.9', 120]], $this->countsFor(RateLimitClass::PublicReading, Caller::nobody(), '203.0.113.9'));
        $this->assertSame([[CountedBy::Address, '2001:db8:1:2::/64', 120]], $this->countsFor(RateLimitClass::PublicReading, Caller::nobody(), '2001:db8:1:2::77'));
    }

    public function test_a_person_is_counted_as_the_person_and_a_personal_token_as_itself(): void
    {
        [$person, $session] = [$this->id(1), $this->id(2)];
        $token = new Caller(CredentialType::Token, $person, $session, [TokenScope::Everything]);
        $personal = new Caller(CredentialType::PersonalToken, $person, $session, [TokenScope::PersonalToken]);

        $this->assertSame([[CountedBy::Person, $person->value, 120]], $this->countsFor(RateLimitClass::SignedInMember, $token));
        $this->assertSame([[CountedBy::Token, $session->value, 120]], $this->countsFor(RateLimitClass::SignedInMember, $personal));
        $this->assertSame([[CountedBy::Person, $person->value, 300]], $this->countsFor(RateLimitClass::Admin, $personal));
        $this->assertSame([[CountedBy::Address, '203.0.113.9', 120]], $this->countsFor(RateLimitClass::PublicReading, $token, '203.0.113.9'));
    }

    public function test_a_key_alone_is_counted_as_the_key_and_a_key_beside_a_token_as_the_person(): void
    {
        $key = $this->id(3);
        $person = $this->id(4);

        $this->assertSame([[CountedBy::Key, $key->value, 600]], $this->countsFor(RateLimitClass::Integration, new Caller(CredentialType::IntegrationKey, integrationKeyId: $key)));
        $this->assertSame([[CountedBy::Person, $person->value, 300]], $this->countsFor(RateLimitClass::Admin, new Caller(CredentialType::Token, $person, $this->id(5), [TokenScope::Everything], $key)));
    }

    public function test_a_named_target_is_counted_too_where_the_class_counts_targets_with_its_own_number(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 3);
        $target = new RateLimitTarget('signInAddress:someone@example.org');

        $this->assertSame(
            [[CountedBy::Address, '203.0.113.9', 10], [CountedBy::Target, 'signInAddress:someone@example.org', 3]],
            $this->countsFor(RateLimitClass::SignIn, Caller::nobody(), '203.0.113.9', $target),
        );
    }

    public function test_a_target_named_on_a_call_of_a_class_that_counts_none_is_a_fault_and_never_passed_over(): void
    {
        $this->expectException(\LogicException::class);
        $this->countsFor(RateLimitClass::PublicReading, Caller::nobody(), '203.0.113.9', new RateLimitTarget('signInAddress:someone@example.org'));
    }

    public function test_a_call_that_is_not_an_operation_has_no_caller_and_is_counted_by_address(): void
    {
        $request = Request::create('/signIn');
        (new AddressFacts('203.0.113.9'))->keepOn($request);

        $this->assertSame([[CountedBy::Address, '203.0.113.9', 10]], $this->app->make(SourceLimiter::class)->countsFor(RateLimitClass::SignIn, $request));
    }

    /**
     * What one call is counted against.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  Caller  $caller  The caller.
     * @param  string  $address  The caller's address.
     * @param  ?RateLimitTarget  $target  The call's target, if named.
     * @return list<array{0: CountedBy, 1: string, 2: int, 3?: string}>
     */
    private function countsFor(RateLimitClass $class, Caller $caller, string $address = '198.51.100.7', ?RateLimitTarget $target = null): array
    {
        $request = Request::create('/api/v1/anything');
        (new AddressFacts($address))->keepOn($request);
        $caller->keepOn($request);
        $target?->keepOn($request);

        return $this->app->make(SourceLimiter::class)->countsFor($class, $request);
    }

    /**
     * A fixed id.
     *
     * @param  int<1, 255>  $seed  Which one.
     */
    private function id(int $seed): PublicId
    {
        return PublicId::fromBits(str_repeat(chr($seed), 16));
    }
}
