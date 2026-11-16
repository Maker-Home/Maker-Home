<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Directory;

use App\ApiClient\ApiClient;
use App\ApiClient\Person;
use App\ApiClient\ProfileField;
use App\ApiClient\ProfileFieldValue;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/directory/listing/edit`: the form that chooses whether the person is in the directory and
 * what of them it shows (docs/design.md POR-14, DIR-1, `readDirectoryListing`), a form's own page, which
 * the directory opens in a modal over itself. A box to be listed, which shows the name, and one for each
 * thing that may show: the photo, the email address, the certifications, and each value of the
 * organization's own fields that the person has and that the organization offers in the directory. Those
 * are named by the fields' list (`listProfileFields`) and the values by the person's own record
 * (`readPerson`). Three calls.
 */
final readonly class ShowListingForm
{
    /** The page's title. */
    public const string TITLE = 'Your directory listing';

    /** How many of the organization's fields are read: one page, which holds every one in use. */
    public const int FIELDS_READ = 100;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose listing it is.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  The directory and where the form is sent.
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
     */
    public function __invoke(): Response
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $listing = $this->api->readDirectoryListing($record->id);
        if ($listing instanceof Refusal) {
            return $this->answers->refusedPage($listing, 'readDirectoryListing', self::TITLE);
        }
        $fields = $this->api->listProfileFields(null, self::FIELDS_READ);

        return new Response($this->views->make('portal.directory.listing', [
            'listing' => $listing,
            'offered' => $fields instanceof Refusal ? [] : self::offered($fields->items, $record),
            'action' => $this->urls->route('portal.directory.listing.change'),
            'back' => $this->urls->route('portal.directory'),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }

    /**
     * The values the person may choose to show: each of theirs whose field the organization offers in
     * the directory, in the fields' order.
     *
     * @param  list<ProfileField>  $fields  The fields in use.
     * @param  Person  $record  The person's own record, with their values.
     * @return list<ProfileFieldValue>
     */
    public static function offered(array $fields, Person $record): array
    {
        $values = [];
        foreach ([...($record->nameFields ?? []), ...($record->profileFields ?? [])] as $value) {
            $values[$value->fieldKey] = $value;
        }
        $offered = [];
        foreach ($fields as $field) {
            if ($field->inDirectory && isset($values[$field->key]) && $values[$field->key]->value !== '') {
                $offered[] = $values[$field->key];
            }
        }

        return $offered;
    }
}
