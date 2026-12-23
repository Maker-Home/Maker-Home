<?php

declare(strict_types=1);

namespace Tests\Unit\Stage;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use App\Support\Stage\FixtureCaller;
use App\Support\Stage\FixtureResult;
use PHPUnit\Framework\TestCase;
use Tests\Support\Stage\SampleFixture;

/**
 * The fixture caller of the browser stage runs a fixture's own public methods with named arguments and answers
 * plain values, refusing what is malformed or not found.
 */
final class FixtureCallerTest extends TestCase
{
    public function test_a_fixture_named_in_lower_camel_case_runs_with_named_arguments_and_answers_plain_values(): void
    {
        $result = $this->caller()->call('sample', 'made', ['name' => 'ab', 'count' => 2]);

        $this->assertInstanceOf(FixtureResult::class, $result);
        $this->assertSame([
            'record' => ['type' => 'SampleRecord', 'publicId' => str_pad('abab', 22, 'x')],
            'at' => (new \DateTimeImmutable('@2'))->format(DATE_ATOM),
            'environment' => 'testing',
            'count' => 2,
        ], $result->made);
    }

    public function test_a_default_argument_may_be_left_out(): void
    {
        $result = $this->caller()->call('sample', 'made', ['name' => 'a']);

        $this->assertInstanceOf(FixtureResult::class, $result);
        $this->assertIsArray($result->made);
        $this->assertSame(1, $result->made['count']);
    }

    public function test_a_fixture_that_does_not_exist_is_not_found(): void
    {
        $this->assertRefused(RefusalCode::NotFound, $this->caller()->call('nothing', 'made', []));
        $this->assertRefused(RefusalCode::NotFound, $this->caller()->call('Sample', 'made', []));
    }

    public function test_only_the_fixtures_own_public_instance_methods_can_be_called(): void
    {
        foreach (['inherited', 'shared', 'nothing', '__construct'] as $method) {
            $this->assertRefused(RefusalCode::NotFound, $this->caller()->call('sample', $method, []), $method);
        }
    }

    public function test_arguments_the_method_does_not_take_are_malformed_and_named(): void
    {
        $result = $this->caller()->call('sample', 'made', ['name' => 'a', 'colour' => 'red', 0 => 'positional']);

        $this->assertRefused(RefusalCode::InvalidArgument, $result);
        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(['colour', '0'], array_map('strval', array_keys($result->fields)));
    }

    public function test_an_argument_of_the_wrong_type_or_a_missing_one_is_malformed(): void
    {
        $this->assertRefused(RefusalCode::InvalidArgument, $this->caller()->call('sample', 'made', ['name' => 'a', 'count' => 'two']));
        $this->assertRefused(RefusalCode::InvalidArgument, $this->caller()->call('sample', 'made', []));
    }

    public function test_a_type_error_inside_the_fixture_is_not_taken_for_a_wrong_argument(): void
    {
        $this->expectException(\TypeError::class);
        $this->caller()->call('sample', 'brokenInside', []);
    }

    public function test_a_wrong_return_type_in_the_fixtures_own_body_is_not_taken_for_a_wrong_argument(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('Return value must be of type int');
        $this->caller()->call('sample', 'wrongReturn', []);
    }

    public function test_an_operator_on_the_wrong_types_in_the_fixtures_own_body_is_not_taken_for_a_wrong_argument(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('Unsupported operand types');
        $this->caller()->call('sample', 'wrongOperand', []);
    }

    public function test_a_record_with_no_public_id_is_never_answered_with_its_row_key(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->caller()->call('sample', 'keyless', []);
    }

    public function test_something_with_no_plain_form_is_not_answered(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->caller()->call('sample', 'opaque', []);
    }

    /**
     * Assert that an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code expected.
     * @param  FixtureResult|Refusal  $result  The answer.
     * @param  string  $why  What the case is, for the failure message.
     */
    private function assertRefused(RefusalCode $code, FixtureResult|Refusal $result, string $why = ''): void
    {
        $this->assertInstanceOf(Refusal::class, $result, $why);
        $this->assertSame($code, $result->code, $why);
    }

    /**
     * A caller over the sample fixtures' namespace, making each fixture with no services.
     */
    private function caller(): FixtureCaller
    {
        return new FixtureCaller(static fn (string $className): object => new SampleFixture, 'Tests\\Support\\Stage\\');
    }
}
