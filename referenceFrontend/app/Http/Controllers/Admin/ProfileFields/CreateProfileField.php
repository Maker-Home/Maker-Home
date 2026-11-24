<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateProfileFieldRequest;
use App\ApiClient\ProfileFieldVisibility;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\ProfileFieldWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/profileFields`: make a profile field (docs/design.md MEM-13, createProfileField) from its
 * name, key, who sees a person's value and the website directory's tick, and go back to the list, which
 * shows it. The form carries the idempotency key its page drew, so a second press, or a press again after
 * an answer whose outcome is not known, makes no second field (API-4, R64). A refusal goes back to the
 * form with the API's words and what was typed; a form sent with no choice of who sees the field is
 * refused here, on that choice, since the API is not sent a field without one.
 */
final readonly class CreateProfileField
{
    /** The form's name on its page. */
    public const string FORM = 'profileField';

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
     * @param  Request  $request  The form, with `name`, `key`, `visibility`, `inWebsiteDirectory` and the idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $form = $this->urls->route('admin.profileFields.create');
        $visibility = self::visibility($request);
        if ($visibility === null) {
            return $this->outcome->refused($request, self::unchosen(), 'createProfileField', self::FORM, $form);
        }
        $made = $this->api->createProfileField(new CreateProfileFieldRequest(
            FormInput::text($request, 'key'),
            FormInput::text($request, 'name'),
            $visibility,
            FormInput::ticked($request, 'inWebsiteDirectory'),
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createProfileField', self::FORM, $form);
        }

        return $this->outcome->done($request, $this->urls->route('admin.profileFields.index'), 'Created '.$made->name.'.');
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
     * The refusal of a form sent with no choice of who sees the field, drawn on Visible to.
     */
    public static function unchosen(): Refusal
    {
        return new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Some of what you entered is not right.', 'The frontend could not send the field: no visibility was chosen.',
            ['visibility' => ProfileFieldWords::CHOOSE_VISIBILITY], null, null, null, null, null, null, null, null, null, null, null, null));
    }
}
