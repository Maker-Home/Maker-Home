<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\ApiClient\CreateItemRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Store\ItemInput;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

final class ItemInputTest extends TestCase
{
    /**
     * An item form as it is sent.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @param  string  $currency  The organization's currency.
     */
    private static function form(array $fields = [], string $currency = 'USD'): ItemInput
    {
        return new ItemInput(Request::create('/admin/store', 'POST', [
            'name' => 'Storage tote', 'description' => '  A tote on the rack.  ', 'donation' => '0', 'price' => ['monthly' => '5', 'yearly' => '50.50'], 'takenBy' => 'membersInGoodStanding',
            'gracePeriodDays' => '14', 'numbered' => '1', 'offered' => '1', ...$fields,
        ]), $currency);
    }

    public function test_a_new_item_is_sent_with_each_price_in_minor_units_of_the_organizations_currency_and_its_grace_in_seconds(): void
    {
        $made = self::form()->toCreate();

        $this->assertInstanceOf(CreateItemRequest::class, $made);
        $this->assertSame(['name' => 'Storage tote', 'prices' => [['term' => 'monthly', 'price' => 500], ['term' => 'yearly', 'price' => 5050]],
            'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 14 * ItemInput::DAY, 'description' => 'A tote on the rack.', 'donation' => false, 'offered' => true], $made->toArray());
        $this->assertInstanceOf(Refusal::class, self::form([], 'JPY')->toCreate(), 'A currency with no decimals refuses 50.50.');
    }

    public function test_a_donation_of_any_amount_is_sent_with_no_amount_for_each_term_ticked(): void
    {
        $made = self::form(['donation' => '1', 'numbered' => '0', 'price' => ['once' => '', 'monthly' => '', 'yearly' => ''], 'anyAmount' => ['once' => '1', 'monthly' => '1'], 'takenBy' => 'anyone'])->toCreate();

        $this->assertInstanceOf(CreateItemRequest::class, $made);
        $sent = $made->toArray();
        $this->assertSame([['term' => 'once', 'price' => null], ['term' => 'monthly', 'price' => null]], $sent['prices']);
        $this->assertTrue($sent['donation']);
        $this->assertFalse($sent['numbered']);
        $this->assertSame('anyone', $sent['takenBy']);
    }

    public function test_a_change_sends_every_field_but_the_donation_and_numbered_and_a_price_left_empty_takes_its_term_off(): void
    {
        $change = self::form(['price' => ['monthly' => '', 'yearly' => '50'], 'offered' => null, 'description' => ''])->toChange();

        $this->assertNotInstanceOf(Refusal::class, $change);
        $this->assertSame(['name' => 'Storage tote', 'description' => null, 'prices' => [['term' => 'yearly', 'price' => 5000]], 'takenBy' => 'membersInGoodStanding',
            'gracePeriodSeconds' => 14 * ItemInput::DAY, 'offered' => false], $change->toArray());
    }

    public function test_what_cannot_be_sent_is_answered_as_malformed_on_its_field(): void
    {
        $cases = [
            'prices' => ['price' => ['monthly' => '', 'yearly' => '']],
            'price.monthly' => ['price' => ['monthly' => '5.001']],
            'price.yearly' => ['price' => ['yearly' => '5'], 'anyAmount' => ['yearly' => '1']],
            'gracePeriodSeconds' => ['gracePeriodDays' => '366'],
            'takenBy' => ['takenBy' => 'everyone'],
        ];
        foreach ($cases as $field => $fields) {
            $refused = self::form($fields)->toCreate();
            $this->assertInstanceOf(Refusal::class, $refused, $field);
            $this->assertSame('malformed', $refused->error->code);
            $this->assertArrayHasKey($field, (array) $refused->error->fields, $field);
        }
    }
}
