<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Support\Api\OperationDeclarations;
use Illuminate\Routing\Route;
use Tests\Support\Api\RouteWalk;
use Tests\TestCase;

/**
 * Every operation of the server declares itself whole and as the designed contract has it, and every
 * route on the server is one this plan accounts for (docs/design.md SEC-1, SEC-7, API-10).
 *
 * The census accounts for: the operations of the designed contract, under `/api/v1`; Passport's two
 * addresses, `GET /oauth/authorize` and `POST /oauth/token`; and the sign-in pages under `/signIn`, each
 * named.
 */
final class RouteWalkTest extends TestCase
{
    /** The sign-in pages, each by its method and path (routes/signIn/pages.php and secondFactor.php). */
    private const array SIGN_IN_PAGES = [
        'GET signIn',
        'POST signIn/password',
        'POST signIn/link',
        'GET signIn/linkSent',
        'GET signIn/reset',
        'POST signIn/reset',
        'GET signIn/links/{secret}',
        'GET signIn/linkNotWorking',
        'GET signIn/emailedLink',
        'POST signIn/emailedLink',
        'GET signIn/newPassword',
        'POST signIn/newPassword',
        'GET signIn/confirmAddress',
        'POST signIn/confirmAddress',
        'GET signIn/addressConfirmed',
        'GET signIn/confirmMessageAddress',
        'POST signIn/confirmMessageAddress',
        'GET signIn/messageAddressConfirmed',
        'GET signIn/freshProof/{proofId}',
        'POST signIn/freshProof/{proofId}/password',
        'POST signIn/freshProof/{proofId}/link',
        'GET signIn/freshProofLink',
        'POST signIn/freshProofLink',
        'GET signIn/security',
        'POST signIn/security/password',
        'POST signIn/security/signInAddress',
        'POST signIn/security/link',
        'GET signIn/securityLink',
        'POST signIn/securityLink',
        'GET signIn/undoAddress',
        'POST signIn/undoAddress',
        'GET signIn/addressUndone',
        'GET signIn/signOut',
        'POST signIn/signOut',
        // Every other address under /signIn, by any method, answered not found by the pages' own page.
        'GET signIn/{rest?}',
        // The second factor's pages (routes/signIn/secondFactor.php).
        'GET signIn/secondFactor',
        'POST signIn/secondFactor/code',
        'POST signIn/secondFactor/recoveryCode',
        'POST signIn/secondFactor/passkey',
        'GET signIn/secondFactor/proof/{proofId}',
        'POST signIn/secondFactor/proof/{proofId}/code',
        'POST signIn/secondFactor/proof/{proofId}/recoveryCode',
        'POST signIn/secondFactor/proof/{proofId}/passkey',
        'GET signIn/secondFactor/change',
        'POST signIn/secondFactor/change/code',
        'POST signIn/secondFactor/change/recoveryCode',
        'POST signIn/secondFactor/change/passkey',
        'GET signIn/secondFactor/link',
        'POST signIn/secondFactor/link/code',
        'POST signIn/secondFactor/link/recoveryCode',
        'POST signIn/secondFactor/link/passkey',
        'GET signIn/secondFactor/again',
        'POST signIn/secondFactor/again/code',
        'POST signIn/secondFactor/again/recoveryCode',
        'POST signIn/secondFactor/again/passkey',
        'POST signIn/secondFactor/again/password',
        'POST signIn/secondFactor/startAgain',
        'GET signIn/security/secondFactor',
        'POST signIn/security/secondFactor/authenticator',
        'GET signIn/security/secondFactor/authenticator',
        'POST signIn/security/secondFactor/authenticator/confirm',
        'POST signIn/security/secondFactor/passkey',
        'GET signIn/security/secondFactor/passkey',
        'POST signIn/security/secondFactor/passkey/register',
        'POST signIn/security/secondFactor/recoveryCodes',
        'GET signIn/security/secondFactor/recoveryCodes',
        'POST signIn/security/secondFactor/authenticators/{authenticatorId}/remove',
        'POST signIn/security/secondFactor/passkeys/{passkeyId}/remove',
    ];

    /** @var array<string, mixed> */
    private array $contract;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $decoded = json_decode((string) file_get_contents(dirname(base_path()).'/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->contract = is_array($decoded) ? $decoded : [];
    }

    public function test_every_operation_in_the_route_files_declares_itself_whole_and_as_the_contract_has_it(): void
    {
        $walk = new RouteWalk($this->app, $this->contract);

        $this->assertSame([], $walk->findings($walk->load(base_path('routes/api'))));
    }

    public function test_the_walk_finds_an_operation_declared_twice_a_missing_declaration_an_unresolved_parameter_and_one_not_in_the_contract(): void
    {
        $walk = new RouteWalk($this->app, $this->contract);

        $findings = $walk->findings($walk->load(base_path('tests/Support/Api/BadRoutes')));

        $this->assertContains('GET|HEAD api/v1/health: is declared twice', $findings);
        $this->assertContains('GET|HEAD api/v1/health: declares no fresh proof', $findings);
        $this->assertContains('GET|HEAD api/v1/unplanned/{unplannedId}: nothing resolves the path parameter unplannedId', $findings);
        $this->assertContains('GET|HEAD api/v1/unplanned/{unplannedId}: is not an operation of the designed contract', $findings);
        $this->assertContains('GET|HEAD api/v1/health: the contract\'s operation is App\\Http\\Controllers\\Api\\System\\ReadHealth', $findings);
        $this->assertContains('GET|HEAD api/v1/health: names the controller Tests\\Support\\Api\\Operations\\ReadSampleStatus, which is not App\\Http\\Controllers\\Api\\<Tag>\\<OperationId>', $findings);
    }

    public function test_every_route_on_the_server_is_one_the_plan_accounts_for(): void
    {
        $operations = $this->app->make(OperationDeclarations::class);
        $unaccounted = [];
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            $method = $route->methods()[0];
            $uri = $route->uri();
            $accounted = match (true) {
                $operations->isOperation($route) => isset($this->contract['paths']['/'.$uri][strtolower($method)]),
                $uri === 'oauth/authorize' => $method === 'GET',
                $uri === 'oauth/token' => $method === 'POST',
                $uri === 'specification' => $method === 'GET',
                $uri === '.well-known/security.txt' => $method === 'GET',
                // The browser stage's fixture address, which is registered in the testing environment only.
                $uri === 'stage/fixtures/{fixture}/{method}' => $method === 'POST',
                default => in_array($method.' '.$uri, self::SIGN_IN_PAGES, true),
            };
            if (! $accounted) {
                $unaccounted[] = $method.' '.$uri;
            }
        }

        $this->assertSame([], $unaccounted);
    }
}
