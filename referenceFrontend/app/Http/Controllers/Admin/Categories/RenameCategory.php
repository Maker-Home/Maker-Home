<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Categories;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeCategoryRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/categories/{categoryId}`: rename a category (docs/design.md EVT-29, changeCategory), and go back to the
 * list. The sessions in the category show its new name from then on, as the API keeps it. A refusal
 * goes back to the form with the API's words and the name as it was typed. It goes with the version tag of
 * the category's row as the list drew it ({@see RecordTags}).
 */
final readonly class RenameCategory
{
    /** The form's name on its page. */
    public const string FORM = 'rename';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list and the form's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `name`.
     * @param  string  $categoryId  The category's id, from the path.
     */
    public function __invoke(Request $request, string $categoryId): RedirectResponse
    {
        $form = $this->urls->route('admin.categories.rename', ['categoryId' => $categoryId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeCategory', self::FORM, $form);
        }
        $renamed = $this->api->changeCategory($categoryId, new ChangeCategoryRequest(FormInput::text($request, 'name')), $etag);
        if ($renamed instanceof Refusal) {
            return $this->outcome->refused($request, $renamed, 'changeCategory', self::FORM, $form);
        }

        return $this->outcome->done($request, $this->urls->route('admin.categories.index'), 'Category renamed');
    }
}
