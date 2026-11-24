<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractFrame;
use App\Support\FirstParty\FirstPartyCall;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Tests\Support\Api\DeclarationSamples\FrontendDeclared\ChangeSampleSecret;
use Tests\Support\Api\DeclarationSamples\FrontendDeclared\SignInWithSample;
use Tests\Support\Api\Operations\ReadSampleStatus;
use Tests\TestCase;

/**
 * An operation that only a first-party frontend may call, as the contract writes it (docs/design.md
 * API-10, API-13, SEC-49, SEC-62): marked `x-firstParty`, its security requiring the integration key,
 * the three values a marked key states among its parameters with the caller's address required, its
 * answers marked no-store and able to carry the browser's handle, and the mark's refusal declared
 * whatever its permission.
 */
final class FirstPartyContractTest extends TestCase
{
    /** The samples' tag. */
    private const string TAG = 'frontendDeclared';

    public function test_a_first_party_operation_for_a_key_alone_is_marked_and_requires_the_key(): void
    {
        $signIn = $this->contract()['paths']['/api/v1/sampleSignIns']['post'];

        $this->assertTrue($signIn['x-firstParty']);
        $this->assertSame('public', $signIn['x-permission']);
        $this->assertSame([['integrationKey' => []]], $signIn['security'], 'Neither no credential nor a person\'s token alone.');
        $this->assertSame(array_map(static fn (string $name): array => ['$ref' => '#/components/parameters/'.$name], ['firstPartyCallerAddress', 'browserSession', 'callerDevice', 'frontendOrigin']), $signIn['parameters']);
        $this->assertSame(['permissionMissing', 'addressBlocked', 'addressNotAllowed'], $signIn['responses']['403']['x-refusalCodes'], 'The mark is refused whatever the permission.');
        $this->assertArrayNotHasKey('signInNeeded', array_flip($signIn['responses']['401']['x-refusalCodes'] ?? []));
        $this->assertSame(['MH-Browser-Session', 'Cache-Control', 'MH-Request-Id'], array_keys($signIn['responses']['200']['headers']), 'A public operation that is first-party is still never stored.');
        $this->assertSame(['MH-Browser-Session', 'Cache-Control', 'MH-Request-Id'], array_keys($signIn['responses']['400']['headers']), 'A refusal is written in place, with the handle it may carry.');
        $this->assertSame(['Retry-After', 'MH-Browser-Session', 'Cache-Control', 'MH-Request-Id'], array_keys($signIn['responses']['429']['headers']));
    }

    public function test_a_first_party_operation_beside_the_persons_token_requires_both_and_can_answer_a_sign_in_needed(): void
    {
        $change = $this->contract()['paths']['/api/v1/sampleSecrets']['put'];

        $this->assertTrue($change['x-firstParty']);
        $this->assertSame([['personToken' => [], 'integrationKey' => []]], $change['security'], 'Never a token alone, and never a key alone.');
        $this->assertSame(['signInNeeded'], array_values(array_diff($change['responses']['401']['x-refusalCodes'], ['noCredential'])));
        $this->assertContains('permissionMissing', $change['responses']['403']['x-refusalCodes']);
    }

    public function test_an_operation_that_is_not_first_party_is_written_as_before(): void
    {
        $status = $this->contract()['paths']['/api/v1/sampleStatus']['get'];

        $this->assertArrayNotHasKey('x-firstParty', $status);
        $this->assertSame([[], ['integrationKey' => []]], $status['security']);
        $this->assertSame([['$ref' => '#/components/parameters/callerAddress'], ['$ref' => '#/components/parameters/callerKey']], $status['parameters']);
        $this->assertSame(['MH-Request-Id'], array_keys($status['responses']['200']['headers']));
        $this->assertSame(['$ref' => '#/components/responses/malformed'], $status['responses']['400']);
    }

    public function test_the_stated_values_and_the_handle_are_shared_parameters_and_a_shared_header(): void
    {
        $components = $this->contract()['components'];

        $this->assertSame(['MH-Caller-Address', true], [$components['parameters']['firstPartyCallerAddress']['name'], $components['parameters']['firstPartyCallerAddress']['required']]);
        $this->assertSame(['MH-Browser-Session', false], [$components['parameters']['browserSession']['name'], $components['parameters']['browserSession']['required']]);
        $this->assertSame(['MH-Caller-Device', false], [$components['parameters']['callerDevice']['name'], $components['parameters']['callerDevice']['required']]);
        $this->assertSame(['MH-Frontend-Origin', true], [$components['parameters']['frontendOrigin']['name'], $components['parameters']['frontendOrigin']['required']]);
        $this->assertSame(['type' => 'string', 'pattern' => FirstPartyCall::HANDLE_PATTERN], $components['headers']['browserSession']['schema']);
        $this->assertSame(['type' => 'string', 'pattern' => FirstPartyCall::HANDLE_PATTERN], $components['parameters']['browserSession']['schema']);
        $this->assertSame('^[A-Za-z0-9]{40}$', FirstPartyCall::HANDLE_PATTERN, 'Exactly 40 letters and digits, what the frontend\'s holder accepts.');
        $this->assertStringContainsString('`x-firstParty`', ContractFrame::description());
    }

    public function test_the_eight_tags_of_the_first_party_operations_are_in_the_frame_just_before_sign_in(): void
    {
        $tags = array_keys(ContractFrame::TAGS);
        $at = (int) array_search('signIn', $tags, true);

        $this->assertSame(['frontendSignIn', 'frontendSignInLinks', 'frontendSecondFactorStep', 'frontendReauthentication', 'frontendSecondFactorAgain', 'frontendSecurity', 'frontendAuthenticators', 'frontendPasskeys'], array_slice($tags, $at - 8, 8));
    }

    /**
     * The samples' contract, decoded.
     *
     * @return array<string, mixed>
     */
    private function contract(): array
    {
        $frame = new ContractFrame([
            self::TAG => ['area' => Area::System, 'title' => 'Sample first-party operations', 'description' => 'Sample first-party operations.'],
            'operations' => ['area' => Area::System, 'title' => 'Sample operations', 'description' => 'Sample operations.'],
        ]);

        return ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($this->register(), $frame, everyWebhook: false)));
    }

    /**
     * Register the sample operations: one first-party for a key alone that keeps its own transactions,
     * one first-party beside the person's token, and one that is neither.
     *
     * @return list<Route>
     */
    private function register(): array
    {
        $routes = [];
        Routes::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function () use (&$routes): void {
            $routes[] = Routes::post('/sampleSignIns', SignInWithSample::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::SignIn),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
                OperationDeclarations::FIRST_PARTY_ONLY,
                OperationDeclarations::KEEPS_OWN_TRANSACTIONS,
            ]);
            $routes[] = Routes::put('/sampleSecrets', ChangeSampleSecret::class)->middleware([
                CheckPermission::using(Permission::MembersSignInOwn),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckReauthentication::using(Reauthentication::Each),
                CheckScope::using(TokenScope::Everything),
                OperationDeclarations::FIRST_PARTY_ONLY,
                AnswerStatus::using(204),
            ]);
            $routes[] = Routes::get('/sampleStatus', ReadSampleStatus::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::PublicReading),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
            ]);
        });

        return $routes;
    }
}
