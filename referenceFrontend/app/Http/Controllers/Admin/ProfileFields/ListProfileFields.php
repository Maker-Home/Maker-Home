<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/profile-fields`: the organization's own profile fields (docs/design.md MEM-13,
 * listProfileFields), by key and paged by the API's cursor, as a table that stacks on a phone, drawn from
 * what the list declares ({@see ProfileFieldList}). The list is public, so anyone signed in reads it here,
 * the fields only admins see included where the API gives them. Each field's name leads to its page with the
 * list's address, so the page steps through the list; New field is drawn disabled for a person the API says
 * does not make fields.
 */
final readonly class ListProfileFields
{
    /** The page's title, and where Back leads from a field's page not opened from the list. */
    public const string TITLE = 'Profile fields';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ProfileFieldList  $fields  The list's call to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's address, which each row carries.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ProfileFieldList $fields,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $list = $this->lists->named(ProfileFieldList::ROUTE, ProfileFieldList::OPERATION);
        // A field the list does not read is left in the address and read as nothing, as the list always read it.
        $query = ListReader::read($list, $request->query->all());
        $fields = $this->fields->page($query);
        if ($fields instanceof Refusal) {
            return $this->pages->refusedPage($fields, 'listProfileFields', self::TITLE);
        }

        return new Response($this->views->make('admin.profileFields.index', [
            'fields' => $fields,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'from' => $this->bars->from($list, $query),
        ])->render());
    }
}
