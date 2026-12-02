<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Http\Requests\BlockedAddresses\BlockAddressRequest;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\RateLimits\ListRateLimitHitsRequest;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\SettingDeclarations;
use Database\Fixtures\PersonFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * The base of the rate limits part's operation tests: callers named by bearer token, the part's own
 * permission fake, and addresses of each test's own, handed out once a run, so that one test's blocks
 * and counts never reach another's.
 */
abstract class RateLimitsTestCase extends ApiTestCase
{
    protected ScriptedCallerIdentifier $callers;

    protected RateLimitsPermissions $permissions;

    protected PublicIdGenerator $ids;

    /** How many single addresses this run has handed out. */
    private static int $addresses = 0;

    /** How many /24 networks this run has handed out. */
    private static int $networks = 0;

    /** How many IPv6 /64 prefixes this run has handed out. */
    private static int $ipv6Prefixes = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new RateLimitsPermissions;
        $this->app->instance(CallerIdentifier::class, $this->callers);
        $this->app->instance(PermissionAnswer::class, $this->permissions);
        $this->ids = $this->app->make(PublicIdGenerator::class);
    }

    /**
     * Every setting at its default, as values the test can change, in place of the stored settings.
     */
    protected function useStaticSettings(): StaticSettings
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $settings);

        return $settings;
    }

    /**
     * Call an operation, as the base class does, and then forget the form request the call bound.
     *
     * The API layer's input step binds each form request it makes into the container and asks the
     * container for it again on the next call, so within one application a second call to the same
     * operation would be handed the first call's input. Each web request has an application of its own,
     * so this reaches only a test that calls one operation twice; the step's fix is reported for the API
     * layer's owner. Until it lands, the tests here forget the instance after each call.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([PagedListRequest::class, BlockAddressRequest::class, ListRateLimitHitsRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person on file signed in with a token of the given scope; the token is the person's id.
     *
     * @param  TokenScope  $scope  The token's scope.
     * @return array{0: PublicId, 1: array<string, string>} The person, and the header that names them.
     */
    protected function person(TokenScope $scope = TokenScope::Everything): array
    {
        $personId = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person())->publicId();
        $credential = CredentialType::Token;
        $this->callers->accept($personId->value, new Caller($credential, $personId, $this->ids->next(), [$scope]));

        return [$personId, ['Authorization' => 'Bearer '.$personId->value]];
    }

    /**
     * An IPv4 address no other test of the run uses, in the half of the range kept for benchmarks that
     * holds single addresses (198.18.0.0/16). The run is one process with a database of its own, so a
     * count in this process is unique within the run.
     */
    protected function ownAddress(): string
    {
        $n = self::$addresses++;
        if ($n >= 254 * 256) {
            throw new \LogicException('The run has used every single address kept for these tests.');
        }

        return '198.18.'.intdiv($n, 254).'.'.($n % 254 + 1);
    }

    /**
     * A /24 no other test of the run uses, as its first three bytes, in the other half of the range kept
     * for benchmarks (198.19.0.0/16), which {@see ownAddress()} never yields: a block of it reaches no
     * other test's address.
     */
    protected function ownNetwork24(): string
    {
        $n = self::$networks++;
        if ($n > 255) {
            throw new \LogicException('The run has used every /24 kept for these tests.');
        }

        return '198.19.'.$n;
    }

    /**
     * An IPv6 /64 no other test of the run uses, in the documentation range, as its first 64 bits written
     * in canonical text: its last word is never zero, so the text is the one the server writes.
     */
    protected function ownIpv6Prefix(): string
    {
        $n = self::$ipv6Prefixes++;
        if ($n > 0xFFFE) {
            throw new \LogicException('The run has used every IPv6 /64 kept for these tests.');
        }

        return '2001:db8:1:'.dechex($n + 1);
    }
}
