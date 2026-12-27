<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A plugin as readPlugin and listPlugins answer it, for the tests of the screens that read plugins: its id, its version
 * tag, name and capability, and its page's sections, made from the fields a test writes in one flat list (INT-6).
 */
final class PluginAnswers
{
    /** The fields that stand beside the sections, not in one. */
    private const array OWN = ['id', 'etag', 'name', 'capability'];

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

        return ['etag' => '"rbc9d45fefbd62d7210aa10e01d99c564"', ...array_intersect_key($fields, array_flip(self::OWN)), 'sections' => [self::section('settings', $settings), ...$more], 'filesMissing' => false];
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
        return ['id' => $id, 'etag' => '"r3923233f9a23cf562450e49f6138696a"', 'name' => $name, 'capability' => $capability, 'sections' => $sections, 'filesMissing' => false];
    }

    /**
     * One section of a type, with the field of its type filled and the others null.
     *
     * @param  string  $type  `problems`, `settings`, `facts`, `importRuns`, `destinations`, `text`, `table`, `form` or `actions`.
     * @param  array<string, mixed>  $fields  What the field of its type holds.
     * @param  ?string  $key  Its key; its type's, as the core's own sections take, where null.
     * @param  ?string  $title  Its heading; null for one the screen gives.
     * @return array<string, mixed>
     */
    public static function section(string $type, array $fields, ?string $key = null, ?string $title = null): array
    {
        $empty = ['problems' => null, 'settings' => null, 'facts' => null, 'importRuns' => null, 'destinations' => null, 'text' => null, 'table' => null, 'form' => null, 'actions' => null];

        return ['etag' => '"red147ee9da43f3231e38587c112f5bf0"', 'type' => $type, 'key' => $key ?? $type, 'title' => $title, ...$empty, $type => $type === 'settings' ? self::settings($fields) : $fields];
    }

    /**
     * A settings section with what a test leaves out filled as the API answers it for a plugin that does not
     * connect by OAuth and has no setting picked from a list: `connected` null, and each setting with no list,
     * no pick, no fields and no entries (INT-17).
     *
     * @param  array<string, mixed>  $fields  The section's fields.
     * @return array<string, mixed>
     */
    private static function settings(array $fields): array
    {
        $fields += ['connected' => null];
        if (is_array($fields['settings'] ?? null)) {
            $fields['settings'] = array_map(static fn (array $setting): array => $setting + ['etag' => '"r318376df0ee08aa38909c89990c397cd"', 'list' => null, 'choice' => null, 'fields' => [], 'entries' => []], $fields['settings']);
        }

        return $fields;
    }
}
