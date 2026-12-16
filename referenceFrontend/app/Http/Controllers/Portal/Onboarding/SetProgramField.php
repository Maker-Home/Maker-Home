<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\EmergencyContactInput;
use App\ApiClient\InstructorEditableField;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\SetPersonProgramFieldsRequest;
use App\ApiClient\SetPersonProgramFieldsRequestProfileFields;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\ProfileFieldInput;
use App\Support\Admin\RecordTags;
use App\Support\Portal\OnboardingFrom;
use App\Support\Sessions\EditableFieldWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /portal/onboarding/{personId}/program-fields`: Confirm or Edit's save on the step of a field the
 * program lists (docs/design.md MEM-22, MEM-13, setPersonProgramFields): sets the one field named
 * ({@see FIELD}, its token) through the program the person's page was opened from ({@see OnboardingFrom}),
 * with the value sent: the date of birth, the emergency contact, or the value of one of the
 * organization's fields, in its type's form ({@see ProfileFieldInput::fromForm()}); a value emptied is sent as null, which removes it. Confirm sends the value on
 * record as it is, which the person's history keeps as a set through the program. Saved, the browser goes
 * to the person's page, which redraws the step; refused, Confirm's refusal goes back to the step and
 * Edit's to its form, in the server's words. Either goes with the version tag of the person it was drawn
 * with ({@see RecordTags}).
 */
final readonly class SetProgramField
{
    /** The form field of the field's token. */
    public const string FIELD = 'field';

    /** The form field that says the press is Confirm, the value on record sent as it is. */
    public const string CONFIRMED = 'confirmed';

    /** The form field of the value of one of the organization's fields: `value[type]` and `value[value]` ({@see ProfileFieldInput}). */
    public const string VALUE = 'value';

    /** The form of Edit, as its refusal names it. */
    public const string EDIT_FORM = 'onboardingProgramField';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The person's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes after the API's answer.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the field's token, its value and whether it is Confirm.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $from = OnboardingFrom::query($request);
        $token = FormInput::text($request, self::FIELD);
        $confirmed = FormInput::text($request, self::CONFIRMED) === '1';
        $page = $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...$from]);
        $backTo = $confirmed ? $page : $this->urls->route('portal.onboarding.programFields.edit', ['personId' => $personId, ...$from, 'field' => $token]);
        $form = $confirmed ? ShowOnboardingPerson::CONFIRM_FORM.$token : self::EDIT_FORM;
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setPersonProgramFields', $form, $backTo);
        }
        $body = $this->body($request, $from[OnboardingFrom::PROGRAM] ?? null, $token);
        $set = $body instanceof Refusal ? $body : $this->api->setPersonProgramFields($personId, $body, $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setPersonProgramFields', $form, $backTo);
        }

        return $this->outcome->done($request, $page, $confirmed ? 'Field confirmed' : 'Field saved');
    }

    /**
     * What the operation takes for the one field named.
     *
     * @param  Request  $request  The form.
     * @param  ?string  $programId  The program the page was opened from; null for none.
     * @param  string  $token  The field's token.
     * @return SetPersonProgramFieldsRequest|Refusal Malformed for a page opened with no program, or a token that names no field the step sets.
     */
    private function body(Request $request, ?string $programId, string $token): SetPersonProgramFieldsRequest|Refusal
    {
        $field = EditableFieldWords::fromToken($token);
        if ($programId === null || $field === null || $field[0] === InstructorEditableField::PrivatePhoto) {
            return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Some of what you entered is not right.', 'The press names no program, or no field the step sets.', [], null, null, null, null, null, null, null, null, null, null, null, null));
        }

        return match ($field[0]) {
            InstructorEditableField::DateOfBirth => new SetPersonProgramFieldsRequest($programId, dateOfBirth: self::orNull(FormInput::text($request, 'dateOfBirth'))),
            InstructorEditableField::EmergencyContact => new SetPersonProgramFieldsRequest($programId, emergencyContact: self::contact($request)),
            default => new SetPersonProgramFieldsRequest($programId, profileFields: [new SetPersonProgramFieldsRequestProfileFields((string) $field[1], ProfileFieldInput::fromForm(FormInput::group($request, self::VALUE)))]),
        };
    }

    /**
     * The emergency contact as typed; null where its name and its phone are both empty, which removes it.
     *
     * @param  Request  $request  The form.
     */
    private static function contact(Request $request): ?EmergencyContactInput
    {
        $typed = FormInput::group($request, 'emergencyContact');
        $part = static fn (string $name): string => is_string($typed[$name] ?? null) ? trim($typed[$name]) : '';
        if ($part('name') === '' && $part('phone') === '') {
            return null;
        }

        return new EmergencyContactInput($part('name'), $part('phone'), $part('relationship') === '' ? Omitted::Field : $part('relationship'));
    }

    /**
     * Text as typed, trimmed; null where it is empty.
     *
     * @param  string  $typed  The text.
     */
    private static function orNull(string $typed): ?string
    {
        $typed = trim($typed);

        return $typed === '' ? null : $typed;
    }
}
