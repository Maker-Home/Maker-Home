<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The presses of the kit's page of parts that act in place (/components/inPlace,
 * App\Http\Controllers\Kit\SendInPlaceSample), each a form of the page sent to its own address: a check-in
 * in the long list, the note's form in the modal, the guests' Fewer and More on their sheet, a file's
 * Delete behind its confirm box, Put them back, a press the sample always refuses, a press whose
 * answer a test or a person can lose on its way back, a press the sample answers with a fault, the
 * press of a form that is a page of its own, the two routes one form sends to by its two buttons, the
 * press whose answer draws a part that holds what would run a script, Start and its Undo, each of which
 * takes its own button away, Show the code and its Close, which open and close a revealed panel, and
 * Count, a press beside a part that reads itself again every second, whose notice is always said.
 */
enum KitInPlacePress: string
{
    case CheckIn = 'checkIn';
    case Note = 'note';
    case Fewer = 'fewer';
    case More = 'more';
    case Delete = 'delete';
    case PutBack = 'putBack';
    case Refuse = 'refuse';
    case Lost = 'lost';
    case Fail = 'fail';
    case Plain = 'plain';
    case First = 'first';
    case Second = 'second';
    case Hostile = 'hostile';
    case Start = 'start';
    case Code = 'code';
    case Count = 'count';
}
