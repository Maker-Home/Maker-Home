<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use Illuminate\Http\Response;

/**
 * Every address under `/signIn` that no page answers, and every page asked with a method it does not
 * take (docs/design.md SEC-18): answered not found, by the pages' own page, inside the pages' layer, so
 * it carries their headers like any other.
 */
final readonly class NowherePage extends SignInPageController
{
    /**
     * The page that says there is no page here.
     */
    public function __invoke(): Response
    {
        return $this->page('signIn.problem', ['status' => 404, 'retryAfter' => null], 404);
    }
}
