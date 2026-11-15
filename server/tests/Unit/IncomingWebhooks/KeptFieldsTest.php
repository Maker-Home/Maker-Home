<?php

declare(strict_types=1);

namespace Tests\Unit\IncomingWebhooks;

use App\Support\IncomingWebhooks\KeptFields;
use PHPUnit\Framework\TestCase;

/**
 * What of a JSON call a receiver keeps (docs/design.md INT-9, PAY-1, PAY-3): each rule of the class's
 * header, and in each case nothing the list does not name is kept.
 */
final class KeptFieldsTest extends TestCase
{
    public function test_a_name_alone_keeps_text_a_number_true_false_and_null_and_never_an_object_or_a_list(): void
    {
        $body = (string) json_encode(['id' => 'evt_1', 'amount' => 1800, 'rate' => 1.5, 'live' => false, 'note' => null, 'card' => ['last4' => '4242', 'bin' => '424242'], 'lines' => [['bin' => '424242']], 'name' => 'A payer']);

        $kept = KeptFields::ofJson($body, ['id', 'amount', 'rate', 'live', 'note', 'card', 'lines', 'missing']);

        $this->assertSame('{"id":"evt_1","amount":1800,"rate":1.5,"live":false,"note":null}', $kept);
        $this->assertStringNotContainsString('424242', $kept);
        $this->assertStringNotContainsString('A payer', $kept, 'A field the list does not name is never kept.');
    }

    public function test_a_number_too_large_to_be_read_is_left_out_and_what_is_kept_is_still_written(): void
    {
        $kept = KeptFields::ofJson('{"id":"evt_2","amount":1e999,"total":{"value":-1e999}}', ['id', 'amount', 'total' => ['value']]);

        $this->assertSame('{"id":"evt_2","total":{}}', $kept);
    }

    public function test_a_name_with_a_list_keeps_an_object_and_only_what_its_list_names_inside_it(): void
    {
        $body = (string) json_encode(['amount' => ['value' => 1800, 'currency' => 'USD', 'cardholder' => 'A payer'], 'empty' => [], 'listed' => [1, 2], 'text' => 'not an object']);

        $kept = KeptFields::ofJson($body, ['amount' => ['value', 'currency'], 'empty' => ['value'], 'listed' => ['value'], 'text' => ['value']]);

        $this->assertSame('{"amount":{"value":1800,"currency":"USD"},"empty":{}}', $kept, 'An object of nothing kept is still an object; a list or a text where an object is named is left out.');
    }

    public function test_a_name_ending_in_brackets_keeps_a_list_of_objects_each_by_its_list_and_leaves_out_what_is_not_an_object(): void
    {
        $body = (string) json_encode(['errors' => [['code' => 'E1', 'detail' => 'Card 4242'], 'a text', 7, ['code' => 'E2']], 'single' => ['code' => 'E3']]);

        $kept = KeptFields::ofJson($body, ['errors[]' => ['code'], 'single[]' => ['code']]);

        $this->assertSame('{"errors":[{"code":"E1"},{"code":"E2"}]}', $kept);
        $this->assertStringNotContainsString('4242', $kept);
        $this->assertStringNotContainsString('E3', $kept, 'An object where a list is named is left out.');
    }

    public function test_a_body_that_is_not_a_json_object_keeps_an_empty_object(): void
    {
        foreach (['[{"id":"evt_3"}]', 'null', '"evt_3"', 'not JSON at all', '', '{}'] as $body) {
            $this->assertSame('{}', KeptFields::ofJson($body, ['id']), $body);
        }
    }
}
