<?php

declare(strict_types=1);

namespace App\Http\Controllers\FreshProof;

use App\Services\Admin\FreshProofs;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /freshProof/prove`: the page an action that needs a fresh proof leads to (docs/design.md SEC-59),
 * with a link to the server's proof page the API named, where the person proves it is them for that one
 * action. It is a page of its own because the frontend's policy lets a form, and the redirects after it,
 * lead only to the frontend. A state nothing waits under is answered as not found.
 */
final readonly class ShowFreshProof
{
    /**
     * @param  FreshProofs  $proofs  The forms that wait.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private FreshProofs $proofs,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the state in its query.
     */
    public function __invoke(Request $request): Response
    {
        $state = $request->query('state');
        $pending = is_string($state) && $state !== '' ? $this->proofs->waitingUnder($state) : null;
        if ($pending === null) {
            return new Response($this->views->make('freshProof.nothing')->render(), 404);
        }

        return new Response($this->views->make('freshProof.prove', ['pending' => $pending])->render());
    }
}
