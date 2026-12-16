<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/profile-fields/new`: New profile field (docs/design.md MEM-13, D317), a new record's page that is
 * its form, under the record head with Back alone to Profile fields: its name, its key, its type, its choices
 * for a choice type, who sees a person's value and whether a member may show it in the website directory.
 * Where the person may not make a field, its fields and Create are drawn disabled with the kit's words. The
 * form carries an idempotency key ({@see IdempotencyKeys}), the one it last sent where that sending's outcome
 * is not known, so a second press makes no second field (API-4).
 */
final readonly class ShowCreateProfileField
{
    /** The page's title. */
    public const string TITLE = 'New profile field';

    /** The id of the page's form, which the head's Create sends. */
    public const string FORM_ID = 'profileFieldNewForm';

    /**
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  CurrentPerson  $person  Whether the person may make a field.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     */
    public function __construct(
        private Factory $views,
        private IdempotencyKeys $keys,
        private CurrentPerson $person,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): Response
    {
        return new Response($this->views->make('admin.profileFields.new', [
            'idempotencyKey' => $this->keys->forForm($request, CreateProfileField::FORM),
            'steps' => Steps::backAlone($this->urls->route(ProfileFieldList::ROUTE), ListProfileFields::TITLE),
            'saveWhyOff' => $this->person->mayCall('createProfileField') ? null : NoPermission::WORDS,
        ])->render());
    }
}
