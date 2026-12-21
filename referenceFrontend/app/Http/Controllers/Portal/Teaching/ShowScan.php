<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalResponses;
use App\Services\Portal\TeachingWalkIns;
use App\Services\Sessions\RosterActions;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Illuminate\Session\Store;

/**
 * `GET /portal/teaching/{sessionId}/scan`: Scan on a class's card (docs/design.md POR-12, EVT-9), which the card's
 * Scan opens in the kit's modal, a page of its own with script off: the scan panel with the camera's view, the
 * answer to the last scan kept for this page ({@see RosterActions::scanned()}) with its offers, Add a walk-in under
 * "not registered" where the person may make a code ({@see TeachingWalkIns::mayMake()}, EVT-40), which opens the
 * walk-in's page ({@see ShowWalkIn}) in the same dialog, and Check in under a scan too early; and a scan's
 * refusal. Each scan ({@see ScanCode}) comes back here, so the modal draws its answer in the same dialog, and the
 * card is redrawn once the modal closes. Whether the person may take the attendance is the class's own answer
 * (`yours.mayTakeAttendance`); where not, the page says so and draws no panel.
 */
final readonly class ShowScan
{
    /** The page's title. */
    public const string TITLE = 'Scan';

    /** What the answer line says where the camera cannot be opened. */
    public const string NO_CAMERA = 'The camera could not be opened. Close this and check people in by name.';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
     * @param  RosterActions  $actions  The answer to the last scan.
     * @param  TeachingWalkIns  $walkIns  Whether the person may add a walk-in.
     * @param  UrlGenerator  $urls  The page's routes.
     * @param  Store  $sessionStore  A refusal of the last scan.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private RosterActions $actions,
        private TeachingWalkIns $walkIns,
        private UrlGenerator $urls,
        private Store $sessionStore,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $sessionId  The class.
     */
    public function __invoke(string $sessionId): Response
    {
        $this->access->token();
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', self::TITLE);
        }
        $scanned = $this->actions->scanned();
        $at = ['sessionId' => $sessionId];

        return new Response($this->views->make('portal.teaching.scan', [
            'title' => self::TITLE,
            'line' => $session->title,
            'back' => $this->urls->route('portal.teaching.session', $at),
            'permitted' => $session->yours?->mayTakeAttendance === true,
            'refused' => FormFaults::fromSession($this->sessionStore)->refusalFor(RosterActions::SCANNED),
            'noCamera' => self::NO_CAMERA,
            'scan' => [
                'action' => $this->urls->route('portal.teaching.scan', $at),
                'answer' => $scanned['answer'] ?? null,
                'tone' => $scanned['tone'] ?? null,
                'offer' => ($scanned['notRegistered'] ?? false) && $this->walkIns->mayMake($session) ? $this->urls->route('portal.teaching.walkIn', $at) : null,
                'early' => $scanned['tooEarly'] ?? false,
            ],
        ])->render());
    }
}
