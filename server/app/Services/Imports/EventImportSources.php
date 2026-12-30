<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Integrations\ImportType;
use App\Support\Integrations\InstalledPlugin;

/**
 * The import source a one-off script on the source's events reads, chosen as its `--source` option says
 * (MIG-6, OPS-15).
 *
 * Where one import source in use reads events it is the one taken; where several are, one is named by its
 * plugin id, and the choice is refused with the list of them until it is.
 */
final readonly class EventImportSources
{
    /**
     * @param  ImportRuns  $runs  The import sources in use.
     */
    public function __construct(private ImportRuns $runs) {}

    /**
     * The import source a script reads, or why there is none.
     *
     * @param  string  $named  The plugin id `--source` gives; empty where it gives none.
     * @return InstalledPlugin|string The source; the reason, a sentence ending in a full stop, with the sources in use listed where one is to be named.
     */
    public function choose(string $named): InstalledPlugin|string
    {
        $sources = array_values(array_filter(
            $this->runs->sources(),
            static fn (InstalledPlugin $plugin): bool => $plugin->recordId !== null && $plugin->can(ImportType::Events->ability()),
        ));
        $named = trim($named);
        if ($named !== '') {
            foreach ($sources as $plugin) {
                if ($plugin->id->value === $named) {
                    return $plugin;
                }
            }

            return "--source: no import source in use that reads events has the id {$named}.".self::listed($sources);
        }
        if ($sources === []) {
            return 'No import source in use reads events.';
        }
        if (count($sources) > 1) {
            return 'Several import sources are in use: name one with --source=<plugin id>.'.self::listed($sources);
        }

        return $sources[0];
    }

    /**
     * The sources in use, one to a line, after a line's end; nothing where there are none.
     *
     * @param  list<InstalledPlugin>  $sources  The sources.
     */
    private static function listed(array $sources): string
    {
        return implode('', array_map(static fn (InstalledPlugin $plugin): string => "\n  {$plugin->name()}: --source={$plugin->id->value}", $sources));
    }
}
