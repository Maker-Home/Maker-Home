<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\Person;
use App\ApiClient\ProfileField;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /admin/people/new`: a new person's page, with no sign-in (docs/design.md MEM-1, MEM-20, D317): the
 * person's page empty (admin/people/create.blade.php, whose one section is the person's Details section with
 * no person), which the list's New person leads to, with Back alone to the list, Create where Save stands,
 * and no More and no Discard. Its form is sent as a page, and Create leads to the new person's page. Without
 * the permission to make a person its fields and Create are drawn disabled with the kit's sentence
 * ({@see NoPermission}); the API still decides when the form is sent. The form carries an idempotency key
 * ({@see IdempotencyKeys}), the one it last sent where that sending's outcome is not known, so a second
 * press makes no second person (API-4). Beside the form, the Photo card, drawn disabled without the
 * permission to set a photo, and in the form the Guardian group, whose Find a person is drawn disabled
 * without the permission to add a guardian. Where the address names a guardian (the person picked on Find a
 * person with script off, {@see FindNewGuardian}), or the form drawn again after a refusal held one, the person is read for their name and stands in the group;
 * one the read refuses is left out.
 *
 * It asks, as the person's page does, the organization's own fields under Who they are (each field in use,
 * empty, listProfileFields), the Notes card, sent with the person, and, beside the Photo card, the Private
 * photo card ({@see CreatePerson}), each drawn disabled with the kit's sentence where the caller may not set
 * it: the fields without setPersonProfileFields, the note without setPersonNote, and the private photo without
 * setPersonPrivatePhoto. A refused list of the fields is drawn in their place.
 */
final readonly class ShowCreatePerson
{
    /**
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  CurrentPerson  $access  Whether the person may call `createPerson`.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     * @param  ApiClient  $api  The guardian the address names.
     * @param  RefusalsForPeople  $refusals  A refused list of the fields, fit to show.
     * @param  ApiPool  $pool  The request's reads sent together: the organization's fields with the page's own.
     */
    public function __construct(private Factory $views, private IdempotencyKeys $keys, private CurrentPerson $access, private UrlGenerator $urls, private ApiClient $api, private RefusalsForPeople $refusals, private ApiPool $pool) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): View
    {
        $saveWhyOff = $this->access->mayCall('createPerson') ? null : NoPermission::WORDS;
        // The guardian the address names, or the one the form held when it was refused and drawn again.
        $kept = $request->old(CreatePerson::GUARDIAN_FIELD);
        $guardianId = FormInput::query($request, CreatePerson::GUARDIAN_FIELD) ?? (is_string($kept) && $kept !== '' ? $kept : null);
        $guardian = $guardianId === null ? null : $this->api->readPerson($guardianId);

        return $this->views->make('admin.people.create', [
            'steps' => Steps::backAlone($this->urls->route(PeopleList::ROUTE), 'People'),
            'saveWhyOff' => $saveWhyOff,
            'photoWhyOff' => $saveWhyOff ?? ($this->access->mayCall('setPersonPhoto') ? null : NoPermission::WORDS),
            'guardianWhyOff' => $saveWhyOff ?? ($this->access->mayCall('addGuardian') ? null : NoPermission::WORDS),
            'guardian' => $guardian instanceof Person ? new Reference($guardian->id, $guardian->etag, $guardian->displayName) : null,
            'idempotencyKey' => $this->keys->forForm($request, CreatePerson::FORM),
            'ownFields' => $this->ownFields(),
            'ownFieldsWhyOff' => $saveWhyOff ?? ($this->access->mayCall('setPersonProfileFields') ? null : NoPermission::WORDS),
            'noteWhyOff' => $saveWhyOff ?? ($this->access->mayCall('setPersonNote') ? null : NoPermission::WORDS),
            'privatePhotoWhyOff' => $saveWhyOff ?? ($this->access->mayCall('setPersonPrivatePhoto') ? null : NoPermission::WORDS),
        ]);
    }

    /**
     * The organization's fields in use, each empty, in the list's order; none where the caller may not list
     * them; or the list's refusal fit to show.
     *
     * @return list<array{field: ProfileField, value: null}>|ShownRefusal
     */
    private function ownFields(): array|ShownRefusal
    {
        if (! $this->access->mayCall('listProfileFields')) {
            return [];
        }
        $fields = $this->pool->listProfileFields(null, PersonDetailsReader::FIELDS_READ)->answer();
        if ($fields instanceof Refusal) {
            return $this->refusals->forPerson($fields, 'listProfileFields');
        }

        return array_map(static fn (ProfileField $field): array => ['field' => $field, 'value' => null], $fields->items);
    }
}
