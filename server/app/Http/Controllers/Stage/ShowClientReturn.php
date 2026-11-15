<?php

declare(strict_types=1);

namespace App\Http\Controllers\Stage;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\EnvironmentName;
use App\Support\Api\RefusalResponse;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Refusal;
use Illuminate\Http\Response;

/**
 * The stage's client return page, `GET /stage/clientReturns/{name}` (docs/codingStandards.md, Browser
 * tests): the return address of a client that is not first-party, which a spec that plays such a client
 * registers, so the browser the server sends back to it with a code and a state lands on a plain page, as
 * it would at the client, and nothing leaves the stage and nothing answers not found. The page reads
 * nothing of the request: the spec reads the code and the state from the address the browser holds. Its
 * route exists in the testing environment alone (App\Providers\StageServiceProvider), and where it is
 * reached in any other, it answers not found.
 */
final readonly class ShowClientReturn
{
    /** The page every return lands on. */
    public const string PAGE = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Back at the client</title></head><body><p>Back at the client.</p></body></html>';

    /**
     * @param  RuntimeEnvironment  $environment  The environment `MH_ENVIRONMENT` names.
     */
    public function __construct(private RuntimeEnvironment $environment) {}

    /**
     * The page.
     *
     * @return Response|RefusalResponse The page; notFound outside the testing environment.
     */
    public function __invoke(): Response|RefusalResponse
    {
        if ($this->environment->name !== EnvironmentName::Testing) {
            return new RefusalResponse(new Refusal(RefusalCode::NotFound, 'That was not found.', 'No operation, or no record that this credential can reach, is at that method and path.'));
        }

        return new Response(self::PAGE, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
