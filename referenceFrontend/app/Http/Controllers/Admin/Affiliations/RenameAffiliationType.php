<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Affiliations;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeAffiliationTypeRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/affiliationTypes/{affiliationTypeId}`: rename an affiliation type for a lower price (docs/design.md MEM-23, changeAffiliationType),
 * and go back to the list. The affiliations and discounts that name it show its new name from then on. A refusal
 * goes back to the form with the API's words and the name as it was typed. It goes with the version tag of
 * the type's row as the list drew it ({@see RecordTags}).
 */
final readonly class RenameAffiliationType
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
     * @param  string  $affiliationTypeId  The type's id, from the path.
     */
    public function __invoke(Request $request, string $affiliationTypeId): RedirectResponse
    {
        $form = $this->urls->route('admin.affiliationTypes.rename', ['affiliationTypeId' => $affiliationTypeId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeAffiliationType', self::FORM, $form);
        }
        $renamed = $this->api->changeAffiliationType($affiliationTypeId, new ChangeAffiliationTypeRequest(FormInput::text($request, 'name')), $etag);
        if ($renamed instanceof Refusal) {
            return $this->outcome->refused($request, $renamed, 'changeAffiliationType', self::FORM, $form);
        }

        return $this->outcome->done($request, $this->urls->route('admin.affiliationTypes.index'), 'The affiliation type was renamed.');
    }
}
