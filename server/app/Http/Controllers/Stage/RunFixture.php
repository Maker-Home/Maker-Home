<?php

declare(strict_types=1);

namespace App\Http\Controllers\Stage;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\EnvironmentName;
use App\Enums\LogContextKey;
use App\Support\Api\AddressDetails;
use App\Support\Api\RefusalResponse;
use App\Support\Audit\Actor;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Refusal;
use App\Support\Stage\FixtureCaller;
use App\Support\Stage\FixtureResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as Context;

/**
 * The browser stage's fixture address, `POST /stage/fixtures/{fixture}/{method}` (docs/codingStandards.md,
 * Browser tests): a spec builds what it needs through production code, by running one method of a
 * fixture session ({@see FixtureCaller}). It is not an operation of the API and is in no contract: its
 * route exists in the testing environment alone (App\Providers\StageServiceProvider), and where it is
 * reached in any other, it answers not found and runs nothing.
 *
 * The body is `{"arguments": {...}}`, the method's arguments by name; the answer is `{"made": ...}`, each
 * record in it as its type and its public id. The fixture runs as the system acting at the stage's
 * request, so every record it writes is audited as any other.
 */
final readonly class RunFixture
{
    /** What the audit trail records as the cause of what a fixture writes. */
    public const string CAUSE = 'browserStage';

    /**
     * @param  FixtureCaller  $fixtures  Runs the fixture.
     * @param  ActorContext  $actors  Who is acting while it runs.
     * @param  Context  $context  Laravel's Context, which holds the request id.
     * @param  RuntimeEnvironment  $environment  The environment `MH_ENVIRONMENT` names.
     */
    public function __construct(
        private FixtureCaller $fixtures,
        private ActorContext $actors,
        private Context $context,
        private RuntimeEnvironment $environment,
    ) {}

    /**
     * Run the fixture.
     *
     * @param  Request  $request  The request.
     * @param  string  $fixture  The fixture's name, lowerCamelCase.
     * @param  string  $method  The method's name.
     * @return JsonResponse|RefusalResponse What it made; notFound outside the testing environment and for
     *                                      a fixture or method that cannot be called, malformed for a
     *                                      body or arguments that do not fit.
     */
    public function __invoke(Request $request, string $fixture, string $method): JsonResponse|RefusalResponse
    {
        if ($this->environment->name !== EnvironmentName::Testing) {
            return new RefusalResponse(new Refusal(RefusalCode::NotFound, 'That was not found.', 'No operation, or no record that this credential can reach, is at that method and path.'));
        }
        $body = $request->json()->all();
        $arguments = $body['arguments'] ?? [];
        if (! is_array($arguments) || array_diff(array_keys($body), ['arguments']) !== []) {
            return new RefusalResponse(new Refusal(RefusalCode::InvalidArgument, 'The fixture was called wrongly.', 'The body is {"arguments": {...}}, the arguments by name.'));
        }
        $requestId = $this->context->get(LogContextKey::RequestId->value);
        $actor = new Actor(
            ActorOrigin::Request,
            ActorType::System,
            CredentialType::None,
            is_string($requestId) ? $requestId : null,
            cause: self::CAUSE,
            connectionAddress: AddressDetails::of($request)->connectionAddress,
        );
        $result = $this->actors->actingAs($actor, fn (): FixtureResult|Refusal => $this->fixtures->call($fixture, $method, $arguments));

        return $result instanceof Refusal ? new RefusalResponse($result) : new JsonResponse(['made' => $result->made]);
    }
}
