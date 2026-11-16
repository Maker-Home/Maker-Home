<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\ApiClient\CreateServiceRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Services\ServiceInput;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

final class ServiceInputTest extends TestCase
{
    /**
     * A service form as it is sent.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     */
    private static function form(array $fields = []): ServiceInput
    {
        return new ServiceInput(Request::create('/admin/services', 'POST', [
            'name' => 'Storage tote', 'price' => ['monthly' => '5', 'yearly' => '50.50'], 'currency' => 'usd', 'takenBy' => 'membersInGoodStanding',
            'gracePeriodDays' => '14', 'numbered' => '1', 'offered' => '1', ...$fields,
        ]));
    }

    public function test_a_new_service_is_sent_with_each_price_in_minor_units_and_its_grace_in_seconds(): void
    {
        $made = self::form()->toCreate();

        $this->assertInstanceOf(CreateServiceRequest::class, $made);
        $this->assertSame(['name' => 'Storage tote', 'terms' => [['term' => 'monthly', 'price' => ['amount' => 500, 'currency' => 'USD']], ['term' => 'yearly', 'price' => ['amount' => 5050, 'currency' => 'USD']]],
            'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 14 * ServiceInput::DAY, 'offered' => true], $made->toArray());
    }

    public function test_a_change_sends_every_field_but_whether_it_is_numbered_and_a_price_left_empty_takes_its_term_off(): void
    {
        $change = self::form(['price' => ['monthly' => '', 'yearly' => '50'], 'offered' => null])->toChange();

        $this->assertNotInstanceOf(Refusal::class, $change);
        $this->assertSame(['name' => 'Storage tote', 'terms' => [['term' => 'yearly', 'price' => ['amount' => 5000, 'currency' => 'USD']]], 'takenBy' => 'membersInGoodStanding',
            'gracePeriodSeconds' => 14 * ServiceInput::DAY, 'offered' => false], $change->toArray());
    }

    public function test_what_cannot_be_sent_is_answered_as_malformed_on_its_field(): void
    {
        $cases = [
            'terms' => ['price' => ['monthly' => '', 'yearly' => '']],
            'price.monthly' => ['price' => ['monthly' => '5.001']],
            'currency' => ['currency' => 'dollars'],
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
