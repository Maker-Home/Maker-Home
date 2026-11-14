<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Models\Pricing\TaxClass;

/**
 * The tax class a path names by its key (docs/design.md PAY-66): the key, and the class where one is
 * kept under it. A key no class has yet is still a place to put one, since a class is set by its key.
 */
final readonly class TaxClassInPath
{
    /**
     * @param  string  $key  The key, as the path gave it.
     * @param  ?TaxClass  $class  The class kept under it; null while there is none.
     */
    public function __construct(
        public string $key,
        public ?TaxClass $class,
    ) {}
}
