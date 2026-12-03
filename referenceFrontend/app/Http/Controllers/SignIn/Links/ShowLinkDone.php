<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\Support\SignIn\LinkPaths;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /signIn/addressConfirmed`, `/signIn/addressUndone` and `/signIn/messageAddressConfirmed`: the page
 * that says a link that signs nobody in did what it is for (docs/design.md MEM-21, SEC-14, API-13): a new
 * sign-in address confirmed, an old one put back, with the link that sets a new password, or an address
 * for messages confirmed. Each names nobody and holds nothing of the link, which is used.
 */
final readonly class ShowLinkDone
{
    /** The view of each page, by its path. */
    private const array VIEWS = [
        LinkPaths::ADDRESS_CONFIRMED => 'signIn.links.addressConfirmed',
        LinkPaths::ADDRESS_UNDONE => 'signIn.links.addressUndone',
        LinkPaths::MESSAGE_ADDRESS_CONFIRMED => 'signIn.links.messageAddressConfirmed',
    ];

    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, at one of the three paths.
     *
     * @throws \LogicException At a path that is none of them, which no route gives.
     */
    public function __invoke(Request $request): Response
    {
        $view = self::VIEWS[$request->getPathInfo()] ?? throw new \LogicException('A page that says a link did its work is drawn at one of its three paths.');

        return new Response($this->views->make($view)->render());
    }
}
