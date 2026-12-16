<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ApiDocumentation;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * `GET /admin/api-documentation/openapi.json`: the contract of the server the frontend runs beside, as
 * readSpecification answers it, for the API documentation page's viewer and its Download button
 * (docs/design.md API-9, SEC-19). The client decodes the answer, so it is written again here: the same
 * values, not the same bytes, and the whole stays an object even when it is empty. A refusal is the
 * admin's page for a refused read.
 */
final readonly class ReadApiDocumentationContract
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $responses  The page when the API refuses.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
    ) {}

    /**
     * The contract, as JSON.
     */
    public function __invoke(): JsonResponse|Response
    {
        $contract = $this->api->readSpecification();
        if ($contract instanceof Refusal) {
            return $this->responses->refusedPage($contract, 'readSpecification', 'API documentation');
        }

        return new JsonResponse((object) $contract, 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
