<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateProfileFieldRequest;
use App\ApiClient\Omitted;
use App\ApiClient\ProfileFieldType;
use App\ApiClient\ProfileFieldVisibility;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\ProfileFieldInput;
use App\Support\Admin\ProfileFieldWords;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/profile-fields/new`: the Create of New profile field ({@see ShowCreateProfileField}): make a
 * profile field (docs/design.md MEM-13, createProfileField) from its name, key, type, who sees a person's
 * value and the website directory's tick, with its choices, one per line, each trimmed and an empty line left
 * out, for a choice type alone, and go on to the new field's page. The form carries the idempotency key its
 * page drew, so a second press, or a press again after an answer whose outcome is not known, makes no second
 * field (API-4, R64). A refusal goes back to the page with the API's words and what was typed; a form sent
 * with no type it offers, or no choice of who sees the field, is refused here, on that field, since the API
 * is not sent a field without one.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class CreateProfileField
{
    /** The form's name on its page. */
    public const string FORM = 'profileField';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The new field's page and the form's page.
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
     * @param  Request  $request  The form, with `name`, `key`, `type`, `choices`, `visibility`, `inWebsiteDirectory` and the idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $form = $this->urls->route('admin.profileFields.create');
        $type = ProfileFieldType::tryFrom(FormInput::text($request, 'type'));
        if ($type === null) {
            return $this->outcome->refused($request, self::unchosen('type', ProfileFieldWords::CHOOSE_TYPE), 'createProfileField', self::FORM, $form);
        }
        $visibility = self::visibility($request);
        if ($visibility === null) {
            return $this->outcome->refused($request, self::unchosen(), 'createProfileField', self::FORM, $form);
        }
        $made = $this->api->createProfileField(new CreateProfileFieldRequest(
            FormInput::text($request, 'key'),
            FormInput::text($request, 'name'),
            $type,
            $visibility,
            in_array($type, ProfileFieldInput::WITH_CHOICES, true) ? self::choices($request) : Omitted::Field,
            FormInput::ticked($request, 'inWebsiteDirectory'),
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createProfileField', self::FORM, $form);
        }

        return $this->outcome->to($this->urls->route('admin.profileFields.show', ['profileFieldKey' => $made->key]));
    }

    /**
     * Who sees a person's value, as the form's Visible to chose it.
     *
     * @param  Request  $request  The form, with `visibility`.
     * @return ?ProfileFieldVisibility Null where nothing, or no choice the form offers, was sent.
     */
    public static function visibility(Request $request): ?ProfileFieldVisibility
    {
        return ProfileFieldVisibility::tryFrom(FormInput::text($request, 'visibility'));
    }

    /**
     * A field's choices, as the form's Choices holds them: one per line, each trimmed, an empty line left out.
     *
     * @param  Request  $request  The form, with `choices`.
     * @return list<string>
     */
    public static function choices(Request $request): array
    {
        return array_map(trim(...), FormInput::lines($request, 'choices'));
    }

    /**
     * The refusal of a form sent with no choice of a field the API is never sent without, drawn on that
     * field: by default Visible to.
     *
     * @param  string  $field  The field not chosen.
     * @param  string  $words  What is drawn on it.
     */
    public static function unchosen(string $field = 'visibility', string $words = ProfileFieldWords::CHOOSE_VISIBILITY): Refusal
    {
        return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Some of what you entered is not right.', 'The frontend could not send the field: no '.$field.' was chosen.',
            [$field => $words], null, null, null, null, null, null, null, null, null, null, null, null));
    }
}
