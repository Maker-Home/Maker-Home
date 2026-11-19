<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An address that moved: a permanent redirect (301) to the same address with its first part renamed,
 * everything after that part and the whole query kept, so a link kept or sent before still leads where it
 * did. The route names the part it answers at ({@see FROM}) and the part that took its place ({@see TO})
 * as its defaults. It calls nothing: the page it leads to asks for sign-in, and checks what it is given,
 * as it does for any address.
 */
final readonly class MovedAddress
{
    /** The route's default that holds the part of the path that moved, with no slash at either end. */
    public const string FROM = 'movedFrom';

    /** The route's default that holds the part of the path that took its place. */
    public const string TO = 'movedTo';

    /**
     * @param  UrlGenerator  $urls  The new address.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * The redirect.
     *
     * @param  Request  $request  The request at the old address.
     *
     * @throws NotFoundHttpException For a route that names no part that moved, or a path outside it.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $route = $request->route();
        $from = $route instanceof Route ? $route->parameter(self::FROM) : null;
        $to = $route instanceof Route ? $route->parameter(self::TO) : null;
        $path = $request->path();
        if (! is_string($from) || ! is_string($to) || ($path !== $from && ! str_starts_with($path, $from.'/'))) {
            throw new NotFoundHttpException;
        }
        $query = $request->getQueryString();

        return new RedirectResponse($this->urls->to($to.substr($path, strlen($from))).($query !== null ? '?'.$query : ''), 301);
    }
}
