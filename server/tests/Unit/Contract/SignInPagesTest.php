<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\TokenScope;
use App\Services\Contract\ContractGenerator;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\SignInPages;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Tests\TestCase;

/**
 * The addresses the contract sends a client to are the server's own (docs/design.md API-13, API-14):
 * each address of `x-signInPages` and of the person's token's flow is a route the server registers, and
 * the scopes the flow names are the catalogue's.
 */
final class SignInPagesTest extends TestCase
{
    public function test_every_address_the_contract_names_is_a_registered_route(): void
    {
        $flow = ContractFrame::SECURITY_SCHEMES['personToken']['flows']['authorizationCode'];
        $addresses = [$flow['authorizationUrl'], $flow['tokenUrl'], $flow['refreshUrl']];
        foreach (SignInPages::PAGES as $page) {
            if (str_starts_with($page['address'], '/')) {
                $addresses[] = $page['address'];
            }
        }
        $registered = array_map(static fn (Route $route): string => '/'.$route->uri(), $this->app->make(Router::class)->getRoutes()->getRoutes());

        $this->assertCount(7, $addresses);
        foreach ($addresses as $address) {
            $this->assertContains($address, $registered, "{$address} is a route the server registers.");
        }
    }

    public function test_the_flow_names_the_catalogues_scopes(): void
    {
        $contract = $this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame);
        $this->assertIsArray($contract['components']);
        $scopes = $contract['components']['securitySchemes']['personToken']['flows']['authorizationCode']['scopes'];
        $this->assertIsArray($scopes);

        $this->assertSame(array_map(static fn (TokenScope $scope): string => $scope->value, TokenScope::cases()), array_keys($scopes));
        $this->assertIsArray($contract['x-catalogues']);
        foreach ($contract['x-catalogues']['scopes'] as $scope => $entry) {
            $this->assertSame($entry['meaning'], $scopes[$scope], "The flow says what the catalogue says {$scope} means.");
        }
    }
}
