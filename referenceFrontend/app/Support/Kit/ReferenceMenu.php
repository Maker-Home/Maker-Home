<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\Enums\KitGroup;
use App\Enums\KitSketch;
use App\Enums\PageArea;
use App\Enums\ThemeGroup;
use App\Http\Controllers\Kit\ShowTabParts;

/**
 * The menu of Frontend components, as one list (docs/design.md ADM-20): Kit, the kit's groups
 * (App\Enums\KitGroup); Theme, the theme's (App\Enums\ThemeGroup); Sample pages, the pages drawn in an
 * app's layout; and The faces, the kit's shell in each area and the approved sketches. An entry whose
 * page is drawn in a layout other than the reference's says which, in two words. The reference's layout
 * (<x-layouts.reference>) draws it down the side, and the overview's two indexes read the kit's and the
 * theme's sections from it (kit/overview.blade.php).
 */
final readonly class ReferenceMenu
{
    /** The words of an entry whose page is drawn in the public layout. */
    private const string PUBLIC = 'public layout';

    /** The words of an entry whose page is drawn in the member's layout. */
    private const string MEMBER = 'member layout';

    /** The words of an entry whose page is drawn in the admin layout. */
    private const string ADMIN = 'admin layout';

    /**
     * The four sections, in the order the menu shows them.
     *
     * @return list<ReferenceMenuSection>
     */
    public function sections(): array
    {
        return [$this->kit(), $this->theme(), $this->samples(), $this->faces()];
    }

    /**
     * The section of the kit's groups, each opening its group's page.
     */
    public function kit(): ReferenceMenuSection
    {
        return new ReferenceMenuSection('kit', 'Kit', array_map(
            static fn (KitGroup $group): ReferenceMenuEntry => new ReferenceMenuEntry(
                $group->label(),
                $group->routeName(),
                $group->routeParameters(),
                $group === KitGroup::InPlace ? self::MEMBER : null,
                $group,
            ),
            KitGroup::cases(),
        ));
    }

    /**
     * The section of the theme's groups, each opening its group's page.
     */
    public function theme(): ReferenceMenuSection
    {
        return new ReferenceMenuSection('theme', 'Theme', array_map(
            static fn (ThemeGroup $group): ReferenceMenuEntry => new ReferenceMenuEntry($group->label(), $group->routeName(), $group->routeParameters(), null, $group),
            ThemeGroup::cases(),
        ));
    }

    /**
     * The section of the sample pages, each drawn in an app's layout.
     */
    public function samples(): ReferenceMenuSection
    {
        return new ReferenceMenuSection('samples', 'Sample pages', [
            new ReferenceMenuEntry('Roster', 'kit.roster', [], self::MEMBER),
            new ReferenceMenuEntry('Record page', 'kit.record', [], self::ADMIN),
            new ReferenceMenuEntry('Record saves', 'kit.record.saves', [], self::ADMIN),
            new ReferenceMenuEntry('Onboarding', 'kit.onboarding', [], self::MEMBER),
            new ReferenceMenuEntry('Guided tour', 'kit.tour', [], self::MEMBER),
            new ReferenceMenuEntry('Permissions', 'kit.permissions', [], self::ADMIN),
            new ReferenceMenuEntry('Combobox', 'kit.combobox', [], self::ADMIN),
            new ReferenceMenuEntry('Tabs', ShowTabParts::OVERVIEW, [], self::MEMBER),
            new ReferenceMenuEntry('Sample form', 'kit.modal', [], self::PUBLIC),
            new ReferenceMenuEntry('Registration panel', 'kit.register', [], self::PUBLIC),
        ]);
    }

    /**
     * The section of the kit's shell in each area and of the approved sketches, each a page drawn whole.
     */
    public function faces(): ReferenceMenuSection
    {
        $shells = [PageArea::Public->value => ['Public shell', self::PUBLIC], PageArea::Member->value => ['Member shell', self::MEMBER], PageArea::Admin->value => ['Admin shell', self::ADMIN]];
        $entries = [];
        foreach ($shells as $area => [$label, $layout]) {
            $entries[] = new ReferenceMenuEntry($label, 'kit.shell', ['area' => $area], $layout);
        }
        foreach (KitSketch::cases() as $sketch) {
            $entries[] = new ReferenceMenuEntry(self::sketchLabel($sketch), 'kit.sketch', ['sketch' => $sketch->value], self::sketchLayout($sketch));
        }

        return new ReferenceMenuSection('faces', 'The faces', $entries);
    }

    /**
     * What the menu says for an approved sketch.
     *
     * @param  KitSketch  $sketch  The sketch.
     */
    private static function sketchLabel(KitSketch $sketch): string
    {
        return match ($sketch) {
            KitSketch::VisitorHome => 'Visitor\'s home',
            KitSketch::VisitorPanel => 'Visitor\'s session panel',
            KitSketch::MemberPanel => 'Member\'s session panel',
            KitSketch::MemberHome => 'Member\'s home',
            KitSketch::Badge => 'Badge page',
        };
    }

    /**
     * The layout an approved sketch is drawn in, in two words: the badge page's own, or its area's.
     *
     * @param  KitSketch  $sketch  The sketch.
     */
    private static function sketchLayout(KitSketch $sketch): string
    {
        if ($sketch === KitSketch::Badge) {
            return 'badge layout';
        }

        return $sketch->area() === PageArea::Member ? self::MEMBER : self::PUBLIC;
    }
}
