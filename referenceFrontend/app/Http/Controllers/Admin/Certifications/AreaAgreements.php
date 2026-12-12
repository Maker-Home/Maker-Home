<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Support\Admin\PlaceShown;

/**
 * The agreements that the areas not retired require (docs/design.md ACC-30, CERT-15), by their document's id:
 * what an area requires to be there is set on the area, and a certification's page does not offer it as the
 * certification's own requirement or document. Read from each area the page listed, every read sent in one
 * round; where the areas were not listed, none is known and nothing is left out.
 */
final readonly class AreaAgreements
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The ids of the documents the areas require to be signed.
     *
     * @param  list<PlaceShown>  $listed  The areas the page listed.
     * @return list<string>
     */
    public function ids(array $listed): array
    {
        $asked = [];
        foreach ($listed as $area) {
            if (! $area->retired) {
                $asked[] = $this->pool->readArea($area->id);
            }
        }
        $ids = [];
        foreach ($asked as $call) {
            $area = $call->answer();
            if ($area instanceof Refusal) {
                continue;
            }
            foreach ($area->requirements ?? [] as $requirement) {
                if ($requirement->document !== null) {
                    $ids[$requirement->document->id] = true;
                }
            }
        }

        return array_keys($ids);
    }
}
