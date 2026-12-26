<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Contracts\Permissions\ProgramFieldDecider;
use App\Http\Resources\Programs\EditableField;
use App\Support\Contract\Example;
use App\Support\Permissions\ProgramFieldAccess;
use App\Support\Programs\EditableFieldItem;

/**
 * Which of the fields a program lists the caller may set for the person now, as the person's read answers
 * it for the program it names (EVT-1, MEM-13): the one decider's answer
 * ({@see ProgramFieldDecider::getSettableAccess()}), which the set through the program
 * asks again. It names fields and never their values.
 */
#[Example(['program' => 'Jx4pS9mC'])]
final readonly class PersonProgramFields
{
    /**
     * @param  string  $program  The program's id, as the read named it.
     * @param  list<EditableField>  $settable  The items of the program's list the caller may set for the person now, in the list's order; empty where the program names none they may set, or no program they may read.
     */
    public function __construct(
        public string $program,
        public array $settable,
    ) {}

    /**
     * The answer for a program named, as the decider answers it.
     *
     * @param  string  $program  The program's id, as named.
     * @param  ProgramFieldAccess  $authorization  What the caller may set of the person through it.
     */
    public static function of(string $program, ProgramFieldAccess $authorization): self
    {
        return new self($program, array_map(static fn (EditableFieldItem $item): EditableField => EditableField::of($item), $authorization->items));
    }
}
