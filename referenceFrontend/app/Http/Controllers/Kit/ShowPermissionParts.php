<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Services\Admin\AdminFeedback;
use App\Support\Admin\Permissions\PermissionGrid;
use App\Support\Kit\PermissionSamples;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /components/permissions`: the permissions component (<x-feature::permissions.permissions>), in the admin's layout,
 * drawn from the kit's sample catalogues (PermissionSamples) with the Events starting role's permissions,
 * as a role's form draws them and its pictures are taken: first the form, with Advanced, for a maker who
 * holds neither All permissions, nor the Money card's row, nor a date of birth; then the list of permissions, read only with a
 * neutral mark and "Who has it"; a person's holding, filled and half filled, "From Treasurer"; a key's page,
 * with the Events row's Edit cell given and not usable now, in amber; and a certification's form within an
 * area, whose cells a holding within an area can't carry are disabled. The form sends to the kit's own
 * address (SendPermissionsSample), which keeps the list sent for the next page alone, and the page shows
 * it, redrawn in place. So the component can be seen at a phone's width and a desktop's, and held by the
 * browser tests to the accessibility check, 360 pixels and the policy, before a screen is built on it.
 * It is served where the component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowPermissionParts
{
    /** The name the sample form sends the permissions under, as a list. */
    public const string FIELD = 'permissions';

    /** The part the sample form's answer redraws: the list sent. */
    public const string SENT = 'permissionsSent';

    /** The row whose Edit cell the sample key is given and can't use now. */
    private const string UNUSABLE_ROW = 'events';

    /** The area the sample maker holds nothing of. */
    private const string MAKER_LACKS_AREA = 'money.';

    /** The resource of the People row's extra ticks the sample maker lacks. */
    private const string MAKER_LACKS_RESOURCE = 'members.dateOfBirth.';

    /**
     * @param  Factory  $views  Blade.
     * @param  PermissionSamples  $samples  The sample catalogues.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     * @param  AdminFeedback  $feedback  What the last press kept: the list sent.
     */
    public function __construct(
        private Factory $views,
        private PermissionSamples $samples,
        private UrlGenerator $urls,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): View
    {
        $grid = $this->samples->grid();
        $role = $this->samples->eventsRole();
        $every = self::every($grid);
        $all = $grid->allPermissions();
        $sent = $this->feedback->kept(SendPermissionsSample::SENT);
        $unusable = self::unusable($grid);

        return $this->views->make('kit.permissions', [
            'grid' => $grid,
            'role' => $role,
            'maker' => array_values(array_filter($every, static fn (string $key): bool => ! str_starts_with($key, self::MAKER_LACKS_AREA) && ! str_starts_with($key, self::MAKER_LACKS_RESOURCE))),
            'whoHasIt' => array_fill_keys($all === null ? $every : [...$every, $all->key], 'Who has it'),
            'from' => array_fill_keys($role, 'From Treasurer'),
            'unusable' => $unusable,
            'notUsable' => array_fill_keys($unusable, 'Not usable now'),
            'sent' => is_array($sent) ? array_values(array_filter($sent, is_string(...))) : null,
            'send' => $this->urls->route('kit.permissions.send', [], false),
            'components' => $this->urls->route('kit.components', ['face' => 'admin'], false),
        ]);
    }

    /**
     * Every key of the sample's rows.
     *
     * @param  PermissionGrid  $grid  The sample grid.
     * @return list<string>
     */
    private static function every(PermissionGrid $grid): array
    {
        $keys = [];
        foreach ($grid->cards() as $card) {
            foreach ($card->permissions() as $permission) {
                $keys[] = $permission->key;
            }
        }

        return $keys;
    }

    /**
     * The keys of the Events row's Edit cell, which the sample key can't use now.
     *
     * @param  PermissionGrid  $grid  The sample grid.
     * @return list<string>
     */
    private static function unusable(PermissionGrid $grid): array
    {
        foreach ($grid->cards() as $card) {
            foreach ($card->rows as $row) {
                if ($row->name === self::UNUSABLE_ROW) {
                    return $row->cells['edit']->keys();
                }
            }
        }

        return [];
    }
}
