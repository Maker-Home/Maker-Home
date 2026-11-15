<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\ImportRunsSection;
use App\ApiClient\Plugin;
use App\ApiClient\PluginFactLine;
use App\ApiClient\PluginSectionKind;
use App\ApiClient\PluginSettings;

/**
 * The sections of a plugin's page as `readPlugin` and `listPlugins` answer them (docs/design.md R575):
 * each is there only where the API showed it to the person, so a screen asks here and draws what it is
 * given. A kind of section this frontend does not know is passed over.
 */
final class PluginPage
{
    /**
     * The settings section: its state, whether it is used, its settings; null where the person may not
     * see them.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     */
    public static function settings(Plugin $plugin): ?PluginSettings
    {
        foreach ($plugin->sections as $section) {
            if ($section->kind === PluginSectionKind::Settings && $section->settings !== null) {
                return $section->settings;
            }
        }

        return null;
    }

    /**
     * The lines of the facts section, in order; none where there is no such section.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @return list<PluginFactLine>
     */
    public static function facts(Plugin $plugin): array
    {
        foreach ($plugin->sections as $section) {
            if ($section->kind === PluginSectionKind::Facts && $section->facts !== null) {
                return $section->facts->lines;
            }
        }

        return [];
    }

    /**
     * An import source's section of its runs; null where it is not one, or the person may not see them.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     */
    public static function importRuns(Plugin $plugin): ?ImportRunsSection
    {
        foreach ($plugin->sections as $section) {
            if ($section->kind === PluginSectionKind::ImportRuns && $section->importRuns !== null) {
                return $section->importRuns;
            }
        }

        return null;
    }

    /**
     * The kinds of section the page draws, in the API's order, each named once.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @return list<PluginSectionKind>
     */
    public static function kinds(Plugin $plugin): array
    {
        $kinds = [];
        foreach ($plugin->sections as $section) {
            if ($section->kind instanceof PluginSectionKind && ! in_array($section->kind, $kinds, true)) {
                $kinds[] = $section->kind;
            }
        }

        return $kinds;
    }
}
