<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Enums\Integrations\ImportType;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Services\Imports\ImportRuns;
use App\Services\Imports\InstructorCertificationAreas;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Contracts\Container\Container;

/**
 * Places each certification a class names for its teachers that has no area (docs/design.md MIG-2, CERT-11),
 * as the import places one when it makes a class: in the area the category area map of the source the
 * organization imports from names for the first of the class's categories it names one for, else in the area
 * the certifications the class grants share ({@see InstructorCertificationAreas}). One that has an area is
 * never touched, and one the rule gives no area is left in none. It is run by a person, once, for the
 * classes made before the import placed them; a second run places nothing it placed.
 *
 * The source: where one import source that reads events is in use, its map is read; where several are,
 * `--source` names one by its plugin id, or the script refuses and lists them; where none is, only what each
 * class grants counts. Each certification is placed through the certifications part's ordinary change.
 *
 * It prints a table of those it would place and in which area, a line for each it leaves in no area, and
 * ends with the counts.
 *
 *     mh oneoff set-instructor-certification-areas
 *         What would be placed
 *     mh oneoff set-instructor-certification-areas --dry-run=no --for=<person id>
 *         Place them
 */
#[Signature('mh:oneoff:set-instructor-certification-areas {--source= : The plugin id of the import source, needed where several are in use}')]
#[Description('Place each certification of a class\'s teachers that has no area in the area its class gives')]
final class SetInstructorCertificationAreasCommand extends OneOffCommand
{
    /**
     * Artisan makes every command when it starts, before a run is asked for, so the services are made when
     * the script runs, as {@see AskReviewsOfImportedProgramsCommand} makes its own.
     *
     * @param  Container  $container  Makes the services the run uses.
     */
    public function __construct(private readonly Container $container)
    {
        parent::__construct();
    }

    /**
     * Work out the area of each certification of a class's teachers that has none and, when told to, place it.
     *
     * @param  OneOffRun  $run  The run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        [$source, $problem] = $this->sourceName();
        if ($problem !== null) {
            $this->error($problem.' Nothing was done.');

            return self::FAILURE;
        }
        $this->line($source === null ? 'No import source is in use, so only what each class grants counts.' : "Source: {$source}");

        $areas = $this->container->make(InstructorCertificationAreas::class);
        $placed = 0;
        $left = 0;
        /** @var list<array{certification: Certification, area: Area}> $places */
        $places = [];
        foreach ($areas->teachersCertifications() as $found) {
            $certification = $found['certification'];
            if ($certification->area_id !== null) {
                $placed++;

                continue;
            }
            $area = $areas->areaFor($source, $found['program']->id, $areas->categoryNames($found['program']->id));
            if ($area === null) {
                $left++;
                $this->line("{$certification->name} ({$certification->public_id}): left in no area.");

                continue;
            }
            $places[] = ['certification' => $certification, 'area' => $area];
        }

        $rows = array_map(static fn (array $place): array => [$place['certification']->name, $place['certification']->public_id, $place['area']->name], $places);
        if (! $this->confirmChanges($run, ['Certification', 'Id', 'Area'], $rows)) {
            $this->countLine(count($places), $left, $placed, true);

            return self::SUCCESS;
        }

        $done = 0;
        foreach ($places as $place) {
            $changed = $areas->place($place['certification'], $place['area']);
            if ($changed instanceof Refusal) {
                $left++;
                $this->warn("{$place['certification']->name} ({$place['certification']->public_id}): left in no area: {$changed->message}");

                continue;
            }
            $done++;
        }
        $this->countLine($done, $left, $placed, false);

        return self::SUCCESS;
    }

    /**
     * The name of the import source whose map is read; null where none is in use.
     *
     * @return array{0: ?string, 1: ?string} The source's name, null for none; why the run cannot choose one, a sentence ending in a full stop, or null.
     */
    private function sourceName(): array
    {
        $sources = array_values(array_filter(
            $this->container->make(ImportRuns::class)->sources(),
            static fn (InstalledPlugin $plugin): bool => $plugin->recordId !== null && $plugin->can(ImportType::Events->ability()),
        ));
        $listed = implode('', array_map(static fn (InstalledPlugin $plugin): string => "\n  {$plugin->name()}: --source={$plugin->id->value}", $sources));
        $option = $this->option('source');
        $named = is_string($option) ? trim($option) : '';
        if ($named !== '') {
            foreach ($sources as $plugin) {
                if ($plugin->id->value === $named) {
                    return [$plugin->name(), null];
                }
            }

            return [null, "--source: no import source in use that reads events has the id {$named}.{$listed}"];
        }
        if (count($sources) > 1) {
            return [null, "Several import sources are in use: name one with --source=<plugin id>.{$listed}"];
        }

        return [$sources === [] ? null : $sources[0]->name(), null];
    }

    /**
     * Print the counts of the run.
     *
     * @param  int  $places  How many are, or would be, placed in an area.
     * @param  int  $left  How many are left in no area.
     * @param  int  $placed  How many had an area already and are left as they are.
     * @param  bool  $wouldBe  Whether nothing was written, so the first count is of what would be.
     */
    private function countLine(int $places, int $left, int $placed, bool $wouldBe): void
    {
        $this->info(($wouldBe ? 'To place ' : 'Placed ').$places.", left in no area {$left}, in an area already {$placed}.");
    }
}
