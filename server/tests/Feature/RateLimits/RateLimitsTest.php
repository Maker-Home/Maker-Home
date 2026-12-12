<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Api\SampleOperations;
use Tests\Support\StaticSettings;

/**
 * The limits, through the whole API layer and with no front at all (docs/design.md SEC-7, SEC-55,
 * SEC-63): each class counts its source, a person, a personal token, a key or an address, with an IPv6
 * address counted by its /64; the numbers are settings; over the limit the answer is `overLimit` with
 * the seconds to wait, and the hit is listed for admins.
 */
final class RateLimitsTest extends RateLimitsTestCase
{
    private StaticSettings $settings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->useStaticSettings();
        SampleOperations::register($this->app);
    }

    public function test_every_class_has_a_named_limiter_that_refuses_over_the_number_its_setting_gives(): void
    {
        foreach (RateLimitClass::cases() as $class) {
            $this->settings->set(RateLimitSettings::perSource($class), 1);
            $limiter = RateLimiter::limiter($class->value);
            $this->assertNotNull($limiter, "{$class->value} has a named limiter.");
            $request = Request::create('/api/v1/anything');
            (new AddressDetails($this->ownAddress()))->keepOn($request);
            Caller::nobody()->keepOn($request);

            $this->assertInstanceOf(Unlimited::class, $limiter($request), "{$class->value} lets the first call through.");
            if ($class->countsWhatIsMade()) {
                // The step counts nothing of such a class: its operation counts what it makes.
                $this->assertInstanceOf(Unlimited::class, $limiter($request), "{$class->value} counts no call itself.");

                continue;
            }
            $refused = $limiter($request);

            $this->assertInstanceOf(RefusalResponse::class, $refused, "{$class->value} refuses the second.");
            $this->assertSame(RefusalCode::OverLimit, $refused->refusal->code, $class->value);
            $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'), $class->value);
        }
    }

    public function test_a_public_caller_is_counted_by_address_and_refused_over_the_limit_with_the_time_to_wait(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 2);
        $address = $this->ownAddress();
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
        $refused = $this->callOperation('GET', '/api/v1/sampleStatus');

        $refused->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $wait = (int) $refused->headers->get('Retry-After');
        $this->assertGreaterThan(0, $wait);
        $this->assertLessThanOrEqual(60, $wait);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
    }

    public function test_the_limit_lifts_when_the_wait_is_over(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 1);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);

        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(429);
        $this->travel(61)->seconds();

        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
    }

    public function test_an_ipv6_caller_is_counted_by_its_64_so_a_new_address_in_it_does_not_reset_the_count(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 1);
        $prefix = $this->ownIpv6Prefix();

        $this->withServerVariables(['REMOTE_ADDR' => $prefix.'::1']);
        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
        $this->withServerVariables(['REMOTE_ADDR' => $prefix.':ffff:1:2:3']);
        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownIpv6Prefix().'::1']);
        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
    }

    public function test_a_signed_in_person_is_counted_as_the_person_wherever_they_call_from(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::Admin), 1);
        [$personId, $as] = $this->person();
        $this->permissions->grant($personId, Permission::SystemBlockedAddressView);
        $this->permissions->grant($personId, Permission::SystemSecurityEventView);
        [$otherId, $other] = $this->person();
        $this->permissions->grant($otherId, Permission::SystemBlockedAddressView);
        $this->permissions->grant($otherId, Permission::SystemSecurityEventView);

        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $as)->assertStatus(200);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $other)->assertStatus(200);
    }

    public function test_a_personal_token_is_a_source_of_its_own(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignedInMember), 1);
        [$personId] = $this->person();
        $first = $this->ids->next();
        $second = $this->ids->next();
        $this->callers->accept('first', new Caller(CredentialType::PersonalToken, $personId, $first, [TokenScope::Everything]));
        $this->callers->accept('second', new Caller(CredentialType::PersonalToken, $personId, $second, [TokenScope::Everything]));

        $sample = '/api/v1/samples/'.$this->ids->next()->value;
        $this->callOperation('GET', $sample, headers: ['Authorization' => 'Bearer first'])->assertStatus(403);
        $this->callOperation('GET', $sample, headers: ['Authorization' => 'Bearer first'])->assertStatus(429);
        $this->callOperation('GET', $sample, headers: ['Authorization' => 'Bearer second'])->assertStatus(403);
    }

    public function test_a_hit_is_counted_once_a_wait_and_listed_for_admins_until_the_wait_is_over(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 1);
        $address = $this->ownAddress();
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(429);
        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(429);

        $rows = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::OverLimit->value)->where('subject', $address)->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertNotNull($row);
        $this->assertSame(2, (int) $row->count);
        $this->assertSame('publicReading', $row->rate_limit_class);
        $this->assertSame('address', $row->counted_by);

        [$adminId, $admin] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemBlockedAddressView);
        $this->permissions->grant($adminId, Permission::SystemSecurityEventView);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $hits = $this->callOperation('GET', '/api/v1/rateLimitHits?rateLimitClass=publicReading&limit=200', headers: $admin)->assertStatus(200);
        $mine = array_values(array_filter((array) $hits->json('items'), static fn (mixed $hit): bool => is_array($hit) && $hit['subject'] === $address));
        $this->assertCount(1, $mine);
        $this->assertSame(['etag', 'rateLimitClass', 'countedBy', 'subject', 'limitedSince', 'waitSeconds'], array_keys($mine[0]));
        $this->assertSame('address', $mine[0]['countedBy']);
        $this->assertGreaterThan(0, $mine[0]['waitSeconds']);

        $this->travel(61)->seconds();
        $later = $this->callOperation('GET', '/api/v1/rateLimitHits?rateLimitClass=publicReading&limit=200', headers: $admin)->assertStatus(200);
        $this->assertSame([], array_values(array_filter((array) $later->json('items'), static fn (mixed $hit): bool => is_array($hit) && $hit['subject'] === $address)));
    }

    public function test_on_the_connectors_listener_each_address_the_front_vouches_for_is_counted_apart(): void
    {
        $this->settings->set(RateLimitSettings::FRONT_ADDRESS_HEADER, 'X-Test-Front');
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 1);
        [$one, $two] = [$this->ownAddress(), $this->ownAddress()];
        $this->withServerVariables(['REMOTE_ADDR' => 'unix:', 'MH_LISTENER' => 'connector', 'HTTP_X_FORWARDED_PROTO' => 'https']);

        $this->callOperation('GET', '/api/v1/sampleStatus', headers: ['X-Test-Front' => $one])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sampleStatus', headers: ['X-Test-Front' => $two])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sampleStatus', headers: ['X-Test-Front' => $one])->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_the_fronts_header_on_a_direct_connection_changes_nothing_about_the_count(): void
    {
        $this->settings->set(RateLimitSettings::FRONT_ADDRESS_HEADER, 'X-Test-Front');
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 1);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress(), 'MH_LISTENER' => 'direct']);

        $this->callOperation('GET', '/api/v1/sampleStatus', headers: ['X-Test-Front' => $this->ownAddress()])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sampleStatus', headers: ['X-Test-Front' => $this->ownAddress()])->assertStatus(429);
    }

    public function test_an_address_a_frontends_key_states_is_what_a_public_reading_is_counted_by(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 1);
        $keyId = $this->ids->next();
        $this->permissions->grant($keyId, Permission::SystemCallerAddressState);
        $this->callers->accept('frontendKey', new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId));
        [$one, $two] = [$this->ownAddress(), $this->ownAddress()];
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $as = static fn (string $address): array => ['Authorization' => 'Bearer frontendKey', 'MH-Caller-Address' => $address];

        $this->callOperation('GET', '/api/v1/sampleStatus', headers: $as($one))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sampleStatus', headers: $as($two))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sampleStatus', headers: $as($one))->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_a_blocked_address_in_the_fronts_header_on_the_connectors_listener_is_refused(): void
    {
        $this->settings->set(RateLimitSettings::FRONT_ADDRESS_HEADER, 'X-Test-Front');
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemBlockedAddressCreate);
        $this->permissions->grant($adminId, Permission::SystemBlockedAddressDelete);
        $blocked = $this->ownAddress();
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $blocked, 'reason' => 'Abuse.'], $as)->assertStatus(201);
        $this->withServerVariables(['REMOTE_ADDR' => 'unix:', 'MH_LISTENER' => 'connector', 'HTTP_X_FORWARDED_PROTO' => 'https']);

        $this->callOperation('GET', '/api/v1/sampleStatus', headers: ['X-Test-Front' => $blocked])->assertStatus(403)->assertJsonPath('error.code', 'addressBlocked');
        $this->callOperation('GET', '/api/v1/sampleStatus', headers: ['X-Test-Front' => $this->ownAddress()])->assertStatus(200);
    }

    public function test_a_key_alone_on_an_admin_operation_is_counted_as_the_key_wherever_it_calls_from(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::Admin), 1);
        $keyId = $this->ids->next();
        $this->permissions->grant($keyId, Permission::SystemBlockedAddressView);
        $this->permissions->grant($keyId, Permission::SystemSecurityEventView);
        $this->callers->accept('key', new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId));
        $otherId = $this->ids->next();
        $this->permissions->grant($otherId, Permission::SystemBlockedAddressView);
        $this->permissions->grant($otherId, Permission::SystemSecurityEventView);
        $this->callers->accept('otherKey', new Caller(CredentialType::IntegrationKey, integrationKeyId: $otherId));
        $address = $this->ownAddress();

        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: ['Authorization' => 'Bearer key'])->assertStatus(200);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: ['Authorization' => 'Bearer key'])->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: ['Authorization' => 'Bearer otherKey'])->assertStatus(200);
    }
}
