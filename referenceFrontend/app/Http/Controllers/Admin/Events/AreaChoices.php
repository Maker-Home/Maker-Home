<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\AccessAreaList;
use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;

/**
 * The areas the list of events is filtered by (docs/design.md ADM-1, listAreas): the API's, asked only
 * of a person who may see areas, up to the largest page it gives.
 */
final readonly class AreaChoices implements RecordChoices
{
    /** The most areas offered: the largest page the API gives. */
    private const int AREAS = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
    ) {}

    /**
     * The areas, each name by its id.
     *
     * @return ?array<string, string> Null where the person may not see areas, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        if (! $this->access->holds(PermissionKey::AccessAreaView)) {
            return null;
        }
        $areas = $this->api->listAreas(limit: self::AREAS);
        if (! $areas instanceof AccessAreaList) {
            return null;
        }
        $choices = [];
        foreach ($areas->items as $area) {
            $choices[$area->id] = $area->name;
        }

        return $choices;
    }
}
