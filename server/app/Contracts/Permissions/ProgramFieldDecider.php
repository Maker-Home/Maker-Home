<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Support\Api\Caller;
use App\Support\Permissions\ProgramFieldAccess;
use App\Support\Programs\EditableFieldItem;

/**
 * Which of a person's fields a caller may set as their instructor through a program (docs/design.md EVT-1,
 * MEM-13, PRM-5), as the permission function answers it, the one decider: the person is the caller's
 * student through a program, the program lists the field, the caller is on its list of instructors, and
 * holds `members.programField.edit` within it, live. Every use asks it here: the read of the fields, the set
 * of the private photo and the set of the other fields. Which items of one program's list a caller may set
 * for a person, by teaching them or by the field's own set, is asked here too, by the read that names the
 * program and by the set through it, so the two never disagree.
 */
interface ProgramFieldDecider
{
    /**
     * What the caller may set of the person through programs, and so read: nothing for their own record, a
     * key, a token issued for one record, or while their roles' powers are not live. A yes stamps the
     * holdings it used and notes the programs for the audit of the request's writes.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     * @param  ?int  $programKey  Through this program alone; null for any.
     */
    public function getProgramFieldAccess(Caller $caller, Person $person, ?int $programKey = null): ProgramFieldAccess;

    /**
     * The items of one program's list that the caller may set for the person now, in the list's order: each
     * one the caller sets as the person's instructor through the program ({@see getProgramFieldAccess()}), and each
     * one the caller sets by the field's own set for every person, where they see the class of its value
     * (the private photo is given to whoever may set it). Nothing for a retired program, a program that lists
     * nothing or the caller's own record, which for a key is its maker's; nothing by the field's own set
     * from a program the caller may not read. Asking stamps no holding by the field's own set and notes
     * nothing of it.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     * @param  Program  $program  The program.
     */
    public function getSettableAccess(Caller $caller, Person $person, Program $program): ProgramFieldAccess;

    /**
     * What the set through a program takes, as {@see getSettableAccess()} answers: where it gives every item
     * sent, the set is a use, so the program is noted for the request's writes and each item given by the
     * field's own set stamps the holdings that give that set; where it refuses one, nothing more.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     * @param  Program  $program  The program.
     * @param  list<EditableFieldItem>  $items  The items sent.
     */
    public function getTakenAccess(Caller $caller, Person $person, Program $program, array $items): ProgramFieldAccess;
}
