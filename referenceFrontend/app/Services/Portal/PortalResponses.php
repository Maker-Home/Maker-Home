<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * A portal page whose operation the API refused (docs/design.md API-3): the refusal in the API's own
 * words, in the portal's layout, under the status that fits it, as an admin page shows one
 * ({@see AdminResponses::statusOf()}). The developer's message goes to the log and never to the page.
 */
final readonly class PortalResponses
{
    /**
     * @param  Factory  $views  Blade.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what a person sees.
     */
    public function __construct(
        private Factory $views,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The page.
     *
     * @param  Refusal  $refusal  The API's refusal, or the portal's own.
     * @param  string  $operationId  The operation that refused, for the log.
     * @param  string  $title  The page's title.
     */
    public function refusedPage(Refusal $refusal, string $operationId, string $title): Response
    {
        $shown = $this->refusals->forPerson($refusal, $operationId);

        return new Response($this->views->make('portal.refused', ['title' => $title, 'refusal' => $shown])->render(), AdminResponses::statusOf($shown));
    }
}
