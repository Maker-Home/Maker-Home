<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Enums\Integrations\PluginSectionType;
use App\Http\Resources\Imports\ImportRunsSection;
use App\Http\Resources\Messages\DestinationsSection;
use App\Support\Contract\Derived;

/**
 * One section of a plugin's page (docs/design.md INT-6, R575): its type, and the one field of that type
 * filled, the others null. A screen draws the sections in the order given and draws nothing else; a type
 * it does not know it passes over.
 */
final readonly class PluginSection
{
    /**
     * @param  PluginSectionType  $type  Its type.
     * @param  ?PluginProblems  $problems  For `problems`: the problems with its settings the plugin reports; null for another type. Derived.
     * @param  ?PluginSettings  $settings  For `settings`: the plugin's state and settings; null for another type.
     * @param  ?PluginDetails  $details  For `details`: its lines; null for another type. Derived.
     * @param  ?ImportRunsSection  $importRuns  For `importRuns`: what the page needs to read the runs; null for another type.
     * @param  ?DestinationsSection  $destinations  For `destinations`: what the page needs to read the destinations a post may go to; null for another type.
     */
    public function __construct(
        public PluginSectionType $type,
        #[Derived] public ?PluginProblems $problems = null,
        public ?PluginSettings $settings = null,
        #[Derived] public ?PluginDetails $details = null,
        public ?ImportRunsSection $importRuns = null,
        public ?DestinationsSection $destinations = null,
    ) {}

    /**
     * The problems section.
     *
     * @param  PluginProblems  $problems  What it holds.
     */
    public static function ofProblems(PluginProblems $problems): self
    {
        return new self(PluginSectionType::Problems, problems: $problems);
    }

    /**
     * The settings section.
     *
     * @param  PluginSettings  $settings  What it holds.
     */
    public static function ofSettings(PluginSettings $settings): self
    {
        return new self(PluginSectionType::Settings, settings: $settings);
    }

    /**
     * The details section.
     *
     * @param  PluginDetails  $details  What it holds.
     */
    public static function ofFacts(PluginDetails $details): self
    {
        return new self(PluginSectionType::Details, details: $details);
    }

    /**
     * An import source's section of its runs.
     *
     * @param  ImportRunsSection  $importRuns  What it holds.
     */
    public static function ofImportRuns(ImportRunsSection $importRuns): self
    {
        return new self(PluginSectionType::ImportRuns, importRuns: $importRuns);
    }

    /**
     * A message transport's section of the destinations a post may go to.
     *
     * @param  DestinationsSection  $destinations  What it holds.
     */
    public static function ofDestinations(DestinationsSection $destinations): self
    {
        return new self(PluginSectionType::Destinations, destinations: $destinations);
    }
}
