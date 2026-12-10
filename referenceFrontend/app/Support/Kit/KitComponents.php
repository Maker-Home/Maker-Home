<?php

declare(strict_types=1);

namespace App\Support\Kit;

/**
 * The kit's components as the files of resources/views/components name them, each by its tag without the
 * `x-` (`calendar.month` for components/calendar/month.blade.php). A component in a folder whose name is a
 * component of its own is drawn under that component's entry on the component pages (App\Enums\KitGroup);
 * any other is an entry of its own.
 */
final class KitComponents
{
    /** The folder of the components, from this file's own. */
    private const string FOLDER = __DIR__.'/../../../resources/views/components';

    /**
     * The components under an entry: those in the folder of the entry's name, in order.
     *
     * @param  string  $tag  The entry's tag without the `x-`.
     * @return list<string>
     */
    public static function children(string $tag): array
    {
        $folder = self::FOLDER.'/'.str_replace('.', '/', $tag);
        if (! is_dir($folder) || ! is_file($folder.'.blade.php')) {
            return [];
        }
        $children = [];
        foreach (glob($folder.'/*.blade.php') ?: [] as $file) {
            $children[] = $tag.'.'.basename($file, '.blade.php');
        }
        sort($children);

        return $children;
    }

    /**
     * The entry a component stands under: its parent where it is in the folder of a component, else itself.
     *
     * @param  string  $tag  The component's tag without the `x-`.
     */
    public static function entryOf(string $tag): string
    {
        $dot = strrpos($tag, '.');
        if ($dot === false) {
            return $tag;
        }
        $parent = substr($tag, 0, $dot);

        return is_file(self::FOLDER.'/'.str_replace('.', '/', $parent).'.blade.php') ? $parent : $tag;
    }
}
