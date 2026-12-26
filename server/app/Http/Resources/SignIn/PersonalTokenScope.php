<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\TokenScope;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;

/**
 * One value a person may choose for a personal token as they make it (API-18, API-24):
 * everything they can do, or an entry of the choice, with whether this person could use it now. The words
 * and the other facts of each are its row of `x-catalogues.scopes`.
 */
#[Example(['scope' => 'everything', 'area' => null, 'changes' => true, 'usable' => true, 'meaning' => 'Everything the person can do.'])]
final readonly class PersonalTokenScope
{
    /**
     * @param  TokenScope  $scope  The value.
     * @param  ?Area  $area  The area it is for; null for everything and for the admin work.
     * @param  bool  $changes  Whether it changes what its area holds as well as reading it.
     * @param  bool  $usable  Whether the person could use it now: everything always; an entry for an area where
     *                        some operation it includes is open to them; the admin work where they hold a role.
     *                        One that is not is refused at making.
     * @param  string  $meaning  What it lets a script do.
     */
    public function __construct(
        public TokenScope $scope,
        public ?Area $area,
        public bool $changes,
        #[Derived] public bool $usable,
        public string $meaning,
    ) {}
}
