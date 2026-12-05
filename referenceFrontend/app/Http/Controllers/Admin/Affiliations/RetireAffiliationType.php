<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Affiliations;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/affiliationTypes/{affiliationTypeId}`: retire an affiliation type for a lower price (docs/design.md MEM-23,
 * retireAffiliationType), sent from the "are you sure" box of its row, and go back to the list, which shows it
 * greyed. The affiliations and discounts that name it keep it, and it is offered to no new affiliation or discount. A
 * refusal is shown at the top of the list, inside it, in the API's words. It goes with the version tag of
 * the type's row as the list drew it ({@see RecordTags}).
 */
final readonly class RetireAffiliationType
{
    /** The name its refusal carries, which the list draws inside itself. */
    public const string FORM = 'retireAffiliationType';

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
     * @param  string  $affiliationTypeId  The type's id, from the path.
     */
    public function __invoke(Request $request, string $affiliationTypeId): RedirectResponse
    {
        $list = $this->urls->route('admin.affiliationTypes.index');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'retireAffiliationType', self::FORM, $list);
        }
        $retired = $this->api->retireAffiliationType($affiliationTypeId, $etag);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireAffiliationType', self::FORM, $list, ['affiliationTypeId' => $affiliationTypeId]);
        }

        return $this->answers->done($this->urls->route('admin.affiliationTypes.index'), 'The affiliation type was retired. Affiliations and discounts that name it keep it.');
    }
}
