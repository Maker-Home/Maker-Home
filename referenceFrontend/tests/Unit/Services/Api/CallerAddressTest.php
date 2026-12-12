<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Api;

use App\Services\Api\CallerAddress;
use App\Support\Api\AddressDetails;
use App\Support\Api\MalformedAddress;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The frontend's caller-address function against `api/callerAddressCases.json` (docs/design.md
 * SEC-54), the cases the server's own function passes. A frontend has no key of its own to judge, so
 * it runs the cases whose caller is nobody: the address it works out is the caller's address the case
 * expects, and a case the server refuses is one the frontend refuses too.
 */
final class CallerAddressTest extends TestCase
{
    /**
     * Every case whose caller is nobody, by its name.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $cases = [];
        foreach (self::file()['cases'] as $case) {
            if ($case['caller'] === 'nobody') {
                $cases[(string) $case['name']] = [$case];
            }
        }

        return $cases;
    }

    /**
     * @param  array<string, mixed>  $case  One case.
     */
    #[DataProvider('cases')]
    public function test_each_case_gives_the_address_it_expects(array $case): void
    {
        $server = ['REMOTE_ADDR' => (string) $case['connectionAddress'], 'MH_LISTENER' => (string) $case['listener']];
        /** @var array<string, string> $headers */
        $headers = $case['headers'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $details = (new CallerAddress(self::file()['frontAddressHeader']))->of(Request::create('/', 'GET', [], [], [], $server));

        /** @var array<string, ?string> $expect */
        $expect = $case['expect'];
        if (isset($expect['refused'])) {
            $this->assertInstanceOf(MalformedAddress::class, $details);
            $this->assertSame($expect['refused'], MalformedAddress::CODE);

            return;
        }
        $this->assertInstanceOf(AddressDetails::class, $details);
        $this->assertSame(
            [$expect['connectionAddress'], $expect['statedAddress'], $expect['vouchedBy'], $expect['callerAddress']],
            [$details->connectionAddress, $details->statedAddress, $details->vouchedBy->value, $details->callerAddress()],
        );
    }

    public function test_the_cases_hold_the_one_that_sec_54_names_for_a_front(): void
    {
        $this->assertArrayHasKey("The front's header on a connection that is not the connector's is ignored", self::cases());
    }

    public function test_with_no_front_header_named_nothing_a_request_carries_is_believed(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.7', 'MH_LISTENER' => 'connector', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9']);

        $details = (new CallerAddress(''))->of($request);

        $this->assertInstanceOf(AddressDetails::class, $details);
        $this->assertSame('198.51.100.7', $details->callerAddress());
    }

    public function test_a_connection_that_gave_no_address_is_unknown(): void
    {
        $request = Request::create('/');
        $request->server->remove('REMOTE_ADDR');

        $details = (new CallerAddress(''))->of($request);

        $this->assertInstanceOf(AddressDetails::class, $details);
        $this->assertSame('unknown', $details->connectionAddress);
        $this->assertNull($details->addressToState());
    }

    /**
     * The cases file.
     *
     * @return array{frontAddressHeader: string, cases: list<array<string, mixed>>}
     */
    private static function file(): array
    {
        /** @var array{frontAddressHeader: string, cases: list<array<string, mixed>>} */
        return json_decode((string) file_get_contents(dirname(__DIR__, 5).'/api/callerAddressCases.json'), true, 512, JSON_THROW_ON_ERROR);
    }
}
