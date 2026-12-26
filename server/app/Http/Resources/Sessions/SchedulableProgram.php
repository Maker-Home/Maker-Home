<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

use App\Support\Contract\Example;
use App\Support\PublicId;
use App\Support\Sessions\ProgramDetails;

/**
 * A program a person may schedule a session of (EVT-11, EVT-1): its id, its name, and its length.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'CNC router basics', 'lengthSeconds' => 10800])]
final readonly class SchedulableProgram
{
    /**
     * @param  PublicId  $id  The program's id.
     * @param  string  $name  Its name, which is the title of every session of it.
     * @param  ?int  $lengthSeconds  How long a session of it lasts, in seconds, so a session sent with its start alone ends then; null where the program states none, and a session is then sent with its end.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public ?int $lengthSeconds,
    ) {}

    /**
     * The answer for a program.
     *
     * @param  ProgramDetails  $program  The program.
     *
     * @throws \LogicException When the program's public id is not one.
     */
    public static function of(ProgramDetails $program): self
    {
        $id = PublicId::fromText($program->id);
        if (! $id instanceof PublicId) {
            throw new \LogicException('A program on record has a public id.');
        }

        return new self($id, $program->name, $program->lengthSeconds);
    }
}
