<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeProfileFieldRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/profileFields/{profileFieldKey}`: change a profile field's name, who sees a person's value
 * and the website directory's tick (docs/design.md MEM-13, changeProfileField), and go back to the list.
 * The key is never sent: it does not change. A class that more people see is refused by the API while the
 * field has values (R480), and that refusal, as any, goes back to the form in the API's words with what
 * was chosen. It goes with the version tag of the field as the form drew it ({@see RecordTags}).
 */
final readonly class ChangeProfileField
{
    /** The form's name on its page. */
    public const string FORM = 'profileFieldChange';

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
     * @param  Request  $request  The form, with `name`, `visibility` and `inWebsiteDirectory`.
     * @param  string  $profileFieldKey  The field's key, from the path.
     */
    public function __invoke(Request $request, string $profileFieldKey): RedirectResponse
    {
        $form = $this->urls->route('admin.profileFields.edit', ['profileFieldKey' => $profileFieldKey]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeProfileField', self::FORM, $form);
        }
        $visibility = CreateProfileField::visibility($request);
        if ($visibility === null) {
            return $this->outcome->refused($request, CreateProfileField::unchosen(), 'changeProfileField', self::FORM, $form);
        }
        $changed = $this->api->changeProfileField($profileFieldKey, new ChangeProfileFieldRequest(
            FormInput::text($request, 'name'),
            $visibility,
            FormInput::ticked($request, 'inWebsiteDirectory'),
        ), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeProfileField', self::FORM, $form);
        }

        return $this->outcome->done($request, $this->urls->route('admin.profileFields.index'), 'Saved '.$changed->name.'.');
    }
}
