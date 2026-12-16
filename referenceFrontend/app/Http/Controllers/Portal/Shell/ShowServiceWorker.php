<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Shell;

use App\Support\Portal\PortalShell;
use Illuminate\Http\Response;

/**
 * `GET /portal/service-worker.js`: the portal's service worker, of the project's own, which keeps the
 * generic badge page and the files it loads so the installed portal opens with no network as the badge,
 * and never an answer to a signed-in request (docs/design.md POR-3; public/assets/portal/serviceWorker.js says how).
 *
 * It is a route of the frontend so it carries the policy headers, which bind what the worker itself may
 * fetch: its own origin only. A worker's scope may not reach above its own folder unless its answer
 * allows it, so the answer allows `/portal`, where the portal's home is, and the portal's script
 * registers it there. It is fetched again on every visit rather than taken from the browser's store, so a
 * new worker is found at once.
 */
final readonly class ShowServiceWorker
{
    /** The type a script is served as. */
    public const string CONTENT_TYPE = 'text/javascript; charset=utf-8';

    /** The scope the worker may be registered with. */
    public const string SCOPE = '/portal';

    /**
     * @param  PortalShell  $shell  The worker's source.
     */
    public function __construct(private PortalShell $shell) {}

    /**
     * The worker.
     */
    public function __invoke(): Response
    {
        return new Response($this->shell->workerSource(), 200, [
            'Content-Type' => self::CONTENT_TYPE,
            'Service-Worker-Allowed' => self::SCOPE,
            'Cache-Control' => 'no-cache',
        ]);
    }
}
