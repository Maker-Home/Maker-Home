<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Enums\ThemeGroup;
use App\Support\Admin\Face;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /components/theme/{group}` and `GET /components/theme/{group}/{face}`: one group's page of the
 * theme's elements (App\Enums\ThemeGroup), in the layout of one face, one view for each group under
 * resources/views/kit/theme/. Each element is drawn with the theme's own markup (<x-kit.element>). It
 * calls no API but the reads every page makes, and is served where the overview is (routes/web/kit.php).
 */
final readonly class ShowThemeGroup
{
    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Factory $views,
    ) {}

    /**
     * The group's page in one face's layout.
     *
     * @param  string  $group  The group, a value of App\Enums\ThemeGroup, as the route allows.
     * @param  ?string  $face  `portal` or `admin`; null for the public face.
     */
    public function __invoke(string $group, ?string $face = null): View
    {
        $shown = ThemeGroup::from($group);

        return $this->views->make('kit.theme.'.$shown->value, [
            'group' => $shown,
            'face' => Face::from($face ?? Face::Public->value),
        ]);
    }
}
