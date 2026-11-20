<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\Person;
use App\ApiClient\ProfileField;
use App\ApiClient\ProfileFieldVisibility;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\RecordTags;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/profile/fields/edit`: the form that sets the person's values of the fields the
 * organization defines for itself (docs/design.md MEM-13, `listProfileFields`, `readPerson`), a form's own
 * page, which the profile opens in a modal over itself. One text field for each field in use whose value
 * a person sees of themselves, those seen wherever their name is and those seen as their contact details
 * are, never the fields admins keep for their own work; each starts from the value on record. Two calls.
 * With no such field the page says there is nothing more to fill in.
 */
final readonly class ShowFieldsForm
{
    /** The page's title. */
    public const string TITLE = 'More about you';

    /** How many fields are read: one page, which holds every one in use. */
    public const int FIELDS_READ = 100;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose values they are.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  The profile and where the form is sent.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $fields = $this->api->listProfileFields(null, self::FIELDS_READ);
        if ($fields instanceof Refusal) {
            return $this->answers->refusedPage($fields, 'listProfileFields', self::TITLE);
        }

        return new Response($this->views->make('portal.profile.fields', [
            'fields' => self::fieldsOfTheirOwn($fields->items),
            'values' => self::values($record),
            'etag' => RecordTags::forForm($request, SetFields::FORM, $record->etag),
            'action' => $this->urls->route('portal.profile.fields.update'),
            'back' => $this->urls->route('portal.profile'),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }

    /**
     * The fields whose value a person sees of themselves, in the list's order.
     *
     * @param  list<ProfileField>  $fields  The fields in use.
     * @return list<ProfileField>
     */
    public static function fieldsOfTheirOwn(array $fields): array
    {
        return array_values(array_filter($fields, static fn (ProfileField $field): bool => $field->visibility === ProfileFieldVisibility::Name || $field->visibility === ProfileFieldVisibility::Profile));
    }

    /**
     * The person's values on record, by the field's key.
     *
     * @param  Person  $record  Their own record.
     * @return array<string, string>
     */
    public static function values(Person $record): array
    {
        $values = [];
        foreach ([...($record->nameFields ?? []), ...($record->profileFields ?? [])] as $value) {
            $values[$value->fieldKey] = $value->value;
        }

        return $values;
    }
}
