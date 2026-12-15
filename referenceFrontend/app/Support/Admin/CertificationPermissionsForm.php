<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\GrantedWithin;
use App\Support\Admin\Permissions\PermissionGrid;
use App\Support\Admin\Permissions\PermissionsShown;
use App\Support\Admin\Roles\RoleForm;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The form of what a certification carries (docs/design.md PRM-3, PRM-5, CERT-2), as its two steps read
 * it: the single permissions ticked, as a role's form sends them ({@see RoleForm}), and where they reach.
 * A form that does not hold a reach this frontend knows is refused here with nothing sent. On a
 * certification's page the group is a part of the page's one form, which draws beside it what it was drawn
 * with ({@see WITHIN_DRAWN}, {@see PERMISSIONS_DRAWN}), so a save sends it only where it changed ({@see changed()}).
 * Its refusals, and the key its save sends, go by the page's one form (CreateCertification::FORM).
 */
final readonly class CertificationPermissionsForm
{
    /** The form's field that holds where the permissions reach. */
    public const string WITHIN = 'within';

    /** The hidden field of where the permissions reach as the page drew it, which says the page drew the group. */
    public const string WITHIN_DRAWN = 'withinDrawn';

    /** The hidden fields of the permissions the page drew as carried. */
    public const string PERMISSIONS_DRAWN = 'permissionsDrawn';

    /**
     * @param  list<string>  $permissions  The single permissions ticked, each once.
     * @param  GrantedWithin  $within  Where they reach.
     * @param  list<string>  $dropped  The permissions ticked that the reach can't carry, left out ({@see withinReach()}).
     */
    private function __construct(
        public array $permissions,
        public GrantedWithin $within,
        public array $dropped = [],
    ) {}

    /**
     * The same form with only what its reach can carry: within an area or a program, a permission that can't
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
     * a program, those that may be limited to that type; everywhere, all.
     *
     * @param  PermissionGrid  $grid  The catalogue.
     * @param  list<string>  $permissions  The permissions it holds or is sent.
     * @param  GrantedWithin|string|null  $within  Its reach, as answered or sent.
     * @return list<string>
     */
    public static function carried(PermissionGrid $grid, array $permissions, GrantedWithin|string|null $within): array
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
        $within = GrantedWithin::tryFrom(FormInput::text($request, self::WITHIN));
        if ($within === null) {
            return new ShownRefusal('invalidArgument', 'Choose where the permissions reach.', [self::WITHIN => 'Choose one.']);
        }

        return new self(RoleForm::permissions($request), $within);
    }

    /**
     * Whether what a certification's page sent of what it carries differs from what the page drew: its reach,
     * or the set of its permissions, in any order. False where the page drew no such group, or drew it
     * closed, so it sent nothing of it.
     *
     * @param  Request  $request  The page's form.
     */
    public static function changed(Request $request): bool
    {
        $drawn = $request->request->get(self::WITHIN_DRAWN);
        if (! is_string($drawn)) {
            return false;
        }
        $sent = RoleForm::permissions($request);
        $was = array_values(array_unique(array_filter(FormInput::values($request, self::PERMISSIONS_DRAWN), static fn (string $key): bool => $key !== '')));
        sort($sent);
        sort($was);

        return FormInput::text($request, self::WITHIN) !== $drawn || $sent !== $was;
    }

    /**
     * What the permissions component is limited to for a reach: the type of record for its area or its
     * program, and everywhere for a reach not limited; everywhere where the reach is not known.
     *
     * @param  GrantedWithin|string|null  $within  The reach, as answered or sent.
     */
    public static function limitedTo(GrantedWithin|string|null $within): string
    {
        $known = $within instanceof GrantedWithin ? $within : GrantedWithin::tryFrom($within ?? '');

        return match ($known) {
            GrantedWithin::Area => 'area',
            GrantedWithin::Program => 'program',
            default => PermissionsShown::EVERYWHERE,
        };
    }
}
