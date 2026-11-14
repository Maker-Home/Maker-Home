<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\SignIn\RequireS256Challenge;
use App\Services\Contract\ContractGenerator;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\SignInPages;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The addresses the contract sends a client to are the server's own (docs/design.md API-13, API-14):
 * each address of `x-signInPages` and of the person's token's flow is a route the server registers, and
 * the scopes the flow names are those the authorization address grants, which the address and the
 * generator read from one method of the catalogue.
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

    public function test_each_page_gives_its_address_and_where_it_returns_as_a_value_and_its_words_apart(): void
    {
        foreach (SignInPages::PAGES as $name => $page) {
            $this->assertMatchesRegularExpression('#^(/\S*|[A-Za-z_][A-Za-z0-9_]*)$#', $page['address'], "{$name}'s address is a path or a field's name.");
            if (isset($page['returnsTo'])) {
                $this->assertMatchesRegularExpression('/^[A-Za-z_][A-Za-z0-9_]*$/', $page['returnsTo'], "{$name} returns to a parameter, by its name.");
            }
        }
    }

    public function test_the_flow_names_the_catalogues_scopes(): void
    {
        $contract = $this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame);
        $this->assertIsArray($contract['components']);
        $scopes = $contract['components']['securitySchemes']['personToken']['flows']['authorizationCode']['scopes'];
        $this->assertIsArray($scopes);

        $this->assertSame([TokenScope::Everything->value], array_keys($scopes), 'The flow names only what the authorization address grants.');
        $this->assertIsArray($contract['x-catalogues']);
        $this->assertSame($contract['x-catalogues']['scopes'][TokenScope::Everything->value]['meaning'], $scopes[TokenScope::Everything->value], 'The flow says what the catalogue says the scope means.');
    }

    public function test_the_authorization_address_grants_exactly_the_scopes_the_flow_names(): void
    {
        $granted = [];
        foreach (TokenScope::cases() as $scope) {
            $query = ['code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256', 'scope' => $scope->value];
            $answer = (new RequireS256Challenge)->handle(Request::create('/oauth/authorize', 'GET', $query), static fn (Request $request): Response => new Response('', 204));
            if ($answer->getStatusCode() === 204) {
                $granted[] = $scope;
            }
        }

        $this->assertSame([TokenScope::Everything], $granted);
        $this->assertSame($granted, array_values(array_filter(TokenScope::cases(), static fn (TokenScope $scope): bool => $scope->grantedAtAuthorizationAddress())));
    }
}
