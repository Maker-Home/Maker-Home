<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Affiliations;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/affiliationTypes`: the affiliation types for a lower price (docs/design.md MEM-23, listAffiliationTypes), by
 * name and paged by the API's cursor, as a table that stacks on a phone. A retired type is listed greyed,
 * "Retired", with no Rename or Retire. New, Rename and Retire are each drawn disabled for a person who may
 * not make its call.
 */
final readonly class ListAffiliationTypes
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $cursor = FormInput::query($request, 'cursor');
        $types = $this->pool->listAffiliationTypes(cursor: $cursor, returnTotalSize: true)->answer();
        if ($types instanceof Refusal) {
            return $this->pages->refusedPage($types, 'listAffiliationTypes', 'Affiliations');
        }

        return new Response($this->views->make('admin.affiliations.types', [
            'types' => $types,
            'cursor' => $cursor,
        ])->render());
    }
}
