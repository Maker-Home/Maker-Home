<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\ApiClient\CreateItemRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Store\ItemInput;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * What an item's form sends: each price in minor units of the organization's currency, the grace in seconds, a donation
 * of any amount with no amount, and a malformed field answered on its field.
 */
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
            'name' => 'Storage bin', 'description' => '  A tote on the rack.  ', 'donation' => '0', 'prices' => [['term' => 'monthly', 'amount' => '5'], ['term' => 'yearly', 'amount' => '50.50'], ['term' => 'once', 'amount' => '']], 'takenBy' => 'membersInGoodStanding',
            'gracePeriodDays' => '14', 'numbered' => '1', 'offered' => '1', 'shownInStore' => '1', ...$fields,
        ]), $currency);
    }

    public function test_a_new_item_is_sent_with_each_price_in_minor_units_of_the_organizations_currency_and_its_grace_in_seconds(): void
    {
        $made = self::form()->toCreate();

        $this->assertInstanceOf(CreateItemRequest::class, $made);
        $this->assertSame(['name' => 'Storage bin', 'prices' => [['term' => 'monthly', 'price' => 500], ['term' => 'yearly', 'price' => 5050]],
            'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 14 * ItemInput::DAY, 'description' => 'A tote on the rack.', 'donation' => false, 'offered' => true, 'shownInStore' => true], $made->toArray());
        $this->assertInstanceOf(Refusal::class, self::form([], 'JPY')->toCreate(), 'A currency with no decimals refuses 50.50.');
    }

    public function test_a_donation_of_any_amount_is_sent_with_no_amount_for_each_term_ticked(): void
    {
        $made = self::form(['donation' => '1', 'numbered' => '0', 'prices' => [['term' => 'once', 'amount' => '', 'anyAmount' => '1'], ['term' => 'once', 'amount' => '1.50'], ['term' => 'once', 'amount' => '1'],
            ['term' => 'monthly', 'amount' => '', 'anyAmount' => '1'], ['term' => 'yearly', 'amount' => '']], 'takenBy' => 'anyone'])->toCreate();

        $this->assertInstanceOf(CreateItemRequest::class, $made);
        $sent = $made->toArray();
        $this->assertSame([['term' => 'once', 'price' => null], ['term' => 'once', 'price' => 150], ['term' => 'once', 'price' => 100], ['term' => 'monthly', 'price' => null]], $sent['prices'], 'A term may stand more than once, and an empty row is ignored.');
        $this->assertTrue($sent['donation']);
        $this->assertFalse($sent['numbered']);
        $this->assertSame('anyone', $sent['takenBy']);
    }

    public function test_a_change_sends_every_field_but_the_donation_and_numbered_and_a_row_left_empty_is_left_out(): void
    {
        $change = self::form(['prices' => [['term' => 'yearly', 'amount' => '50'], ['term' => 'monthly', 'amount' => '']], 'offered' => null, 'description' => ''])->toChange();

        $this->assertNotInstanceOf(Refusal::class, $change);
        $this->assertSame(['name' => 'Storage bin', 'description' => null, 'prices' => [['term' => 'yearly', 'price' => 5000]], 'takenBy' => 'membersInGoodStanding',
            'gracePeriodSeconds' => 14 * ItemInput::DAY, 'offered' => false, 'shownInStore' => true], $change->toArray());
    }

    public function test_what_cannot_be_sent_is_answered_as_malformed_on_its_field(): void
    {
        $cases = [
            'prices' => ['prices' => [['term' => 'monthly', 'amount' => ''], ['term' => 'yearly', 'amount' => '']]],
            'prices.0.amount' => ['prices' => [['term' => 'monthly', 'amount' => '5.001']]],
            'prices.1.amount' => ['prices' => [['term' => 'monthly', 'amount' => '5'], ['term' => 'yearly', 'amount' => '5', 'anyAmount' => '1']]],
            'prices.0.term' => ['prices' => [['term' => 'weekly', 'amount' => '5']]],
            'gracePeriodSeconds' => ['gracePeriodDays' => '366'],
            'takenBy' => ['takenBy' => 'everyone'],
        ];
        foreach ($cases as $field => $fields) {
            $refused = self::form($fields)->toCreate();
            $this->assertInstanceOf(Refusal::class, $refused, $field);
            $this->assertSame('invalidArgument', $refused->error->code);
            $this->assertArrayHasKey($field, (array) $refused->error->fields, $field);
        }
    }
}
