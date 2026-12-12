<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Affiliations;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/people/{personId}/affiliations/{affiliationId}/end`: End, the form that ends an affiliation for a lower price
 * early with a reason (docs/design.md MEM-23, endAffiliation), opened in a modal from the Affiliations card of the
 * person's page. The affiliation is found on the person's list of affiliations, which gives its version tag.
 */
final readonly class ShowEndAffiliation
{
    /** The most affiliations read to find it, one page of the list. */
    private const int AFFILIATIONS = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $affiliationId  The affiliation's id, from the path.
     *
     * @throws NotFoundHttpException When the person's list holds no such affiliation.
     */
    public function __invoke(string $personId, string $affiliationId): Response
    {
        $this->access->token();
        $affiliations = $this->pool->listPersonAffiliations($personId, limit: self::AFFILIATIONS)->answer();
        if ($affiliations instanceof Refusal) {
            return $this->pages->refusedPage($affiliations, 'listPersonAffiliations', 'End the affiliation');
        }
        foreach ($affiliations->items as $affiliation) {
            if ($affiliation->id === $affiliationId) {
                return new Response($this->views->make('admin.affiliations.end', ['affiliation' => $affiliation, 'personId' => $personId])->render());
            }
        }

        throw new NotFoundHttpException;
    }
}
