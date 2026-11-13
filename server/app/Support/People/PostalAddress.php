<?php

declare(strict_types=1);

namespace App\Support\People;

/**
 * A postal address (docs/design.md MEM-13): one to three lines, the city, the region, the postal code
 * and the ISO 3166 two-letter country code, each as the person wrote it. A value object; the form
 * request checks the shape before one is made.
 */
final readonly class PostalAddress
{
    /**
     * @param  list<string>  $lines  One to three lines.
     * @param  string  $city  The city or town.
     * @param  string  $region  The state, county or province.
     * @param  string  $postalCode  The postal code.
     * @param  string  $country  The two-letter country code.
     *
     * @throws \InvalidArgumentException When there is no line, or more than three.
     */
    public function __construct(
        public array $lines,
        public string $city,
        public string $region,
        public string $postalCode,
        public string $country,
    ) {
        if ($lines === [] || count($lines) > 3) {
            throw new \InvalidArgumentException('A postal address has one to three lines.');
        }
    }
}
