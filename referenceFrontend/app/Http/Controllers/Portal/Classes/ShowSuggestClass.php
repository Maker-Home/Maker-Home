<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/classes/suggest`: the form of a suggestion (docs/design.md EVT-17), a page of its own that
 * the page of classes opens in the modal: Name, Description, the days and the times that suit, and Submit
 * ({@see SuggestClass}). It asks the API nothing. A refusal comes back in the server's words, with what
 * was typed kept.
 */
final readonly class ShowSuggestClass
{
    /** The page's title. */
    public const string TITLE = 'Suggest a class';

    /**
     * @param  IdempotencyKeys  $keys  The key the form carries, so a second press suggests once.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     */
    public function __invoke(Request $request): Response
    {
        return new Response($this->views->make('portal.classes.suggest', [
            'faults' => FormFaults::fromSession($this->session),
            'form' => SuggestClass::FORM,
            'action' => $this->urls->route('portal.classes.suggestions'),
            'back' => $this->urls->route('portal.classes'),
            'key' => $this->keys->forForm($request, SuggestClass::FORM),
        ])->render());
    }
}
