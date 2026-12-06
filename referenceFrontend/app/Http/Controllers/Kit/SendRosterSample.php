<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST`, `PUT`, `PATCH` or `DELETE /components/roster/sample`: a sample row's form sent, from the
 * roster's parts (ShowRosterParts). It keeps nothing and calls nothing, and sends the browser back to the
 * page, so a row's buttons can be pressed with script off. It is served where the component page is, and nowhere
 * else (routes/web/kit.php).
 */
final readonly class SendRosterSample
{
    /**
     * @param  UrlGenerator  $urls  The roster's parts.
     */
    public function __construct(private FormOutcome $outcome, private UrlGenerator $urls) {}

    /**
     * Send the browser back to the page.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        return $this->outcome->shown($request, $this->urls->route('kit.roster'), 'codeParts');
    }
}
