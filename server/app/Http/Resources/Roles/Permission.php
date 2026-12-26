<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission as PermissionKey;
use App\Enums\Catalogue\Relationship;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;

/**
 * One row of the catalogue of permissions, as the API gives it (PRM-1, PRM-14, PRM-15): the row
 * `x-catalogues.permissions` carries for the key. A field that does not apply is left out.
 */
#[Example(['key' => 'access.tool.view', 'area' => 'access', 'group' => 'tools', 'resource' => 'tool', 'action' => 'view', 'words' => 'View tools', 'meaning' => 'See the tools, where they are and who may use them.', 'row' => 'Tools', 'column' => 'view'])]
final readonly class Permission
{
    /**
     * @param  PermissionKey  $key  The permission.
     * @param  Area  $area  Its area.
     * @param  string  $group  The API's group it is drawn in: a tag of the API.
     * @param  ?string  $resource  Its resource; left out for the three that are not a resource and an action.
     * @param  ?string  $action  Its action: view, create, edit, delete or a verb; left out for the same three.
     * @param  ?string  $verb  The verb, where its action is a named one.
     * @param  string  $words  The words a screen shows for it.
     * @param  ?string  $sentence  What a screen says under it, where it says something.
     * @param  string  $meaning  What it allows, in one sentence.
     * @param  ?string  $row  The row of the grid it is drawn on, for a permission a role can be given.
     * @param  ?string  $column  The cell of its row it is drawn in: view, create, edit or delete.
     * @param  ?string  $tick  The extra tick of its row it is drawn on, where it is drawn on one.
     * @param  ?bool  $builtIn  True for a permission the code gives and no admin does; left out otherwise.
     * @param  ?list<BuiltInPermissionHolder>  $builtInFor  Whom a built-in permission belongs to by design, any one of whom holds it.
     * @param  ?bool  $grantedInGoodStanding  True where good standing gives it; left out otherwise.
     * @param  ?list<HoldingLimitType>  $mayBeLimitedTo  The types of record a holding of it may be limited to (PRM-5).
     * @param  ?list<Relationship>  $relationshipsUnder18  Of the relationships a built-in permission belongs to by design, those
     *                                                     that hold only while a person is under 18. Each ends by itself
     *                                                     on the eighteenth birthday where a date of birth is on record.
     */
    public function __construct(
        public PermissionKey $key,
        public Area $area,
        public string $group,
        #[MayBeLeftOut] public ?string $resource,
        #[MayBeLeftOut] public ?string $action,
        #[MayBeLeftOut] public ?string $verb,
        public string $words,
        #[MayBeLeftOut] public ?string $sentence,
        public string $meaning,
        #[MayBeLeftOut] public ?string $row,
        #[MayBeLeftOut] public ?string $column,
        #[MayBeLeftOut] public ?string $tick,
        #[MayBeLeftOut] public ?bool $builtIn,
        #[MayBeLeftOut] public ?array $builtInFor,
        #[MayBeLeftOut] public ?bool $grantedInGoodStanding,
        #[MayBeLeftOut] public ?array $mayBeLimitedTo,
        #[MayBeLeftOut] public ?array $relationshipsUnder18,
    ) {}
}
