<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Services\Certifications\Certifications;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Contracts\Container\Container;

/**
 * Puts the certification each class names for its teachers in the area the rule gives it (docs/design.md
 * CERT-11): the area every certification the class grants that has an area shares, and otherwise none, the
 * whole organization's. Each change that can move one places it already; this applies the rule to what was
 * made before the rule, and re-applies it at any time. It is idempotent: a second run moves nothing.
 *
 * Which: each class that names a certification for its teachers, that certification not deleted. One in
 * its area already stands. Each other is moved through {@see Certifications::placeForTeachers()}, which
 * audits it as any change of a certification is audited.
 *
 * It prints a table of those it would move, from which area to which, and ends with the counts.
 *
 *     mh oneoff set-instructor-certification-areas
 *         What would move
 *     mh oneoff set-instructor-certification-areas --dry-run=no --for=<person id>
 *         Move them
 */
#[Signature('mh:oneoff:set-instructor-certification-areas')]
#[Description('Put the certification of each class\'s teachers in the area of the certifications the class grants')]
final class SetInstructorCertificationAreasCommand extends OneOffCommand
{
    /** What the table shows for no area. */
    private const string WHOLE = 'The whole organization';

    /**
     * Artisan makes every command when it starts, before a run is asked for, so the certifications part's
     * service is made when the script runs, as {@see AskReviewsOfImportedProgramsCommand} makes its own.
     *
     * @param  Container  $container  Makes the services the run uses.
     */
    public function __construct(private readonly Container $container)
    {
        parent::__construct();
    }

    /**
     * Work the rule out for each class's certification of its teachers and, when told to, move those that differ.
     *
     * @param  OneOffRun  $run  The run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $certifications = $this->container->make(Certifications::class);
        $stands = 0;
        $moves = [];
        $rows = [];
        foreach ($certifications->teachersPlacements() as $placement) {
            $certification = $placement['certification'];
            if ($placement['area']?->id === $certification->area_id) {
                $stands++;

                continue;
            }
            $moves[] = $placement['program'];
            $rows[] = [$certification->name, $certification->public_id, $certification->area->name ?? self::WHOLE, $placement['area']->name ?? self::WHOLE];
        }
        if (! $this->confirmChanges($run, ['Certification', 'Id', 'From', 'To'], $rows)) {
            $this->countLine(count($moves), $stands, true);

            return self::SUCCESS;
        }

        $moved = 0;
        foreach ($moves as $programKey) {
            if ($certifications->placeForTeachers($programKey)) {
                $moved++;
            } else {
                $stands++;
            }
        }
        $this->countLine($moved, $stands, false);

        return self::SUCCESS;
    }

    /**
     * Print the counts of the run.
     *
     * @param  int  $moved  How many are, or would be, moved.
     * @param  int  $stands  How many are in their area already.
     * @param  bool  $wouldBe  Whether nothing was written, so the first count is of what would be.
     */
    private function countLine(int $moved, int $stands, bool $wouldBe): void
    {
        $this->info(($wouldBe ? 'To move ' : 'Moved ').$moved.", unchanged {$stands}.");
    }
}
