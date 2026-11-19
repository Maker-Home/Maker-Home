<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Admin\RefererPage;
use Closure;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A press on the list of tools or areas, or on one's page, comes back to the page it was pressed on
 * (docs/codingStandards.md, Pages: a press acts in place). The same presses stand on both pages: Edit,
 * Take out of service and Return to service on the list's row and on the page of the one it names. Each
 * press's controller sends the browser to one of the two, the list after a save, the page after a mark.
 * Where the press was sent from either of the two, as the request's Referer from this frontend says,
 * the redirect goes there instead, with the Referer's own query, so the list keeps its page: so the page
 * a press is answered with is the page it was made on, which public/assets/parts.js redraws in place.
 * The Referer is read by the one rule ({@see RefererPage}). The routes this middleware is given are
 * those of one type (its name's start, `admin.tools.`), and the two pages are that type's list and the
 * page of the one the press names. A redirect to any other page
 * (a form drawn again with its refusal), and every answer that is not a redirect, pass as they came.
 */
final readonly class BackToPlaces
{
    /**
     * @param  UrlGenerator  $urls  The two pages' addresses.
     */
    public function __construct(
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the redirect of a press back to the page it was pressed on, as it was drawn, query and all,
     * where that is either page of the two that draw the same press.
     *
     * @param  Request  $request  The press.
     * @param  Closure(Request): Response  $next  The press's controller.
     * @param  string  $routes  The start of the names of the type's routes (`admin.tools.`).
     */
    public function handle(Request $request, Closure $next, string $routes): Response
    {
        $response = $next($request);
        if (! $response instanceof RedirectResponse || $request->isMethod('GET')) {
            return $response;
        }
        $placeId = $request->route('placeId');
        $pages = [$this->urls->route($routes.'index')];
        if (is_string($placeId)) {
            $pages[] = $this->urls->route($routes.'show', ['placeId' => $placeId]);
        }
        $to = RefererPage::pathOf($request, $response->getTargetUrl());
        $back = RefererPage::at($request, ...$pages);
        if ($to === null || $back === null || ! in_array($to, array_map(static fn (string $page): mixed => parse_url($page, PHP_URL_PATH), $pages), true)) {
            return $response;
        }
        $response->setTargetUrl($back);

        return $response;
    }
}
