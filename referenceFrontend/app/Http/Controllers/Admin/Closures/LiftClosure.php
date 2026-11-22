<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\ApiClient;
use App\ApiClient\LiftClosureRequest;
use App\ApiClient\Refusal;
use App\ApiClient\ReopeningAnnouncementInput;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /admin/closures/{closureId}/reopening`: lift a closure, with the reopening announcement
 * (liftClosure, docs/design.md EVT-27), from the closure's page, with the form's idempotency key. The
 * server asks a fresh reauthentication, which leads to the dialog over the closure's page; once lifted,
 * the page says so once, and a refusal is shown beside the form in the server's words. It goes with the
 * closure's version tag the form was drawn with ({@see RecordTags}). Until the form takes the
 * announcement's own fields, the announcement typed is posted as the body of a reopening announcement
 * titled "Open again", shown to everyone on the website for seven days and sent nowhere else.
 */
final readonly class LiftClosure
{
    /** The form's name on the closure's page, which its refusal names. */
    public const string FORM = 'liftClosure';

    /** The title of the reopening announcement. */
    private const string TITLE = 'Open again';

    /** How many days the reopening announcement is shown. */
    private const int DAYS_SHOWN = 7;

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The closure's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  ClockInterface  $clock  The frontend's clock, from which the reopening announcement's end is counted.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private ClockInterface $clock,
    ) {}

    /**
     * Lift it.
     *
     * @param  Request  $request  The form, with the announcement.
     * @param  string  $closureId  The closure's id, from the path.
     */
    public function __invoke(Request $request, string $closureId): RedirectResponse
    {
        $page = $this->urls->route('admin.closures.show', ['closureId' => $closureId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'liftClosure', self::FORM, $page);
        }
        $reopening = new ReopeningAnnouncementInput(self::TITLE, FormInput::text($request, 'announcement'), $this->clock->now()->modify('+'.self::DAYS_SHOWN.' days'), AnnouncementWebsiteVisibility::Everyone);
        $lifted = $this->api->liftClosure($closureId, new LiftClosureRequest($reopening), FormInput::text($request, IdempotencyKeys::FIELD), $etag);
        if ($lifted instanceof Refusal) {
            return $this->outcome->refused($request, $lifted, 'liftClosure', self::FORM, $page, ['closureId' => $closureId]);
        }

        return $this->outcome->done($request, $page, 'Closure lifted');
    }
}
