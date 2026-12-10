<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ViewMarkup;
use Tests\TestCase;

/**
 * The kit and the features' parts are two folders (docs/codingStandards.md, Pages). Every view is walked,
 * its comments removed, and each component it writes or includes by name is read: `<x-button>` is the
 * kit's components/button.blade.php, and `<x-feature::billing.pay-with>` is features/billing/pay-with.blade.php.
 * No component of the kit, its layouts and its own reference parts aside, draws a feature's part; the
 * layouts are left out because they are what draws the shell's parts. And no component of the kit, its
 * layouts and its own reference parts aside, is drawn from one feature's folder alone, which is what a
 * feature's own part looks like: the layouts and the pages count as the kit's own users. The kit's own
 * reference pages, which draw every component as a sample, are not counted as a use.
 *
 * It holds a rule over the whole code, so it is in the group rules, which `mh test rules` runs before every
 * change is landed.
 */
#[Group('rules')]
final class KitFoldersTest extends TestCase
{
    public function test_the_kit_draws_no_features_part_and_no_kit_component_is_drawn_from_one_feature_alone(): void
    {
        $views = ViewMarkup::views(resource_path('views'));
        $users = [];
        $kitUsesFeatures = [];
        foreach ($views as $path => $blade) {
            preg_match_all('#<x-([\w.:-]+)#', $blade, $tags);
            preg_match_all('#[\'"]components\.([\w.-]+)[\'"]#', $blade, $included);
            foreach ($tags[1] as $tag) {
                $users[self::file($tag)][] = $path;
                if (str_starts_with($tag, 'feature::') && str_starts_with($path, 'components/') && ! str_starts_with($path, 'components/layouts/') && ! str_starts_with($path, 'components/kit/')) {
                    $kitUsesFeatures[] = $path.' writes <x-'.$tag.'>';
                }
            }
            foreach ($included[1] as $view) {
                $users[self::file($view)][] = $path;
            }
        }

        $oneFeatures = [];
        foreach (array_keys($views) as $path) {
            if (! str_starts_with($path, 'components/') || str_starts_with($path, 'components/layouts/') || str_starts_with($path, 'components/kit/')) {
                continue;
            }
            $drawnFrom = array_unique(array_map(
                static fn (string $user): string => str_starts_with($user, 'features/') ? explode('/', $user)[1] : '',
                array_filter($users[$path] ?? [], static fn (string $user): bool => ! str_starts_with($user, 'kit/') && ! str_starts_with($user, 'components/kit/')),
            ));
            if (count($drawnFrom) === 1 && reset($drawnFrom) !== '') {
                $oneFeatures[] = $path.' is drawn from features/'.reset($drawnFrom).'/ alone';
            }
        }

        $this->assertSame([], $kitUsesFeatures, 'The kit draws a feature\'s part: the kit uses the kit alone.');
        $this->assertSame([], $oneFeatures, 'Only one feature\'s parts draw these: move each to that feature\'s folder, resources/views/features/<feature>/.');
    }

    /**
     * The file of a component, under the views' folder, by its tag without the `x-`.
     *
     * @param  string  $tag  As `button`, `calendar.month` or `feature::billing.pay-with`.
     */
    private static function file(string $tag): string
    {
        return str_starts_with($tag, 'feature::')
            ? 'features/'.str_replace('.', '/', substr($tag, strlen('feature::'))).'.blade.php'
            : 'components/'.str_replace('.', '/', $tag).'.blade.php';
    }
}
