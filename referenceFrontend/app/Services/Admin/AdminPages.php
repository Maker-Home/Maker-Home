<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * An admin page the API would not give (docs/design.md API-3): the refusal in the API's own words, in
 * the admin layout, with the status that fits it. A record that is not found and one the person may
 * not reach read the same, as the API answers them.
 */
final readonly class AdminPages
{
    /** The status a page answers for each refusal of the read it is made from; any other is 422. */
    private const array STATUSES = [
        'malformed' => 400,
        'noCredential' => 401,
        'permissionMissing' => 403,
        'scopeExcludes' => 403,
        'secondFactorNeeded' => 403,
        'freshProofNeeded' => 403,
        'notFound' => 404,
        'overLimit' => 429,
        'addressBlocked' => 403,
        'unexpected' => 502,
        'unavailable' => 503,
    ];

    /**
     * @param  Factory  $views  Blade.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show, logging the developer's message.
     */
    public function __construct(
        private Factory $views,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The page that shows a refusal.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operation  The operation that refused, for the log.
     * @param  string  $title  The page's title.
     */
    public function refused(Refusal $refusal, string $operation, string $title): Response
    {
        $shown = $this->refusals->forPerson($refusal, $operation);
        $status = self::STATUSES[$shown->code] ?? 422;

        return new Response($this->views->make('admin.shared.refused', ['title' => $title, 'refusal' => $shown])->render(), $status);
    }
}
