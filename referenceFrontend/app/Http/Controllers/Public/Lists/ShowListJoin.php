<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Lists;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /lists/join`: the card a visitor joins a mailing list from (docs/design.md MSG-3), alone on a page
 * of the public area, so the organization's website can link to it. `?list={mailingListId}` chooses that
 * list where it is open to the public. Where none is, the page says {@see self::NONE}; where the lists
 * cannot be read, it says why. A person signed in sees the same page. The page is kept by nobody, so a
 * press redrawn in place reads the card as it now is.
 */
final readonly class ShowListJoin
{
    /** The page's title. */
    public const string TITLE = 'Mailing lists';

    /** What the page says where no list is open to the public. */
    public const string NONE = 'There are no mailing lists to join right now.';

    /**
     * @param  JoinCards  $cards  The card.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private JoinCards $cards,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose address may choose a list.
     */
    public function __invoke(Request $request): Response
    {
        $lists = $this->cards->lists();
        $asked = $request->query(JoinCard::LIST);

        return new Response($this->views->make('public.lists.join', [
            'card' => $this->cards->card($request, is_string($lists) ? [] : $lists, JoinCard::FROM_PAGE, is_string($asked) && $asked !== '' ? $asked : null),
            'unreadable' => is_string($lists) ? $lists : null,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
