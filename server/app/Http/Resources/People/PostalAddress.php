<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Support\Contract\Example;
use App\Support\People\PostalAddress as PostalAddressValue;

/**
 * A postal address, as the API gives it (MEM-13).
 */
#[Example(['lines' => ['1 Sample Street', 'Suite 3'], 'city' => 'Sampletown', 'region' => 'FL', 'postalCode' => '33601', 'country' => 'US'])]
final readonly class PostalAddress
{
    /**
     * @param  list<string>  $lines  One to three lines.
     * @param  string  $city  The city or town.
     * @param  string  $region  The state, county or province.
     * @param  string  $postalCode  The postal code.
     * @param  string  $country  An ISO 3166 two-letter country code.
     */
    public function __construct(
        public array $lines,
        public string $city,
        public string $region,
        public string $postalCode,
        public string $country,
    ) {}

    /**
     * The answer for an address, or null for none.
     *
     * @param  ?PostalAddressValue  $address  The address.
     */
    public static function of(?PostalAddressValue $address): ?self
    {
        return $address === null ? null : new self($address->lines, $address->city, $address->region, $address->postalCode, $address->country);
    }
}
