<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reauthentication;

use App\Services\Admin\Reauthentications;
use App\Support\Admin\Face;
use App\Support\LocalPath;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /confirm/cancel`: the dialog's Cancel link (docs/design.md SEC-59). The form or page that waited
 * under the state is dropped, and the browser goes back to the page the dialog was drawn on, which then
 * draws no dialog; a form whose refusal comes back to that page is drawn there again with what was typed
 * ({@see Reauthentications::cancel()}). Nothing is sent. A state nothing waits under goes to the home
 * of the face the browser came from.
 */
final readonly class CancelConfirm
{
    /**
     * @param  Reauthentications  $reauthentications  The forms that wait.
     * @param  UrlGenerator  $urls  The way home.
     */
    public function __construct(
        private Reauthentications $reauthentications,
        private UrlGenerator $urls,
    ) {}

    /**
     * Drop what waits, and go back.
     *
     * @param  Request  $request  The request, with the state in its query.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $state = $request->query('state');
        $back = is_string($state) && $state !== '' ? $this->reauthentications->cancel($state) : null;
        if ($back === null || ! LocalPath::is($back)) {
            $previous = (string) parse_url($this->urls->previous(), PHP_URL_PATH);
            $back = $this->urls->route(Face::of($previous)->homeRoute(), [], false);
        }

        return new RedirectResponse($back, 303);
    }
}
