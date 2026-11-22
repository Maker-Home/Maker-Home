<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\ApiClient;
use App\ApiClient\ClosureAnnouncementInput;
use App\ApiClient\ClosureEventAction;
use App\ApiClient\DeclareClosureRequest;
use App\ApiClient\DeclareClosureRequestEvents;
use App\ApiClient\Refusal;
use App\Services\Admin\Closures\ClosurePages;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Closures\ClosureDraft;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/closures`: declare a closure (declareClosure, docs/design.md EVT-27), from the check's
 * form, with its idempotency key: the period, the reason, the announcement, and each event to cancel or
 * whose instructor to ask; an event kept is not sent. Until the form takes the announcement's own fields,
 * the announcement typed is posted as its body under the title "Closed", shown to everyone on the
 * website and sent nowhere else. The server asks a fresh reauthentication, which
 * leads to the dialog as on every admin form ({@see Reauthentications::roundTrip()}), whose answer sends
 * the form again. Once declared, the closure's page says so once. A refusal is drawn on the page whose
 * field it names ({@see ClosurePages::refused()}).
 */
final readonly class DeclareClosure
{
    /** The title of the closure's announcement. */
    private const string TITLE = 'Closed';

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
        $events = [];
        foreach ($draft->choices as $eventId => $choice) {
            $action = ClosureEventAction::tryFrom($choice);
            if ($action !== null) {
                $events[] = new DeclareClosureRequestEvents($eventId, $action);
            }
        }
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        $announcement = new ClosureAnnouncementInput(self::TITLE, $draft->announcement, AnnouncementWebsiteVisibility::Everyone);
        $declared = $this->api->declareClosure(new DeclareClosureRequest($period[0], $period[1], $draft->reason, $announcement, $events), $key);
        if ($declared instanceof Refusal) {
            $shown = $this->reauthentications->roundTrip($this->refusals->forPerson($declared, 'declareClosure'), 'declareClosure', [], $request);
            if ($shown instanceof RedirectResponse) {
                return $shown;
            }
            $sentIds = array_map(static fn (DeclareClosureRequestEvents $event): string => $event->eventId, $events);

            return $this->pages->refused($draft, $sentIds, $shown, $key, $this->keys->forForm($request, ClosurePages::FORM));
        }

        return $this->outcome->done($request, $this->urls->route('admin.closures.show', ['closureId' => $declared->id]), 'Closure declared');
    }
}
