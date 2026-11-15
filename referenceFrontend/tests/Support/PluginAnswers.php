<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A plugin as readPlugin and listPlugins answer it (docs/design.md R575), for the tests of the screens
 * that read plugins: its id, name and capability, and its page's sections, made from the fields a test
 * writes in one flat list.
 */
final class PluginAnswers
{
    /** The fields that stand beside the sections, not in one. */
    private const array OWN = ['id', 'name', 'capability'];

    /**
     * A plugin whose settings the person may see: its settings section from the flat fields, then the
     * sections given after it.
     *
     * @param  array<string, mixed>  $fields  Its id, name and capability, and its settings section's fields, flat.
     * @param  list<array<string, mixed>>  $more  The sections after the settings, each as {@see section()} makes it.
     * @return array<string, mixed>
     */
    public static function withSettings(array $fields, array $more = []): array
    {
        $settings = array_diff_key($fields, array_flip(self::OWN));

        return [...array_intersect_key($fields, array_flip(self::OWN)), 'sections' => [self::section('settings', $settings), ...$more]];
    }

    /**
     * A plugin of which the person is shown only some sections, and no settings.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  string  $capability  Its capability.
     * @param  list<array<string, mixed>>  $sections  Its sections, each as {@see section()} makes it.
     * @return array<string, mixed>
     */
    public static function without(string $id, string $name, string $capability, array $sections): array
    {
        return ['id' => $id, 'name' => $name, 'capability' => $capability, 'sections' => $sections];
    }

    /**
     * One section of a kind, with the field of its kind filled and the others null.
     *
     * @param  string  $kind  `settings`, `facts` or `importRuns`.
     * @param  array<string, mixed>  $fields  What the field of its kind holds.
     * @return array<string, mixed>
     */
    public static function section(string $kind, array $fields): array
    {
        return ['kind' => $kind, 'settings' => null, 'facts' => null, 'importRuns' => null, $kind => $fields];
    }
}
