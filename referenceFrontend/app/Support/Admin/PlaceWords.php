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
}
