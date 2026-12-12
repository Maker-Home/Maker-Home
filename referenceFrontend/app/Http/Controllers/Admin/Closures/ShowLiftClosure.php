<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\ApiPool;
use App\ApiClient\ClosureState;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Announcements\AnnouncementInput;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\Announcements\AnnouncementTransports;
use App\Services\Admin\Closures\ClosurePermission;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Closures\ClosureWords;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/closures/{closureId}/reopening/new`: lifting a closure (docs/design.md EVT-27, D317), an act's
 * page that is its form, under the record head with Back alone to the closure's page, keeping the place that
 * page was opened from ({@see OpenedFrom::kept()}), and Lift the closure where Save stands. Its form is the
 * reopening announcement's fields as the New announcement form draws them, Ends alone of its moments: Title
 * filled "Open again", Body and Ends empty, Website Everyone, and each transport's ticks
 * ({@see AnnouncementTransports}). It carries the closure's version tag and one idempotency key, which its
 * review carries on to the press that lifts it ({@see ReviewLiftClosure}), and is drawn disabled with the
 * words of {@see ClosurePermission} where the person may not lift it. A closure lifted already goes to its
 * page. The review's Back, a fault the review found in Ends, a refusal, and the dialog that confirms it is the
 * person cancelled, draw it again with what was typed and the key it had.
 */
final readonly class ShowLiftClosure
{
    /** The page's title. */
    public const string TITLE = 'Lift the closure';

    /** The id of the page's form, which the head's button sends. */
    public const string FORM_ID = 'liftClosureForm';

    /** Where Back leads, as words after "Back to". */
    private const string BACK_TO = 'the closure';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  AnnouncementTransports  $transports  The transports, with their ticks.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  ClosurePermission  $permission  Whether the person may lift it.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The closure's page.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $responses,
        private AnnouncementTransports $transports,
        private IdempotencyKeys $keys,
        private ClosurePermission $permission,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with what the last sending of the form left and the place the
     *                            closure's page was opened from in `from`.
     * @param  string  $closureId  The closure's id, from the path.
     */
    public function __invoke(Request $request, string $closureId): Response|RedirectResponse
    {
        $this->access->token();
        $old = $request->old();

        return $this->page($request, $closureId, is_array($old) && $old !== [] ? AnnouncementInput::fromFields($old) : null, null);
    }

    /**
     * The form, with what was typed and ticked, the key it carries and the tag it sends.
     *
     * @param  Request  $request  The request.
     * @param  string  $closureId  The closure's id.
     * @param  ?AnnouncementInput  $typed  What was typed and ticked, kept after a refusal or brought back from
     *                                     the confirm; null for a form opened afresh. Its key is kept where
     *                                     it was brought back, or where a refusal of this form was drawn,
     *                                     since a refused lift is not kept by the server.
     * @param  ?string  $etag  The tag the confirm carried back; null to take it as {@see RecordTags::forForm()} gives it.
     */
    public function page(Request $request, string $closureId, ?AnnouncementInput $typed, ?string $etag): Response|RedirectResponse
    {
        $closure = $this->pool->readClosure($closureId)->answer();
        if ($closure instanceof Refusal) {
            return $this->responses->refusedPage($closure, 'readClosure', self::TITLE);
        }
        $page = $this->urls->route('admin.closures.show', ['closureId' => $closureId, ...OpenedFrom::kept($request)]);
        if ($closure->state === ClosureState::Lifted) {
            return new RedirectResponse($page, 303);
        }
        $refused = $request->session()->get(AdminFeedback::REFUSAL);
        $again = $request->isMethod('POST') || AdminFeedback::formOf(is_array($refused) ? $refused : null) === LiftClosure::FORM
            || $request->session()->get(AdminFeedback::SENT_BACK) === LiftClosure::FORM;
        $keptKey = $typed !== null && preg_match('/^[0-9a-f]{32}$/', $typed->idempotencyKey) === 1 && $again ? $typed->idempotencyKey : null;
        $transports = $this->transports->read();

        return new Response($this->views->make('admin.closures.lift', [
            'closure' => $closure,
            'steps' => Steps::backAlone($page, self::BACK_TO),
            'kept' => OpenedFrom::kept($request),
            'saveWhyOff' => $this->permission->refused('liftClosure'),
            'typed' => $typed ?? AnnouncementInput::fresh(ClosureWords::REOPENING_TITLE, '', AnnouncementWebsiteVisibility::Everyone),
            'transports' => is_array($transports) ? $transports : [],
            'transportsRefused' => is_array($transports) ? null : $transports,
            'idempotencyKey' => $keptKey ?? $this->keys->forForm($request, LiftClosure::FORM),
            'etag' => $etag ?? RecordTags::forForm($request, LiftClosure::FORM, $closure->etag),
        ])->render());
    }
}
