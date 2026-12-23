<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeProfileFieldRequest;
use App\ApiClient\Omitted;
use App\ApiClient\ProfileFieldVisibility;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/profile-fields/{profileFieldKey}`: the Save of a profile field's page, which is its form:
 * its name, who sees a person's value, the website directory's tick and, for a choice type, its choices sent
 * whole (MEM-13).
 *
 * The key and the type are never sent: they do not change. The call is made where any field differs from
 * what the form was drawn with, which hidden fields carry, and then sends them all; a form sent with nothing
 * changed calls nothing. A class that more people see is refused by the API while the field has values
 * (R480), and that refusal, as any, comes back to the page in the API's words with what was chosen. It goes
 * with the version tag of the field the page was drawn with. Each answer leads back to the field's page,
 * keeping the page it was opened from, and acts in place, redrawing its head and its form.
 */
final readonly class ChangeProfileField
{
    /** The form's name on its page. */
    public const string FORM = 'profileFieldChange';

    /** The hidden field of the name the form was drawn with. */
    public const string DRAWN_NAME = 'drawnName';

    /** The hidden field of who sees a person's value, as the form was drawn with it. */
    public const string DRAWN_VISIBILITY = 'drawnVisibility';

    /** The hidden field of the website directory's tick as the form was drawn with it: 1 for ticked. */
    public const string DRAWN_IN_DIRECTORY = 'drawnInWebsiteDirectory';

    /** The hidden field of the choices the form was drawn with, one on each line. */
    public const string DRAWN_CHOICES = 'drawnChoices';

    /**
     * @param  UrlGenerator  $urls  The field's page.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `name`, `visibility`, `inWebsiteDirectory` and, for a choice type, `choices`, beside what it was drawn with.
     * @param  string  $profileFieldKey  The field's key, from the path.
     */
    public function __invoke(Request $request, string $profileFieldKey): RedirectResponse
    {
        $page = $this->urls->route('admin.profileFields.show', ['profileFieldKey' => $profileFieldKey, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeProfileField', self::FORM, $page);
        }
        if (! self::changed($request)) {
            return $this->outcome->done($request, $page, 'Nothing changed');
        }
        $visibility = CreateProfileField::visibility($request);
        if ($visibility === null) {
            return $this->outcome->refused($request, CreateProfileField::unchosen(), 'changeProfileField', self::FORM, $page);
        }
        $changed = $this->api->changeProfileField($profileFieldKey, new ChangeProfileFieldRequest(
            FormInput::text($request, 'name'),
            $visibility,
            FormInput::ticked($request, 'inWebsiteDirectory'),
            FormInput::sent($request, 'choices') !== null ? CreateProfileField::choices($request) : Omitted::Field,
        ), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeProfileField', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, 'Profile field saved');
    }

    /**
     * Whether the form sent differs from what it was drawn with. Fields drawn disabled post nothing: a form
     * that sent no name changes nothing. The name is compared trimmed, and the choices as the call would send
     * them, each trimmed and an empty line left out.
     */
    private static function changed(Request $request): bool
    {
        if (! $request->has('name')) {
            return false;
        }

        return trim(FormInput::text($request, 'name')) !== trim(FormInput::text($request, self::DRAWN_NAME))
            || FormInput::text($request, 'visibility') !== FormInput::text($request, self::DRAWN_VISIBILITY)
            || FormInput::ticked($request, 'inWebsiteDirectory') !== (FormInput::text($request, self::DRAWN_IN_DIRECTORY) === '1')
            || (FormInput::sent($request, 'choices') !== null && CreateProfileField::choices($request) !== array_map(trim(...), FormInput::lines($request, self::DRAWN_CHOICES)));
    }

    /**
     * Who sees a person's value of a field, as its hidden field carries it.
     *
     * @param  ProfileFieldVisibility|string  $visibility  As the API answered it.
     */
    public static function visibilityValue(ProfileFieldVisibility|string $visibility): string
    {
        return $visibility instanceof ProfileFieldVisibility ? $visibility->value : $visibility;
    }
}
