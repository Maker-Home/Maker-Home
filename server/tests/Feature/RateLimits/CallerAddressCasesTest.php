<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\Authorizer;
use App\Contracts\CallerAddress;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\PublicIdGenerator;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ApiTestCase;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * The caller-address function against every case of `api/callerAddressCases.json` (docs/design.md
 * SEC-54), the two SEC-54 names among them: the front's header on a connection that is not the
 * connector's, and an address stated by a key that lacks the permission. No front is involved: a case
 * is a request as it reaches the server.
 */
final class CallerAddressCasesTest extends TestCase
{
    /**
     * Every case, by its name.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $cases = [];
        foreach (self::file()['cases'] as $case) {
            $cases[(string) $case['name']] = [$case];
        }

        return $cases;
    }

    /**
     * @param  array<string, mixed>  $case  One case.
     */
    #[DataProvider('cases')]
    public function test_each_case_gives_the_facts_it_expects(array $case): void
    {
        $permissions = new RateLimitsPermissions;
        $this->swap(Authorizer::class, $permissions);
        $this->swap(SettingsReader::class, $this->settings([RateLimitSettings::FRONT_ADDRESS_HEADER => self::file()['frontAddressHeader']]));
        $addresses = $this->app->make(CallerAddress::class);
        $this->assertInstanceOf(TrustedCallerAddress::class, $addresses);

        $server = ['REMOTE_ADDR' => (string) $case['connectionAddress'], 'MH_LISTENER' => (string) $case['listener']];
        /** @var array<string, string> $headers */
        $headers = $case['headers'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $request = Request::create('/api/v1/anything', 'GET', [], [], [], $server);

        $details = $addresses->getConnectionAddress($request);
        if ($details instanceof AddressDetails) {
            $details = $addresses->getCallerAddress($request, $details, $this->caller((string) $case['caller'], $permissions));
        }

        /** @var array<string, ?string> $expect */
        $expect = $case['expect'];
        if (isset($expect['refused'])) {
            $this->assertInstanceOf(Refusal::class, $details);
            $this->assertSame($expect['refused'], $details->codeText());

            return;
        }
        $this->assertInstanceOf(AddressDetails::class, $details);
        $this->assertSame([
            'connectionAddress' => $expect['connectionAddress'],
            'statedAddress' => $expect['statedAddress'],
            'vouchedBy' => $expect['vouchedBy'],
            'callerAddress' => $expect['callerAddress'],
        ], ApiTestCase::withoutTags([
            'connectionAddress' => $details->connectionAddress,
            'statedAddress' => $details->statedAddress,
            'vouchedBy' => $details->vouchedBy->value,
            'callerAddress' => $details->callerAddress(),
        ]));
        $this->assertSame($expect['vouchedBy'] === 'frontendKey', $details->vouchingIntegrationKeyId !== null, 'The key that vouched is named, and only then.');
    }

    public function test_until_the_front_header_is_set_nothing_a_request_carries_is_believed(): void
    {
        $this->assertSame('', $this->app->make(SettingsReader::class)->text(RateLimitSettings::FRONT_ADDRESS_HEADER));
        $this->swap(Authorizer::class, new RateLimitsPermissions);
        $this->swap(SettingsReader::class, $this->settings([]));
        $header = 'HTTP_'.strtoupper(str_replace('-', '_', self::file()['frontAddressHeader']));
        $request = Request::create('/api/v1/anything', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.7', 'MH_LISTENER' => 'connector', $header => '203.0.113.9']);

        $details = $this->app->make(CallerAddress::class)->getConnectionAddress($request);

        $this->assertInstanceOf(AddressDetails::class, $details);
        $this->assertNull($details->statedAddress);
        $this->assertSame('198.51.100.7', $details->callerAddress());
    }

    public function test_the_cases_hold_the_two_that_sec_54_names(): void
    {
        $names = array_keys(self::cases());

        $this->assertContains("The front's header on a connection that is not the connector's is ignored", $names);
        $this->assertContains('An address stated by a key that lacks the permission is ignored', $names);
    }

    /**
     * Every setting at its default, with some given.
     *
     * @param  array<string, string|int|bool>  $given  The settings given.
     */
    private function settings(array $given): StaticSettings
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }

        return new StaticSettings([...$values, ...$given]);
    }

    /**
     * The caller a case names, with the key's permission given or not.
     *
     * @param  string  $type  The case's caller.
     * @param  RateLimitsPermissions  $permissions  The permission fake.
     *
     * @throws \UnexpectedValueException For a caller the file does not define.
     */
    private function caller(string $type, RateLimitsPermissions $permissions): Caller
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $keyId = $ids->next();
        if ($type === 'keyWithPermission' || $type === 'personTokenAndKeyWithPermission') {
            $permissions->grant($keyId, Permission::SystemCallerAddressState);
        }

        return match ($type) {
            'nobody' => Caller::nobody(),
            'personToken' => new Caller(CredentialType::Token, $ids->next(), $ids->next(), [TokenScope::Everything]),
            'keyWithoutPermission', 'keyWithPermission' => new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId),
            'personTokenAndKeyWithPermission' => new Caller(CredentialType::Token, $ids->next(), $ids->next(), [TokenScope::Everything], $keyId),
            default => throw new \UnexpectedValueException("The cases name a caller {$type} the test does not know."),
        };
    }

    /**
     * The cases file.
     *
     * @return array{frontAddressHeader: string, cases: list<array<string, mixed>>}
     */
    private static function file(): array
    {
        /** @var array{frontAddressHeader: string, cases: list<array<string, mixed>>} */
        return json_decode((string) file_get_contents(dirname(__DIR__, 4).'/api/callerAddressCases.json'), true, 512, JSON_THROW_ON_ERROR);
    }
}
