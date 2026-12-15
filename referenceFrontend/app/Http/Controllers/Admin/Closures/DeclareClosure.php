<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\ApiClient\ApiClient;
use App\ApiClient\ClosureSessionAction;
use App\ApiClient\DeclareClosureRequest;
use App\ApiClient\DeclareClosureRequestSessions;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Http\Controllers\Admin\Announcements\AnnouncementInput;
use App\Services\Admin\Closures\ClosurePages;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Closures\ClosureDraft;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/closures`: declare a closure (declareClosure, docs/design.md EVT-27), from the check's
 * form, with its idempotency key: the period, the reason, the announcement with its ticks
 * ({@see AnnouncementInput::toClosureAnnouncement()}), and each
 * session to cancel or whose instructor to ask; a session kept is not sent. The server asks a fresh
 * reauthentication, which leads to the dialog as on every admin form ({@see Reauthentications::roundTrip()}),
 * whose answer sends the form again. Once declared, the closure's page says so once. A refusal is drawn on the page whose
 * field it names ({@see ClosurePages::refused()}).
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class DeclareClosure
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  ClosurePages  $pages  The pages a refusal is drawn on.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  FormOutcome  $outcome  On to the closure's page.
     * @param  IdempotencyKeys  $keys  A new key, for a sending whose outcome is known.
     * @param  UrlGenerator  $urls  The closure's page.
     */
    public function __construct(
        private ApiClient $api,
        private ClosurePages $pages,
        private Reauthentications $reauthentications,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
    ) {}

    /**
     * Declare it.
     *
     * @param  Request  $request  The check's form.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $draft = ClosureDraft::from($request);
        $period = $this->pages->moments($draft);
        if ($period instanceof ShownRefusal) {
            return $this->pages->period($draft, $period);
        }
        $sessions = [];
        foreach ($draft->choices as $sessionId => $choice) {
            $action = ClosureSessionAction::tryFrom($choice);
            if ($action !== null) {
                $sessions[] = new DeclareClosureRequestSessions($sessionId, $action);
            }
        }
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        $declared = $this->api->declareClosure(new DeclareClosureRequest($period[0], $period[1], $draft->reason, $draft->announcement->toClosureAnnouncement(), $sessions), $key);
        if ($declared instanceof Refusal) {
            $shown = $this->reauthentications->roundTrip($this->refusals->forPerson($declared, 'declareClosure'), 'declareClosure', [], $request);
            if ($shown instanceof RedirectResponse) {
                return $shown;
            }
            $sentIds = array_map(static fn (DeclareClosureRequestSessions $session): string => $session->sessionId, $sessions);

            return $this->pages->refused($draft, $sentIds, $shown, $key, $this->keys->forForm($request, ClosurePages::FORM));
        }

        return $this->outcome->to($this->urls->route('admin.closures.show', ['closureId' => $declared->id]));
    }
}
