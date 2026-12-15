<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\ApiClient\ApiPool;
use App\Http\Controllers\Public\Sessions\JoinSide;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * The page a visitor is shown in place of the sign-in form where a page for members is opened
 * (docs/design.md POR-18, D299), answered by the sign-in door for the routes it names as for members
 * (App\Http\Middleware\RequireSignIn::FOR_MEMBERS), for public/membersOnly.blade.php: titled "For
 * members", one sentence that says it is for members of the organization, by its name where
 * readOrganization gives one, then the two sides of the registration panel as at a session: on the left the
 * side that offers joining ({@see JoinSide}, with the organization's reasons to join and the plans joined
 * online), on the right the frontend's own sign-in, which comes back to the address that was opened.
 * Nothing of the thing opened is read or shown (CNT-2), so the page is the same for an address that names
 * nothing.
 */
final readonly class MembersOnly
{
    /** The page's title. */
    public const string TITLE = 'For members';

    /** What the sentence calls the organization where readOrganization gives no name. */
    private const string NO_NAME = 'the organization';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $organization  The organization's name and its reasons to join.
     * @param  Factory  $views  The page's view.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $organization,
        private Factory $views,
    ) {}

    /**
     * The page, for a visitor who opened the given address.
     *
     * @param  string  $here  The path, with its query, that was opened, which the sign-in comes back to.
     */
    public function respond(string $here): Response
    {
        $read = $this->organization->organization();
        $name = $read !== null && trim($read->name) !== '' ? $read->name : self::NO_NAME;

        return new Response($this->views->make('public.membersOnly', [
            'line' => 'This is for members of '.$name.'.',
            'join' => JoinSide::of($this->pool->listPlans()->answer(), $read?->reasonsToJoin),
            'organizationName' => $this->organization->name(),
            'here' => $here,
        ])->render());
    }
}
