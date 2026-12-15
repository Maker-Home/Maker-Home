<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\SettingsReader;
use App\Models\Programs\Program;
use App\Support\Programs\ProgramSettings;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one place where whether a program needs more instructors is worked out (docs/design.md EVT-41,
 * CERT-11, P6): a program not retired needs more while the people active for it, as
 * {@see ProgramInstructorCheck::activeCount()} counts them, number the setting
 * `needsMoreInstructorsThreshold` or fewer. A retired program never does, nor a program of type event, which has no instructors (EVT-1). It is written once as SQL, so a
 * program's answer and the list's filter ask the same rule, and nothing of it is stored. A page of programs
 * is read in one statement, however many programs it holds.
 */
final readonly class InstructorNeeds
{
    /**
     * @param  ProgramInstructorCheck  $instructors  How many people are active for a program.
     * @param  SettingsReader  $settings  How few active instructors a program needs more at.
     * @param  ConnectionResolverInterface  $connections  Reads the answer. Its default connection is asked at each call.
     */
    public function __construct(
        private ProgramInstructorCheck $instructors,
        private SettingsReader $settings,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Whether each of some programs needs more instructors, in one statement.
     *
     * @param  list<Program>  $programs  The programs, saved.
     * @return array<int, bool> By the programs' row keys.
     */
    public function of(array $programs): array
    {
        $keys = array_values(array_unique(array_map(static fn (Program $program): int => $program->id, $programs)));
        if ($keys === []) {
            return [];
        }
        $needs = [];
        foreach ($this->needs($keys)->get() as $row) {
            $needs[(int) $row->id] = (bool) $row->needs_more_instructors;
        }

        return $needs;
    }

    /**
     * Narrow a query of programs to those that need more instructors, or to those that do not, by the same
     * rule a program's answer gives, in the query itself so that its pages stay whole.
     *
     * @param  Builder<Program>  $programs  The query.
     * @param  ?bool  $needsMoreInstructors  Only those that need more, or only those that do not; null for both.
     */
    public function narrow(Builder $programs, ?bool $needsMoreInstructors): void
    {
        if ($needsMoreInstructors === null) {
            return;
        }
        $programs->whereIn('programs.id', $this->needs(null)->select('needs.id')
            ->whereRaw($needsMoreInstructors ? 'needs.needs_more_instructors' : 'NOT needs.needs_more_instructors'));
    }

    /**
     * Some programs, or every one, each with whether it needs more instructors, as a query whose rows are
     * `needs`.
     *
     * @param  ?list<int>  $keys  The programs' row keys; null for every program.
     */
    private function needs(?array $keys): QueryBuilder
    {
        $counted = $this->connections->connection()->table('programs')->select('programs.id', 'programs.retired_at', 'programs.type')
            ->selectSub($this->instructors->activeCount(), 'active_count')
            ->when($keys !== null, static fn (QueryBuilder $some): QueryBuilder => $some->whereIn('programs.id', $keys ?? []));

        $judged = $this->connections->connection()->table($counted, 'counted')->select('counted.id')
            ->selectRaw('(counted.type = \'class\' AND counted.retired_at IS NULL AND counted.active_count <= ?) AS needs_more_instructors', [$this->settings->integer(ProgramSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD)]);

        return $this->connections->connection()->table($judged, 'needs')->select('needs.*');
    }
}
