<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission as PermissionKey;
use App\Enums\Catalogue\Relationship;
use App\Enums\Permissions\CatalogueLevel;

/**
 * One row of the catalogue of permissions, as the API gives it (docs/design.md PRM-1, PRM-2, PRM-14,
 * PRM-15): the row `x-catalogues.permissions` carries for the key.
 */
final readonly class Permission
{
    /**
     * @param  PermissionKey  $key  The permission.
     * @param  Area  $area  Its area.
     * @param  CatalogueLevel  $level  Its level, or that it stands apart, or none.
     * @param  list<Relationship>  $relationships  The relationships to a record through which a person holds it for that record.
     * @param  list<Relationship>  $relationshipsUnder18  Those of the relationships that hold only while a person is not known to be an adult. Each ends by itself on the eighteenth birthday where a date of birth is on record; one whose meaning says it also holds with no date of birth on record, householdUnder18, holds until one is recorded that shows the person is 18 or over.
     * @param  bool  $personOnly  Whether only a person signed in may hold it, never a key alone.
     * @param  bool  $readsPersonalData  Whether holding it lets the holder read personal data.
     * @param  string  $meaning  What it allows.
     */
    public function __construct(
        public PermissionKey $key,
        public Area $area,
        public CatalogueLevel $level,
        public array $relationships,
        public array $relationshipsUnder18,
        public bool $personOnly,
        public bool $readsPersonalData,
        public string $meaning,
    ) {}
}
