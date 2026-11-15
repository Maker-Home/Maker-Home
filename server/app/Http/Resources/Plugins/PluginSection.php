<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Enums\Integrations\PluginSectionKind;
use App\Http\Resources\Imports\ImportRunsSection;

/**
 * One section of a plugin's page (docs/design.md INT-6, R575): its kind, and the one field of that kind
 * filled, the others null. A screen draws the sections in the order given and draws nothing else; a kind
 * it does not know it passes over.
 */
final readonly class PluginSection
{
    /**
     * @param  PluginSectionKind  $kind  Its kind.
     * @param  ?PluginSettings  $settings  For `settings`: the plugin's state and settings; null for another kind.
     * @param  ?PluginFacts  $facts  For `facts`: its lines; null for another kind.
     * @param  ?ImportRunsSection  $importRuns  For `importRuns`: what the page needs to read the runs; null for another kind.
     */
    public function __construct(
        public PluginSectionKind $kind,
        public ?PluginSettings $settings = null,
        public ?PluginFacts $facts = null,
        public ?ImportRunsSection $importRuns = null,
    ) {}

    /**
     * The settings section.
     *
     * @param  PluginSettings  $settings  What it holds.
     */
    public static function ofSettings(PluginSettings $settings): self
    {
        return new self(PluginSectionKind::Settings, settings: $settings);
    }

    /**
     * The facts section.
     *
     * @param  PluginFacts  $facts  What it holds.
     */
    public static function ofFacts(PluginFacts $facts): self
    {
        return new self(PluginSectionKind::Facts, facts: $facts);
    }

    /**
     * An import source's section of its runs.
     *
     * @param  ImportRunsSection  $importRuns  What it holds.
     */
    public static function ofImportRuns(ImportRunsSection $importRuns): self
    {
        return new self(PluginSectionKind::ImportRuns, importRuns: $importRuns);
    }
}
