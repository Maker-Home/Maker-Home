<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiPool;
use App\ApiClient\InstructorEditableField;
use App\ApiClient\ProfileField;
use App\ApiClient\ProfileFieldValue;
use App\ApiClient\ProfileFieldVisibility;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\ProfileFieldInput;
use App\Support\Admin\RecordTags;
use App\Support\Portal\OnboardingFrom;
use App\Support\Sessions\EditableFieldWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/onboarding/{personId}/program-fields/{field}/edit`: Edit, on the step of a field the program
 * lists (docs/design.md MEM-22, MEM-13), a form's own page that the person's page opens in the modal,
 * made for a phone: the profile's own inputs for the field, the date of birth, the emergency contact or
 * one of the organization's fields, each starting from the value on record (`readPerson`), and Save,
 * which sets it through the program ({@see SetProgramField}). A field of the organization's is drawn by its
 * type (`admin.shared.profileFieldInput`), from the fields in use (`listProfileFields`), which are always
 * read for it, and named by the person's value of it, or by the fields in use where they have none. Where
 * the list does not hold the field, as it leaves out the fields admins keep from a caller who does not see
 * them of every person, the field is drawn from the person's value: its type, and the choices they hold.
 * The form carries the person's version tag as this page read it ({@see RecordTags}).
 */
final readonly class ShowProgramField
{
    /** The most of the organization's fields read: the largest page the API gives. */
    private const int PROFILE_FIELDS = 100;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the person cannot be read.
     * @param  UrlGenerator  $urls  The person's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalResponses $responses,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose address says where the person's page was opened from.
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $field  The field's token, from the path.
     *
     * @throws NotFoundHttpException For a token that names no field this form edits.
     */
    public function __invoke(Request $request, string $personId, string $field): Response
    {
        $named = EditableFieldWords::fromToken($field);
        if ($named === null || $named[0] === InstructorEditableField::PrivatePhoto) {
            throw new NotFoundHttpException('No such field.');
        }
        $person = $this->pool->readPerson($personId)->answer();
        if ($person instanceof Refusal) {
            return $this->responses->refusedPage($person, 'readPerson', EditableFieldWords::name($field, []));
        }
        $value = null;
        $definition = null;
        $title = EditableFieldWords::name($field, []);
        if ($named[0] === InstructorEditableField::ProfileField) {
            foreach ([...($person->profileFields ?? []), ...($person->adminFields ?? [])] as $given) {
                if ($given->fieldKey === $named[1]) {
                    $value = $given;
                }
            }
            $fields = $this->pool->listProfileFields(null, self::PROFILE_FIELDS)->answer();
            if ($fields instanceof Refusal) {
                return $this->responses->refusedPage($fields, 'listProfileFields', $value->name ?? $title);
            }
            foreach ($fields->items as $listed) {
                $definition = $listed->key === $named[1] ? $listed : $definition;
            }
            $title = $value !== null ? $value->name : EditableFieldWords::name($field, EditableFieldWords::choices($fields->items));
            $definition ??= $value !== null ? self::fromValue($value) : null;
            if ($definition === null) {
                throw new NotFoundHttpException('No such field.');
            }
        }
        $from = OnboardingFrom::query($request);

        return new Response($this->views->make('portal.onboarding.programField', [
            'title' => $title,
            'field' => $field,
            'type' => $named[0],
            'person' => $person,
            'etag' => RecordTags::forForm($request, SetProgramField::EDIT_FORM, $person->etag),
            'definition' => $definition,
            'value' => $value?->value,
            'back' => $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...$from]),
            'action' => $this->urls->route('portal.onboarding.programFields.set', ['personId' => $personId, ...$from]),
        ])->render());
    }

    /**
     * A field the list does not hold, drawn from the person's value of it: its name and type, and as its
     * choices those the person holds.
     *
     * @param  ProfileFieldValue  $value  The person's value, as the read gave it.
     */
    private static function fromValue(ProfileFieldValue $value): ProfileField
    {
        // The list gives no moments for a field it does not hold, and nothing draws them.
        $never = new \DateTimeImmutable('@0');
        $type = ProfileFieldInput::typeOf($value->type);
        $held = ProfileFieldInput::listOf(is_array($value->value) ? $value->value : [$value->value]);

        return new ProfileField($value->fieldKey, '', $value->name, $type, in_array($type, ProfileFieldInput::WITH_CHOICES, true) ? $held : null, ProfileFieldVisibility::Admin, false, null, $never, $never);
    }
}
