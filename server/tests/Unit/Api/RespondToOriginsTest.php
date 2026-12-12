<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RespondToOrigins;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractFrame;
use App\Support\Permissions\RoutePermission;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\DeclarationSamples\FrontendDeclared\SignInWithSample;

/**
 * The origin rule on an operation that only a first-party frontend may call (docs/design.md SEC-49,
 * API-13): never answered as readable by any origin, whatever its permission, where a public operation
 * that is not first-party is.
 */
final class RespondToOriginsTest extends TestCase
{
    public function test_a_public_operation_is_readable_by_any_origin_and_a_first_party_one_by_none(): void
    {
        $public = [CheckPermission::public(), RateLimit::using(RateLimitClass::SignIn), CheckReauthentication::using(Reauthentication::None), CheckScope::none()];

        $this->assertSame('*', $this->respond($public)->headers->get(RespondToOrigins::HEADER));
        $this->assertNull($this->respond([...$public, OperationDeclarations::FIRST_PARTY_ONLY])->headers->get(RespondToOrigins::HEADER));
        $this->assertNull($this->respond([...$public, OperationDeclarations::FIRST_PARTY_ONLY], alreadySaid: '*')->headers->get(RespondToOrigins::HEADER), 'Whatever the code behind it said.');
    }

    public function test_a_first_party_operation_beside_the_persons_token_is_readable_by_no_origin(): void
    {
        $signedIn = [CheckPermission::allPermissions(), RateLimit::using(RateLimitClass::SignIn), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything), OperationDeclarations::FIRST_PARTY_ONLY];

        $this->assertNull($this->respond($signedIn, alreadySaid: '*')->headers->get(RespondToOrigins::HEADER));
    }

    /**
     * The answer the origin rule gives for an operation with these declarations.
     *
     * @param  list<string>  $middleware  The operation's declarations.
     * @param  ?string  $alreadySaid  Who may read it, as the rest of the layer answered; null for nothing.
     */
    private function respond(array $middleware, ?string $alreadySaid = null): Response
    {
        $route = new Route(['POST'], 'api/v1/sampleSignIns', ['uses' => SignInWithSample::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, ...$middleware]]);
        $request = Request::create('/api/v1/sampleSignIns', 'POST', server: ['HTTP_ORIGIN' => 'https://another-site.example.org']);
        $request->setRouteResolver(static fn (): Route => $route);

        return (new RespondToOrigins(new OperationDeclarations(new RoutePermission(new ContractFrame))))->handle($request, static function () use ($alreadySaid): Response {
            $response = new Response;
            if ($alreadySaid !== null) {
                $response->headers->set(RespondToOrigins::HEADER, $alreadySaid);
            }

            return $response;
        });
    }
}
