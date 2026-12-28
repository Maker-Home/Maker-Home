<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\DestinationsSection;
use App\ApiClient\ImportRunsSection;
use App\ApiClient\Plugin;
use App\ApiClient\PluginFact;
use App\ApiClient\PluginProblemLine;
use App\ApiClient\PluginReferenceType;
use App\ApiClient\PluginSection;
use App\ApiClient\PluginSectionType;
use App\ApiClient\PluginSettings;

/**
 * The sections of a plugin's page as `readPlugin` and `listPlugins` answer them:
 * each is there only where the API showed it to the person, so a screen asks here and draws what it is
 * given. A type of section this frontend does not know is passed over.
 */
final class PluginPage
{
    /** The key of the core's own facts section. */
    public const string FACTS = 'facts';

    /**
     * The settings section: its state, whether it is used, its settings; null where the person may not
     * see them.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     */
    public static function settings(Plugin $plugin): ?PluginSettings
    {
        foreach ($plugin->sections as $section) {
            if ($section->type === PluginSectionType::Settings && $section->settings !== null) {
                return $section->settings;
            }
        }

        return null;
    }

    /**
     * The problems with its settings the plugin reports, in order; none where there is no such section.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @return list<PluginProblemLine>
     */
    public static function problems(Plugin $plugin): array
    {
        foreach ($plugin->sections as $section) {
            if ($section->type === PluginSectionType::Problems && $section->problems !== null) {
                return $section->problems->problems;
            }
        }

        return [];
    }

    /**
     * The lines of the core's facts section, in order; none where there is no such section.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @return list<PluginFact>
     */
    public static function facts(Plugin $plugin): array
    {
        foreach ($plugin->sections as $section) {
            if ($section->type === PluginSectionType::Facts && $section->key === self::FACTS && $section->facts !== null) {
                return $section->facts->lines;
            }
        }

        return [];
    }

    /**
     * The sections the plugin describes of its page, in the API's order, each of a type this frontend draws:
     * text, a table, a form, actions, and facts of its own. A section an action opens is among them.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @return list<PluginSection>
     */
    public static function own(Plugin $plugin): array
    {
        return array_values(array_filter($plugin->sections, static fn (PluginSection $section): bool => match ($section->type) {
            PluginSectionType::Text => $section->text !== null,
            PluginSectionType::Table => $section->table !== null,
            PluginSectionType::Form => $section->form !== null,
            PluginSectionType::Actions => $section->actions !== null,
            PluginSectionType::Facts => $section->facts !== null && $section->key !== self::FACTS,
            default => false,
        }));
    }

    /**
     * The keys of the sections the plugin's actions open, which the page draws where the action opens them
     * and not among the others.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @return list<string>
     */
    public static function opened(Plugin $plugin): array
    {
        $keys = [];
        foreach (self::own($plugin) as $section) {
            foreach ($section->actions->actions ?? [] as $action) {
                if ($action->opens !== null) {
                    $keys[] = $action->opens;
                }
            }
        }

        return $keys;
    }

    /**
     * A section the plugin describes, by its key; null for none.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @param  string  $key  The section's key.
     */
    public static function find(Plugin $plugin, string $key): ?PluginSection
    {
        foreach (self::own($plugin) as $section) {
            if ($section->key === $key) {
                return $section;
            }
        }

        return null;
    }

    /**
     * An import source's section of its runs; null where it is not one, or the person may not see them.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     */
    public static function importRuns(Plugin $plugin): ?ImportRunsSection
    {
        foreach ($plugin->sections as $section) {
            if ($section->type === PluginSectionType::ImportRuns && $section->importRuns !== null) {
                return $section->importRuns;
            }
        }

        return null;
    }

    /**
     * A message transport's section of the destinations a post may go to; null where it has none.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     */
    public static function destinations(Plugin $plugin): ?DestinationsSection
    {
        foreach ($plugin->sections as $section) {
            if ($section->type === PluginSectionType::Destinations && $section->destinations !== null) {
                return $section->destinations;
            }
        }

        return null;
    }

    /**
     * The types of section the page draws, in the API's order, each named once.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @return list<PluginSectionType>
     */
    public static function types(Plugin $plugin): array
    {
        $types = [];
        foreach ($plugin->sections as $section) {
            if ($section->type instanceof PluginSectionType && ! in_array($section->type, $types, true)) {
                $types[] = $section->type;
            }
        }

        return $types;
    }

    /**
     * The route of the admin page of a record a cell of a plugin's table or a line of an import run names,
     * and the parameter that takes its id; null for a type this frontend does not know, or a person, whom the
     * kit's person link draws.
     *
     * @param  PluginReferenceType|string|null  $type  The record's type, as the API gave it.
     * @return ?array{0: string, 1: string}
     */
    public static function recordRoute(PluginReferenceType|string|null $type): ?array
    {
        return match ($type) {
            PluginReferenceType::Plan => ['admin.plans.show', 'planId'],
            PluginReferenceType::Program => ['admin.programs.show', 'programId'],
            PluginReferenceType::Session => ['admin.sessions.show', 'sessionId'],
            PluginReferenceType::Certification => ['admin.certifications.show', 'certificationId'],
            PluginReferenceType::Tool => ['admin.tools.show', 'placeId'],
            PluginReferenceType::Area => ['admin.areas.show', 'placeId'],
            PluginReferenceType::Role => ['admin.roles.show', 'roleId'],
            PluginReferenceType::Invoice => ['admin.invoices.show', 'invoiceId'],
            PluginReferenceType::Payment => ['admin.payments.show', 'paymentId'],
            PluginReferenceType::Membership => ['admin.memberships.show', 'membershipId'],
            default => null,
        };
    }
}
