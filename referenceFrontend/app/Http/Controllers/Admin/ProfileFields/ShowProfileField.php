<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/profile-fields/{profileFieldKey}`: one profile field's page, which is its form (docs/design.md
 * MEM-13, ADM-1, D317), under its head, drawn from the field as the API's list answers it, since the API
 * reads no single field ({@see ProfileFieldOnList}). Opened from the list of fields, whose address its link
 * carries ({@see ProfileFieldList}), it steps through that list (readProfileFieldNeighbors); opened from
 * another page of the admin screens, Back alone leads there ({@see OpenedFrom}); opened any other way, Back
 * alone leads to Profile fields. A field on no page of the list, a deleted one, one the list does not give the
 * person or a key that names none, is the not-found page.
 *
 * Its one section holds its own fields, open and filled in, which the head's Save sends
 * ({@see ChangeProfileField}): its name, its choices for a choice type, who sees a person's value and the
 * website directory's tick; its key, its type and how many people have a value are text, since they do not
 * change here. A person who may not change fields sees them and Save disabled with the kit's words. More
 * holds Delete, drawn disabled with the kit's words where the person may not make its call.
 */
final readonly class ShowProfileField
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'profileFieldForm';

    /** The head of the page, a part of it. */
    public const string HEAD = 'profileFieldHead';

    /** The part that holds the form. */
    public const string FORM_PART = 'profileFieldDetails';

    /** The parts Save and Discard redraw: the head, with its name and Delete's tag, and the part that holds the form. */
    public const string DETAILS = self::HEAD.' '.self::FORM_PART;

    /**
     * @param  ProfileFieldOnList  $fields  Finds the field.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  CurrentPerson  $person  Whether the person may change fields.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list of fields.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ProfileFieldOnList $fields,
        private AdminResponses $pages,
        private CurrentPerson $person,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and what the last sending of the form left.
     * @param  string  $profileFieldKey  The field's key, from the path.
     *
     * @throws NotFoundHttpException When no page of the list holds the field.
     */
    public function __invoke(Request $request, string $profileFieldKey): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->person->token();
        $field = $this->fields->find($profileFieldKey);
        if ($field instanceof Refusal) {
            return $this->pages->refusedPage($field, 'listProfileFields', ListProfileFields::TITLE);
        }
        if ($field === null) {
            throw new NotFoundHttpException;
        }
        $mayChange = $this->person->mayCall('changeProfileField');

        return new Response($this->views->make('admin.profileFields.show', [
            'field' => $field,
            'fieldsOpen' => $mayChange,
            'saveWhyOff' => $mayChange ? null : NoPermission::WORDS,
            'etag' => RecordTags::forForm($request, ChangeProfileField::FORM, $field->etag),
            // The neighbors are read once the field is found, and only where the list of fields opened it.
            'steps' => $this->stepping->steps($request, ProfileFieldList::ROUTE, ProfileFieldList::OPERATION, $field->key, 'admin.profileFields.show', 'profileFieldKey')
                ?? OpenedFrom::backAlone($request, $this->urls->route(ProfileFieldList::ROUTE), ListProfileFields::TITLE),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }
}
