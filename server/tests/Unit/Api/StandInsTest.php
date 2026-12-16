<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Http\Controllers\Api\Hooks\ReceiveIncomingWebhook;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\ConnectionOnlyCallerAddress;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\Api\NoIntegrationKeys;
use App\Support\Api\RefusingAuthorizer;
use App\Support\Api\RefusingHookAnnouncer;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\TestCase;

/**
 * Until the later parts land, the stubs refuse or answer plainly: no token and no key is known, nothing
 * is permitted, the address is the connection's, and no hook can be announced.
 */
final class StandInsTest extends TestCase
{
    public function test_no_credential_is_nobody_and_any_credential_is_refused(): void
    {
        $identifier = new KeyOnlyCallerIdentifier(new NoIntegrationKeys);
        $bearer = Request::create('/');
        $bearer->headers->set('Authorization', 'Bearer something');
        $key = Request::create('/');
        $key->headers->set('MH-Integration-Key', 'mhk_something');
        (new AddressDetails('198.51.100.7'))->keepOn($key);

        $this->assertTrue($this->callerOf($identifier->identify(Request::create('/')))->isNobody());
        $this->assertInstanceOf(Refusal::class, $identifier->identify($bearer));
        $this->assertInstanceOf(Refusal::class, $identifier->identify($key));
    }

    public function test_an_outside_system_calling_in_is_nobody_whatever_its_credential_headers_carry(): void
    {
        $identifier = new KeyOnlyCallerIdentifier(new NoIntegrationKeys);
        $call = Request::create('/api/v1/plugins/somePlugin/incomingWebhooks', 'POST');
        $call->headers->set('Authorization', 'Basic c2VuZGVyOnNlY3JldA==');
        $call->headers->set('MH-Integration-Key', 'mhk_something');
        $route = new Route('POST', 'api/v1/plugins/{pluginId}/incomingWebhooks', [ReceiveIncomingWebhook::class, '__invoke']);
        $call->setRouteResolver(static fn (): Route => $route);

        $this->assertTrue($this->callerOf($identifier->identify($call))->isNobody());
    }

    public function test_nothing_is_permitted_and_no_field_is_shown(): void
    {
        $answer = new RefusingAuthorizer;
        $caller = new Caller(CredentialType::IntegrationKey, integrationKeyId: PublicId::fromBytes(str_repeat("\5", 16)));

        $this->assertSame('permissionMissing', $answer->checkOperation($caller, Permission::SystemJobView)->codeText());
        $this->assertNotTrue($answer->checkRecord($caller, Permission::SystemJobView, new \stdClass));
        $this->assertSame([], $answer->visibleClasses($caller, PublicId::fromBytes(str_repeat("\6", 16))));
    }

    public function test_the_address_is_the_connections_and_no_header_is_believed(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9', 'HTTP_MH_CALLER_ADDRESS' => '203.0.113.10']);
        $addresses = new ConnectionOnlyCallerAddress;

        $details = $addresses->getConnectionAddress($request);
        $after = $addresses->getCallerAddress($request, $details, Caller::nobody());

        $this->assertSame('198.51.100.7', $after->callerAddress());
        $this->assertNull($after->statedAddress);
    }

    public function test_a_hook_cannot_be_announced(): void
    {
        $this->expectException(\LogicException::class);
        (new RefusingHookAnnouncer)->announce(HookName::PersonCreated, ['personId' => 'x']);
    }

    public function test_a_caller_whose_facts_do_not_fit_together_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Caller(CredentialType::Token, PublicId::fromBytes(str_repeat("\7", 16)));
    }

    /**
     * The caller an identification gave.
     *
     * @param  Caller|Refusal  $identified  What it gave.
     */
    private function callerOf(Caller|Refusal $identified): Caller
    {
        $this->assertInstanceOf(Caller::class, $identified);

        return $identified;
    }
}
