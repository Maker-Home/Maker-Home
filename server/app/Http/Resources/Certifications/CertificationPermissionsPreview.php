<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Enums\Catalogue\Permission;
use App\Support\Certifications\CertificationPermissionsPreview as Preview;
use App\Support\Contract\Example;

/**
 * What setting a certification's permissions would do, as the API gives it (PRM-3, PRM-7): how many
 * hold it now and what each of them would gain and lose, worked out within where its permissions reach now
 * and would reach.
 */
#[Example(['holdersNow' => 38, 'gained' => ['access.tool.use'], 'lost' => []])]
final readonly class CertificationPermissionsPreview
{
    /**
     * @param  int  $holdersNow  How many people hold the certification now, current or due for renewal.
     * @param  list<Permission>  $gained  The permissions a holder would gain, or gain on more records, in the catalogue's order.
     * @param  list<Permission>  $lost  The permissions a holder would lose, or lose on some records, in the catalogue's order.
     */
    public function __construct(
        public int $holdersNow,
        public array $gained,
        public array $lost,
    ) {}

    /**
     * The answer for a preview.
     *
     * @param  Preview  $preview  The preview.
     */
    public static function of(Preview $preview): self
    {
        return new self($preview->holdersNow, $preview->gained, $preview->lost);
    }
}
