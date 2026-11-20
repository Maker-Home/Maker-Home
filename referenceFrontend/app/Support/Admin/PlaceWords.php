<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\HardwareLocationType;

/**
 * The words the pages of tools and areas use (docs/design.md ACC-29, ACC-12): the record's name for each
 * type, its address on this site, and its status in words.
 */
final class PlaceWords
{
    /**
     * A type's word, as a heading or a button says it: `Tool`, `Area`.
     *
     * @param  HardwareLocationType  $type  The type.
     */
    public static function noun(HardwareLocationType $type): string
    {
        return $type === HardwareLocationType::Tool ? 'Tool' : 'Area';
    }

    /**
     * A type's word in a sentence, with its article: `a tool`, `an area`.
     *
     * @param  HardwareLocationType  $type  The type.
     */
    public static function one(HardwareLocationType $type): string
    {
        return $type === HardwareLocationType::Tool ? 'a tool' : 'an area';
    }

    /**
     * The plural, as a page's title says it: `Tools`, `Areas`.
     *
     * @param  HardwareLocationType  $type  The type.
     */
    public static function plural(HardwareLocationType $type): string
    {
        return $type === HardwareLocationType::Tool ? 'Tools' : 'Areas';
    }

    /**
     * The start of the name of each of a type's routes: `admin.tools.`, `admin.areas.`.
     *
     * @param  HardwareLocationType  $type  The type.
     */
    public static function routes(HardwareLocationType $type): string
    {
        return $type === HardwareLocationType::Tool ? 'admin.tools.' : 'admin.areas.';
    }

    /**
     * The status in words: `In service`, or `Out of service` and its reason.
     *
     * @param  PlaceShown  $place  The tool or the area.
     */
    public static function status(PlaceShown $place): string
    {
        return $place->inService ? 'In service' : 'Out of service: '.($place->outOfServiceReason ?? '');
    }

    /**
     * Why a person may not delete an area for what would move with it, the words its Delete is drawn
     * disabled with (ACC-29, PRM-7): deleting an area moves its tools and hardware, and nobody moves
     * through it what they could not move by itself. Null where they may move all that is shown of it.
     *
     * @param  bool  $hasTools  Whether a tool that is not deleted is in it.
     * @param  bool  $hasHardware  Whether hardware is located at it.
     * @param  bool  $mayMoveTools  Whether the person holds the permission to manage tools.
     * @param  bool  $mayMoveHardware  Whether the person holds the permission to manage hardware.
     */
    public static function retireLacking(bool $hasTools, bool $hasHardware, bool $mayMoveTools, bool $mayMoveHardware): ?string
    {
        return match (true) {
            $hasTools && ! $mayMoveTools => 'You do not have permission to move the tools in it.',
            $hasHardware && ! $mayMoveHardware => 'You do not have permission to move the hardware in it.',
            default => null,
        };
    }
}
