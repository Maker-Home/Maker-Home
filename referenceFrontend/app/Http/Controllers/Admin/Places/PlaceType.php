<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\HardwareLocationType;
use Illuminate\Http\Request;

/**
 * Which of the two a page of tools and areas is for (docs/design.md ACC-29): its route says so, by the
 * default `type`, so one controller serves the Tools pages and the Areas pages alike.
 */
final class PlaceType
{
    /**
     * The type a request's route names.
     *
     * @param  Request  $request  The request.
     *
     * @throws \LogicException When the route names none, which no route of tools or areas leaves out.
     */
    public static function of(Request $request): HardwareLocationType
    {
        $type = $request->route('type');

        return is_string($type) ? HardwareLocationType::from($type) : throw new \LogicException('A route of tools or areas says which by its type.');
    }

    /**
     * The tool's or the area's id a request's path names; null for a path that names none, as a new
     * one's form. It is read by name, since the route's defaults stand beside it among the parameters.
     *
     * @param  Request  $request  The request.
     */
    public static function id(Request $request): ?string
    {
        $id = $request->route('placeId');

        return is_string($id) ? $id : null;
    }

    /**
     * The id a request's path names, where it always names one.
     *
     * @param  Request  $request  The request.
     *
     * @throws \LogicException When it names none, which no such route leaves out.
     */
    public static function requiredId(Request $request): string
    {
        return self::id($request) ?? throw new \LogicException('The route names a tool or an area.');
    }
}
