<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\AccessAreaList;
use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;
use Illuminate\Container\Attributes\Scoped;

/**
 * The areas the list of sessions is filtered by (docs/design.md ADM-1, listAreas): the API's, asked only
 * of a person who may see areas, up to the largest page it gives.
 */
#[Scoped]
final class AreaChoices implements RecordChoices
{
    /** The most areas offered: the largest page the API gives. */
    private const int AREAS = 200;

    /** Whether the read has been asked in this request. */
    private bool $askedOnce = false;

    /** @var ?PendingCall<AccessAreaList> The read asked; null until it is, or where the person may not make it. */
    private ?PendingCall $asked = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
    ) {}

    /**
     * Ask for the read the choices are made of, in the request's pool, once, where the person may make it.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->askedOnce) {
            return;
        }
        $this->askedOnce = true;
        if ($this->access->mayCall('listAreas')) {
            $this->asked = $this->pool->listAreas(limit: self::AREAS);
        }
    }

    /**
     * The areas, each name by its id.
     *
     * @return ?array<string, string> Null where the person may not see areas, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        $this->ask();
        $areas = $this->asked?->answer();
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
