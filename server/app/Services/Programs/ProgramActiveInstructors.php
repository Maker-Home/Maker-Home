<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\Certifications\NewlyCertified;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramActiveInstructor;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Who is active for each program (docs/design.md CERT-11): a row for a program and a person, chosen from the
 * people on its list of instructors. A person is active while they have a row and are on the list, so a
 * row of a person whose holding has ended answers nothing until they hold it again (P6). A person newly
 * certified to teach a program is made active at once, however they were certified ({@see NewlyCertified}),
 * and a renewal makes no row. Each row is written and removed through the audit path, in the caller's
 * transaction. It reads the database alone, since the list's own check asks the certifications part,
 * which asks this.
 *
 * While the migration that adds the table is pending ({@see ProgramActiveInstructorsTable}), everyone on a
 * list is answered active and nothing is written.
 */
final readonly class ProgramActiveInstructors implements NewlyCertified
{
    /**
     * @param  ConnectionResolverInterface  $connections  Reads which of some people have a row, in one statement. Its default connection is asked at each call.
     * @param  ProgramActiveInstructorsTable  $table  Whether the table is there yet.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ProgramActiveInstructorsTable $table,
    ) {}

    /**
     * Make the person active for each program that names the certification for its teachers, where they
     * are not already.
     *
     * @param  int  $certificationKey  The certification's row key.
     * @param  int  $personKey  The person's row key.
     */
    #[\Override]
    public function handleCertified(int $certificationKey, int $personKey): void
    {
        if (! $this->table->isThere()) {
            return;
        }
        foreach (Program::query()->where('instructor_certification_id', $certificationKey)->orderBy('id')->pluck('id')->all() as $programKey) {
            $this->make((int) $programKey, $personKey);
        }
    }

    /**
     * Make a person active for a program, where they are not already.
     *
     * @param  int  $programKey  The program's row key.
     * @param  int  $personKey  The person's row key.
     */
    public function make(int $programKey, int $personKey): void
    {
        if (! $this->table->isThere() || ProgramActiveInstructor::query()->where('program_id', $programKey)->where('person_id', $personKey)->exists()) {
            return;
        }
        (new ProgramActiveInstructor(['program_id' => $programKey, 'person_id' => $personKey]))->save();
    }

    /**
     * Make a person not active for a program, where they are.
     *
     * @param  int  $programKey  The program's row key.
     * @param  int  $personKey  The person's row key.
     */
    public function end(int $programKey, int $personKey): void
    {
        if (! $this->table->isThere()) {
            return;
        }
        foreach (ProgramActiveInstructor::query()->where('program_id', $programKey)->where('person_id', $personKey)->lockForUpdate()->get()->all() as $row) {
            $row->delete();
        }
    }

    /**
     * Which of some people on a program's list are active for it, read in one statement. The caller has
     * found them on the list: a row alone does not make a person active.
     *
     * @param  int  $programKey  The program's row key.
     * @param  list<int>  $personKeys  The people's row keys, each on the list.
     * @return list<int> The row keys of those active, each once.
     */
    public function activeAmong(int $programKey, array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        if (! $this->table->isThere()) {
            return array_values(array_unique($personKeys));
        }

        return array_values(array_map(intval(...), $this->connections->connection()->table('program_active_instructors')
            ->where('program_id', $programKey)
            ->whereIn('person_id', array_values(array_unique($personKeys)))
            ->orderBy('person_id')
            ->pluck('person_id')->all()));
    }
}
