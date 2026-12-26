<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;

/**
 * One holder of a built-in permission, as a row of the catalogue of permissions names it (PRM-15):
 * a relationship, a member in good standing or any signed-in person, by its name; or a pair of relationships that
 * must hold at once, one to each path parameter's record, with the words a screen shows for it.
 */
#[Example(['name' => 'own'])]
final readonly class BuiltInPermissionHolder
{
    /**
     * @param  ?string  $name  The relationship or the holder, by its name; left out for a pair.
     * @param  ?array<string, string>  $forEach  For a pair, the relationship to each path parameter's record, by the parameter.
     * @param  ?string  $title  For a pair, the words a screen shows for it.
     */
    public function __construct(
        #[MayBeLeftOut] public ?string $name,
        #[MayBeLeftOut] public ?array $forEach,
        #[MayBeLeftOut] public ?string $title,
    ) {}
}
