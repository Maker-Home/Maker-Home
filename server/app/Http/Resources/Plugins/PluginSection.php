<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Enums\Integrations\PluginSectionType;
use App\Http\Resources\Imports\ImportRunsSection;
use App\Http\Resources\Messages\DestinationsSection;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;

/**
 * One section of a plugin's page (INT-6): its type, its key, its heading, and the one field of that type
 * filled, the others null. A screen draws the sections in the order given and draws nothing else; a type
 * it does not know it passes over. A section an action opens is drawn where the action opens it.
 */
#[Example(['type' => 'settings', 'key' => 'settings', 'title' => null])]
final readonly class PluginSection
{
    /** The key of the problems section. */
    public const string PROBLEMS = 'problems';

    /** The key of the settings section. */
    public const string SETTINGS = 'settings';

    /** The key of the core's facts section. */
    public const string FACTS = 'facts';

    /** The key of a message transport's destinations. */
    public const string DESTINATIONS = 'destinations';

    /** The key of an import source's runs. */
    public const string IMPORT_RUNS = 'importRuns';

    /**
     * @param  PluginSectionType  $type  Its type.
     * @param  string  $key  Its key, unique on the page: the core's own fixed, a plugin's its own, by which an action opens it and `readPluginSection` reads it.
     * @param  ?string  $title  The heading a screen draws; null for a section whose heading the screen gives.
     * @param  ?PluginProblems  $problems  For `problems`: the problems with its settings the plugin reports; null for another type. Derived.
     * @param  ?PluginSettings  $settings  For `settings`: the plugin's state and settings; null for another type.
     * @param  ?PluginFacts  $facts  For `facts`: its lines; null for another type. Derived.
     * @param  ?ImportRunsSection  $importRuns  For `importRuns`: what the page needs to read the runs; null for another type.
     * @param  ?DestinationsSection  $destinations  For `destinations`: what the page needs to read the destinations a post may go to; null for another type.
     * @param  ?PluginTextSection  $text  For `text`: the plugin's text; null for another type. Derived.
     * @param  ?PluginTableSection  $table  For `table`: its columns and a page of its rows; null for another type. Derived.
     * @param  ?PluginFormSection  $form  For `form`: its fields and its action; null for another type. Derived.
     * @param  ?PluginActionsSection  $actions  For `actions`: the plugin's actions; null for another type. Derived.
     */
    public function __construct(
        public PluginSectionType $type,
        public string $key,
        public ?string $title = null,
        #[Derived] public ?PluginProblems $problems = null,
        public ?PluginSettings $settings = null,
        #[Derived] public ?PluginFacts $facts = null,
        public ?ImportRunsSection $importRuns = null,
        public ?DestinationsSection $destinations = null,
        #[Derived] public ?PluginTextSection $text = null,
        #[Derived] public ?PluginTableSection $table = null,
        #[Derived] public ?PluginFormSection $form = null,
        #[Derived] public ?PluginActionsSection $actions = null,
    ) {}

    /** The problems section. */
    public static function ofProblems(PluginProblems $problems): self
    {
        return new self(PluginSectionType::Problems, self::PROBLEMS, problems: $problems);
    }

    /** The settings section. */
    public static function ofSettings(PluginSettings $settings): self
    {
        return new self(PluginSectionType::Settings, self::SETTINGS, settings: $settings);
    }

    /**
     * A facts section: the core's own, or one a plugin describes.
     *
     * @param  PluginFacts  $facts  Its lines.
     * @param  string  $key  Its key.
     * @param  ?string  $title  Its heading; null for the core's.
     */
    public static function ofFacts(PluginFacts $facts, string $key = self::FACTS, ?string $title = null): self
    {
        return new self(PluginSectionType::Facts, $key, $title, facts: $facts);
    }

    /** An import source's section of its runs. */
    public static function ofImportRuns(ImportRunsSection $importRuns): self
    {
        return new self(PluginSectionType::ImportRuns, self::IMPORT_RUNS, importRuns: $importRuns);
    }

    /** A message transport's section of the destinations a post may go to. */
    public static function ofDestinations(DestinationsSection $destinations): self
    {
        return new self(PluginSectionType::Destinations, self::DESTINATIONS, destinations: $destinations);
    }

    /** A plugin's section of text. */
    public static function ofText(string $key, ?string $title, PluginTextSection $text): self
    {
        return new self(PluginSectionType::Text, $key, $title, text: $text);
    }

    /** A plugin's section of a table. */
    public static function ofTable(string $key, ?string $title, PluginTableSection $table): self
    {
        return new self(PluginSectionType::Table, $key, $title, table: $table);
    }

    /** A plugin's section of a form. */
    public static function ofForm(string $key, ?string $title, PluginFormSection $form): self
    {
        return new self(PluginSectionType::Form, $key, $title, form: $form);
    }

    /** A plugin's section of actions. */
    public static function ofActions(string $key, ?string $title, PluginActionsSection $actions): self
    {
        return new self(PluginSectionType::Actions, $key, $title, actions: $actions);
    }
}
