<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\EventCategories;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/eventCategories/{eventCategoryId}`: retire a category (docs/design.md EVT-29, retireEventCategory), sent from the "are
 * you sure" box of its row, and go back to the list, which no longer shows it. The events in the category
 * keep it, and it is offered to no new event, as the API keeps it. A refusal is shown at the
 * top of the list, inside it, in the API's words. It goes with the version tag of the category's row as the
 * list drew it ({@see RecordTags}).
 */
final readonly class RetireEventCategory
{
    /** The name its refusal carries, which the list draws inside itself. */
    public const string FORM = 'retireEventCategory';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list.
     * @param  AdminAnswers  $answers  Where the browser goes next.
     * @param  FormOutcome  $outcome  Back to the list with a refusal, named for the list.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminAnswers $answers,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form.
     * @param  string  $eventCategoryId  The category's id, from the path.
     */
    public function __invoke(Request $request, string $eventCategoryId): RedirectResponse
    {
        $list = $this->urls->route('admin.eventCategories.index');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'retireEventCategory', self::FORM, $list);
        }
        $retired = $this->api->retireEventCategory($eventCategoryId, $etag);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireEventCategory', self::FORM, $list, ['eventCategoryId' => $eventCategoryId]);
        }

        return $this->answers->done($this->urls->route('admin.eventCategories.index'), 'The category was deleted. Events in it keep it.');
    }
}
