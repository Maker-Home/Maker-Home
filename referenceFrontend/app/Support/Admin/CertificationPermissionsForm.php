<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\GivenWithin;
use App\ApiClient\RoleLevelsInput;
use App\Support\Admin\Roles\RoleForm;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The form of what a certification carries (docs/design.md PRM-3, PRM-5, CERT-2), as its two steps read
 * it: a level in each area and the extra permissions, as a role's form sends them ({@see RoleForm}), and
 * where they reach. A form that does not hold a level for each area, or a reach this frontend knows, is
 * refused here with nothing sent. The form's refusal and its idempotency key go by {@see FORM}.
 */
final readonly class CertificationPermissionsForm
{
    /** The form's name on its page, as its refusal and its idempotency key name it. */
    public const string FORM = 'certificationPermissions';

    /** The form's field that holds where the permissions reach. */
    public const string WITHIN = 'within';

    /**
     * @param  RoleLevelsInput  $levels  The level in each area.
     * @param  list<string>  $apart  The extra permissions ticked, each once.
     * @param  GivenWithin  $within  Where they reach.
     */
    private function __construct(
        public RoleLevelsInput $levels,
        public array $apart,
        public GivenWithin $within,
    ) {}

    /**
     * What the form sent, or the refusal of a form that cannot be sent.
     *
     * @param  Request  $request  The form.
     */
    public static function read(Request $request): self|ShownRefusal
    {
        $levels = RoleForm::levels($request);
        if ($levels instanceof ShownRefusal) {
            return $levels;
        }
        $within = GivenWithin::tryFrom(FormInput::text($request, self::WITHIN));
        if ($within === null) {
            return new ShownRefusal('malformed', 'Choose where the permissions reach.', [self::WITHIN => 'Choose one.']);
        }

        return new self($levels, array_values(array_unique(FormInput::values($request, RoleForm::APART))), $within);
    }

    /**
     * The levels as the words of a certification's card take them.
     *
     * @return array<string, string> Each area's level, by the area's key.
     */
    public function levelsByArea(): array
    {
        $by = [];
        foreach ($this->levels->toArray() as $area => $level) {
            $by[(string) $area] = is_string($level) ? $level : '';
        }

        return $by;
    }
}
