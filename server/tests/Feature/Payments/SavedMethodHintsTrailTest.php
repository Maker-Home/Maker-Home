<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\Catalogue\VisibilityClass;
use Tests\Support\Audit\PersonFieldTrail;

/**
 * A saved method's brand, last four digits and expiry are sensitive fields of the person who saved it
 * (docs/design.md AUD-7, AUD-9, PAY-3): each value is kept apart from the entry, read in the trail by
 * whoever may see the person's money, and removed with the record's kept-apart values.
 */
final class SavedMethodHintsTrailTest extends PaymentsTestCase
{
    use PersonFieldTrail;

    public function test_a_saved_methods_hints_are_kept_apart_read_by_the_money_class_and_removable(): void
    {
        $person = $this->people->person();

        $method = $this->savedFake($person, $this->fakePlugin());

        $this->assertNotNull($method->brand);
        $this->assertNotNull($method->last_four);
        $this->assertNotNull($method->expiry_month);
        $this->assertNotNull($method->expiry_year);
        $this->assertPersonFieldsKeptApart('paymentMethod', $method->public_id, $person->public_id, [
            'brand' => [$method->brand, VisibilityClass::Money],
            'lastFour' => [$method->last_four, VisibilityClass::Money],
            'expiryMonth' => [$method->expiry_month, VisibilityClass::Money],
            'expiryYear' => [$method->expiry_year, VisibilityClass::Money],
        ]);
    }
}
