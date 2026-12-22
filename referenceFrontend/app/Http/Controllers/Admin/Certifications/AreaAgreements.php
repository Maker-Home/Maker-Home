<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\Support\Admin\PlaceShown;

/**
 * The agreements that the areas not retired require (docs/design.md ACC-30, CERT-15), by their document's id:
 * what an area requires to be there is set on the area, and a certification's page does not offer it as the
 * certification's own requirement or document. Read from the rows of the list of areas the page already read,
 * each of which carries what it requires, so no area is read alone; where the areas were not listed, none is
 * known and nothing is left out.
 */
final readonly class AreaAgreements
{
    /**
     * The ids of the documents the areas require to be signed.
     *
     * @param  list<PlaceShown>  $listed  The areas the page listed.
     * @return list<string>
     */
    public function ids(array $listed): array
    {
        $ids = [];
        foreach ($listed as $area) {
            if ($area->retired) {
                continue;
            }
            foreach ($area->areaRequirements ?? [] as $requirement) {
                if ($requirement->document !== null) {
                    $ids[$requirement->document->id] = true;
                }
            }
        }

        return array_keys($ids);
    }
}
