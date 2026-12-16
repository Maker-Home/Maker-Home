<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions\Listings;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Sessions\ListingWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/sessions/posting-defaults`: the posting defaults (listSessionPublishers, docs/design.md EVT-38),
 * a page of its own that opens in the modal over the list of sessions: each place by its name with two
 * ticks, Classes and Events, as its defaults stand, and Save ({@see SetListingDefaults}). With no
 * place set up it says so and saves nothing.
 */
final readonly class ShowListingDefaults
{
    /** The most places read: the largest page the API gives. */
    private const int MOST = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $responses,
        private Factory $views,
    ) {}

    /**
     * The form.
     */
    public function __invoke(): Response
    {
        $this->access->token();
        $places = $this->pool->listSessionPublishers(limit: self::MOST)->answer();
        if ($places instanceof Refusal) {
            return $this->responses->refusedPage($places, 'listSessionPublishers', ListingWords::DEFAULTS);
        }

        return new Response($this->views->make('admin.sessions.listings.defaults', [
            'places' => $places->items,
        ])->render());
    }
}
