<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Categories;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/categories/{categoryId}`: retire a category, sent from the "are you sure" box of its row,
 * and go back to the list, without it (EVT-29).
 *
 * The sessions in the category keep it, and it is offered to no new session, as the API keeps it. A refusal
 * is shown at the top of the list, inside it, in the API's words. It goes with the version tag of the
 * category's row as the list drew it.
 */
final readonly class RetireCategory
{
    /** The name its refusal carries, which the list draws inside itself. */
    public const string FORM = 'retireCategory';

    /**
     * @param  UrlGenerator  $urls  The list.
     * @param  FormOutcome  $outcome  Back to the list with a refusal, named for the list.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminResponses $responses,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  string  $categoryId  The category's id, from the path.
     */
    public function __invoke(Request $request, string $categoryId): RedirectResponse
    {
        $list = $this->urls->route('admin.categories.index');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'retireCategory', self::FORM, $list);
        }
        $retired = $this->api->retireCategory($categoryId, $etag);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireCategory', self::FORM, $list, ['categoryId' => $categoryId]);
        }

        return $this->responses->shown($this->urls->route('admin.categories.index'), 'categoriesList');
    }
}
