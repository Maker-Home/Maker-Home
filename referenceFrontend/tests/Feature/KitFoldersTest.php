<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ViewMarkup;
use Tests\TestCase;

/**
 * The kit and the features' parts are two folders, on every view walked: no component of the kit, its layouts and its
 * own reference parts aside, draws a feature's part or is drawn from one feature's folder alone (`codingStandards.md`,
 * Pages).
 *
 * It holds a rule over the whole code, so it is in the group rules, which `mh test rules` runs for a change that adds
 * an operation, a kit component or a permission, and the nightly runs.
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
