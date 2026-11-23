<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\AccessArea;
use App\ApiClient\ApiClient;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Omitted;
use App\ApiClient\PlaceRequirement;
use App\ApiClient\Refusal;
use App\ApiClient\RequirementInput;
use App\ApiClient\SetAreaRequirementsRequest;
use App\ApiClient\SetAreaRequirementsRequestCertifications;
use App\ApiClient\SetToolRequirementsRequest;
use App\ApiClient\Tool;
use App\Support\Admin\PlaceShown;

/**
 * What a tool or an area requires, as the Requires card on its page sets it (docs/design.md CERT-2,
 * setToolRequirements, setAreaRequirements): the operations take the place's own list whole, so Add and
 * Remove each send the list the place's read gave with one certification added or taken away. A tool's
 * own certifications are each asked of everyone who uses it; an area's own each say whether the area
 * marks it as required. One from an area above is that area's to set, and is never sent. An area's
 * agreements and ID check (ACC-30) go in the same call, whole, where its Requirements form sends them, and
 * are left out, and so unchanged, where Add and Remove send the certifications alone.
 */
final readonly class PlaceRequirements
{
    /** How many certifications a place lists of its own at most, as the operations allow. */
    public const int MOST = 10;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The place's own requirements, as its read gave them, by certification id: whether each is marked
     * as required. Those from an area above are left out.
     *
     * @param  PlaceShown  $place  The place, as read.
     * @return array<string, bool>
     */
    public static function own(PlaceShown $place): array
    {
        $own = [];
        foreach ($place->requirements ?? [] as $requirement) {
            if ($requirement->area === null) {
                $own[$requirement->certification->id] = $requirement->required;
            }
        }

        return $own;
    }

    /**
     * The place's own requirements alone, as its card lists them.
     *
     * @param  PlaceShown  $place  The place, as read.
     * @return list<PlaceRequirement>
     */
    public static function ownRows(PlaceShown $place): array
    {
        return array_values(array_filter($place->requirements ?? [], static fn (PlaceRequirement $one): bool => $one->area === null));
    }

    /**
     * The requirements an area above marks as required, as its card lists them, nearest area first.
     *
     * @param  PlaceShown  $place  The place, as read.
     * @return list<PlaceRequirement>
     */
    public static function fromAbove(PlaceShown $place): array
    {
        return array_values(array_filter($place->requirements ?? [], static fn (PlaceRequirement $one): bool => $one->area !== null));
    }

    /**
     * Set the place's own list whole, with the place's version tag the form was drawn with, so a list
     * changed meanwhile is refused and not overwritten.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $placeId  Its id.
     * @param  array<string, bool>  $own  Each certification it lists, by id, and for an area whether it marks it as required; ignored for a tool.
     * @param  string  $etag  The place's tag as the form sent it (App\Support\Admin\RecordTags::sent()).
     * @param  list<RequirementInput>|Omitted  $areaRequirements  For an area, its agreements and ID check whole, in order; left out, they stay as they are. Ignored for a tool.
     */
    public function setRequirements(HardwareLocationType $type, string $placeId, array $own, string $etag, array|Omitted $areaRequirements = Omitted::Field): Tool|AccessArea|Refusal
    {
        if ($type === HardwareLocationType::Tool) {
            return $this->api->setToolRequirements($placeId, new SetToolRequirementsRequest(array_map('strval', array_keys($own))), $etag);
        }
        $certifications = [];
        foreach ($own as $certificationId => $required) {
            $certifications[] = new SetAreaRequirementsRequestCertifications((string) $certificationId, $required);
        }

        return $this->api->setAreaRequirements($placeId, new SetAreaRequirementsRequest($certifications, $areaRequirements), $etag);
    }

    /**
     * The operation that sets a place's list, for the log and for a reauthentication.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     */
    public static function operation(HardwareLocationType $type): string
    {
        return $type === HardwareLocationType::Tool ? 'setToolRequirements' : 'setAreaRequirements';
    }

    /**
     * The path parameters a reauthentication for setting a place's list names.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $placeId  Its id.
     * @return array<string, string>
     */
    public static function pathParameters(HardwareLocationType $type, string $placeId): array
    {
        return [$type->value.'Id' => $placeId];
    }
}
