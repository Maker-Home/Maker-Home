<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Contracts\CallerAddress;
use App\Contracts\SignIn\FrontendOrigins;
use App\Enums\AddressVoucher;
use App\Enums\CredentialType;
use App\Enums\LogContextKey;
use App\Http\Middleware\ResolveCallerAddress;
use App\Http\Middleware\TraceRequest;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\PublicId;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The id a frontend gives its own request (docs/design.md LOG-2): kept as a log field when a frontend's
 * key vouches for the call, in the shape of an id, and never from any other caller.
 */
final class FrontendRequestIdTest extends TestCase
{
    private const string FRONTEND_ID = 'FrontendRequest0123456789';

    public function test_a_frontends_key_has_the_id_of_its_own_request_kept_beside_the_servers(): void
    {
        $context = $this->resolve(self::FRONTEND_ID, vouched: true);

        $this->assertSame(self::FRONTEND_ID, $context->get(LogContextKey::FrontendRequestId->value));
    }

    public function test_no_other_caller_states_one_and_one_not_shaped_as_an_id_is_not_kept(): void
    {
        $unvouched = $this->resolve(self::FRONTEND_ID, vouched: false);
        $misshapen = $this->resolve("bad id\nwith a line", vouched: true);

        $this->assertNull($unvouched->get(LogContextKey::FrontendRequestId->value));
        $this->assertNull($misshapen->get(LogContextKey::FrontendRequestId->value));
    }

    /**
     * Run the step on a request that sends a request id, and answer the Context it left.
     *
     * @param  string  $sentId  What the request sends in `MH-Request-Id`.
     * @param  bool  $vouched  Whether a frontend's key vouched for the call.
     */
    private function resolve(string $sentId, bool $vouched): Repository
    {
        $details = $vouched
            ? new AddressDetails('203.0.113.9', '198.51.100.7', AddressVoucher::FrontendKey, PublicId::fromBytes(str_repeat('k', 16)))
            : new AddressDetails('203.0.113.9');
        $addresses = new class($details) implements CallerAddress
        {
            /**
             * @param  AddressDetails  $details  What it answers for the caller.
             */
            public function __construct(private readonly AddressDetails $details) {}

            /**
             * The connection, as given.
             *
             * @param  Request  $request  The request.
             */
            #[\Override]
            public function getConnectionAddress(Request $request): AddressDetails
            {
                return new AddressDetails('203.0.113.9');
            }

            /**
             * The caller's facts, as given.
             *
             * @param  Request  $request  The request.
             * @param  AddressDetails  $connection  The connection's facts.
             * @param  Caller  $caller  The caller.
             */
            #[\Override]
            public function getCallerAddress(Request $request, AddressDetails $connection, Caller $caller): AddressDetails
            {
                return $this->details;
            }
        };
        $context = new Repository(new Dispatcher);
        $request = Request::create('/api/v1/anything', 'GET', server: ['HTTP_'.strtoupper(str_replace('-', '_', TraceRequest::HEADER)) => $sentId]);
        (new AddressDetails('203.0.113.9'))->keepOn($request);
        (new Caller(CredentialType::IntegrationKey, integrationKeyId: PublicId::fromBytes(str_repeat('k', 16))))->keepOn($request);

        $origins = new class implements FrontendOrigins
        {
            /**
             * No origin passes: the call states none.
             *
             * @param  string  $keyId  The key.
             * @param  string  $stated  The origin stated.
             */
            #[\Override]
            public function findStatedOrigin(string $keyId, string $stated): ?string
            {
                return null;
            }
        };

        $response = (new ResolveCallerAddress($addresses, $context, $origins))->handle($request, static fn (Request $passed): Response => new Response);

        $this->assertSame(200, $response->getStatusCode());

        return $context;
    }
}
