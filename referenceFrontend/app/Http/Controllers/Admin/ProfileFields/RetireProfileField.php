<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\ProfileFieldWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/profileFields/{profileFieldKey}`: delete a profile field (docs/design.md MEM-13,
 * retireProfileField), sent from the "are you sure" box of its row, and go back to the list, which no
 * longer shows it. Every person's value of it goes with it, and the list says how many (R480). The box
 * carries the field's name as the list drew it, for that sentence alone. A refusal is shown at the top of
 * the list, inside it, in the API's words. It goes with the version tag of the field's row as the list
 * drew it ({@see RecordTags}).
 */
final readonly class RetireProfileField
{
    /** The name its refusal carries, which the list draws inside itself. */
    public const string FORM = 'retireProfileField';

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
     * @param  Request  $request  The box's form, with the field's `name`.
     * @param  string  $profileFieldKey  The field's key, from the path.
     */
    public function __invoke(Request $request, string $profileFieldKey): RedirectResponse
    {
        $list = $this->urls->route('admin.profileFields.index');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'retireProfileField', self::FORM, $list);
        }
        $retired = $this->api->retireProfileField($profileFieldKey, $etag);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireProfileField', self::FORM, $list, ['profileFieldKey' => $profileFieldKey]);
        }

        return $this->answers->done($list, ProfileFieldWords::deleted(FormInput::text($request, 'name'), $retired->valuesRemoved));
    }
}
