<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\GivenWithin;
use App\Support\Admin\Permissions\PermissionGrid;
use App\Support\Admin\Permissions\PermissionsShown;
use App\Support\Admin\Roles\RoleForm;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The form of what a certification carries (docs/design.md PRM-3, PRM-5, CERT-2), as its two steps read
 * it: the single permissions ticked, as a role's form sends them ({@see RoleForm}), and where they reach.
 * A form that does not hold a reach this frontend knows is refused here with nothing sent. The form's
 * refusal and its idempotency key go by {@see FORM}.
 */
final readonly class CertificationPermissionsForm
{
    /** The form's name on its page, as its refusal and its idempotency key name it. */
    public const string FORM = 'certificationPermissions';

    /** The form's field that holds where the permissions reach. */
    public const string WITHIN = 'within';

    /**
     * @param  list<string>  $permissions  The single permissions ticked, each once.
     * @param  GivenWithin  $within  Where they reach.
     * @param  list<string>  $dropped  The permissions ticked that the reach can't carry, left out ({@see withinReach()}).
     */
    private function __construct(
        public array $permissions,
        public GivenWithin $within,
        public array $dropped = [],
    ) {}

    /**
     * The same form with only what its reach can carry: within an area or a course, a permission that can't
     * be limited to that type gives nothing there, so it is left out of what is sent and stored, and named
     * among what was dropped, which the review says. Everywhere carries all.
     *
     * @param  PermissionGrid  $grid  The catalogue, which says what may be limited to each type.
     */
    public function withinReach(PermissionGrid $grid): self
    {
        $kept = self::carried($grid, $this->permissions, $this->within);

        return new self($kept, $this->within, array_values(array_diff($this->permissions, $kept)));
    }

    /**
     * Of a certification's permissions, those its reach carries, which are all it gives: within an area or
     * a course, those that may be limited to that type; everywhere, all.
     *
     * @param  PermissionGrid  $grid  The catalogue.
     * @param  list<string>  $permissions  The permissions it holds or is sent.
     * @param  GivenWithin|string|null  $within  Its reach, as answered or sent.
     * @return list<string>
     */
    public static function carried(PermissionGrid $grid, array $permissions, GivenWithin|string|null $within): array
    {
        $type = self::limitedTo($within);
        if ($type === PermissionsShown::EVERYWHERE) {
            return $permissions;
        }
        $reached = $grid->limitedTo($type);

        return array_values(array_filter($permissions, static fn (string $key): bool => in_array($key, $reached, true)));
    }

    /**
     * What the form sent, or the refusal of a form that cannot be sent.
     *
     * @param  Request  $request  The form.
     */
    public static function read(Request $request): self|ShownRefusal
    {
        $within = GivenWithin::tryFrom(FormInput::text($request, self::WITHIN));
        if ($within === null) {
            return new ShownRefusal('malformed', 'Choose where the permissions reach.', [self::WITHIN => 'Choose one.']);
        }

        return new self(RoleForm::permissions($request), $within);
    }

    /**
     * What the permissions component is limited to for a reach: the type of record for its area or its
     * course, and everywhere for a reach not limited; everywhere where the reach is not known.
     *
     * @param  GivenWithin|string|null  $within  The reach, as answered or sent.
     */
    public static function limitedTo(GivenWithin|string|null $within): string
    {
        $known = $within instanceof GivenWithin ? $within : GivenWithin::tryFrom($within ?? '');

        return match ($known) {
            GivenWithin::Area => 'area',
            GivenWithin::Course => 'course',
            default => PermissionsShown::EVERYWHERE,
        };
    }
}
