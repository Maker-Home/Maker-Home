<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Sessions\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{sessionId}/scan`: a code scanned on a class's roster
 * (docs/design.md POR-12, EVT-9): checks in the person the code is the ticket of, and
 * goes back to the scan page ({@see ShowScan}), which draws the scan panel with the answer
 * ({@see RosterActions::scan()}). The code is passed on and kept nowhere.
 */
final readonly class ScanCode
{
    /**
     * @param  RosterActions  $actions  The roster's marks.
     * @param  UrlGenerator  $urls  The scan page's address.
     */
    public function __construct(
        private RosterActions $actions,
        private UrlGenerator $urls,
    ) {}

    /**
     * The scan.
     *
     * @param  Request  $request  The form, with the code scanned.
     * @param  string  $sessionId  The class.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        return $this->actions->scan($request, $sessionId, $this->urls->route('portal.teaching.scan.show', ['sessionId' => $sessionId]));
    }
}
