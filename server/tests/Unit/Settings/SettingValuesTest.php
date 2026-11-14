<?php

declare(strict_types=1);

namespace Tests\Unit\Settings;

use App\Enums\SettingType;
use App\Support\Settings\AnyObject;
use App\Support\Settings\AnyValue;
use App\Support\Settings\SettingChecks;
use App\Support\Settings\SettingValues;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Contracts\Validation\ValidationRule;
use Tests\TestCase;

/**
 * How a setting's value is kept and checked (docs/design.md OPS-16): JSON text, of the declared type,
 * with the part's own check; and what the two free-form request rules accept.
 */
final class SettingValuesTest extends TestCase
{
    public function test_a_value_goes_to_json_text_and_comes_back_the_same(): void
    {
        foreach (['text', 42, false, ['a' => [1, 2]], []] as $value) {
            $this->assertSame($value, SettingValues::decode(SettingValues::encode($value)));
        }
    }

    public function test_stored_text_that_is_not_a_settings_value_is_refused(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        SettingValues::decode('1.5');
    }

    public function test_a_value_fits_only_its_declared_type(): void
    {
        $this->assertTrue(SettingValues::fits(SettingType::Text, ''));
        $this->assertFalse(SettingValues::fits(SettingType::Text, 3));
        $this->assertTrue(SettingValues::fits(SettingType::Integer, 3));
        $this->assertFalse(SettingValues::fits(SettingType::Integer, 3.0));
        $this->assertTrue(SettingValues::fits(SettingType::Boolean, false));
        $this->assertFalse(SettingValues::fits(SettingType::Boolean, null));
        $this->assertTrue(SettingValues::fits(SettingType::Structured, []));
        $this->assertFalse(SettingValues::fits(SettingType::Structured, '{}'));
    }

    public function test_a_part_gives_a_setting_one_check_and_a_setting_without_one_passes(): void
    {
        $checks = new SettingChecks;
        $checks->add('seats', static fn (string|int|bool|array $value): ?string => is_int($value) && $value > 0 ? null : 'At least one seat.');

        $this->assertNull($checks->problem('seats', 2));
        $this->assertSame('At least one seat.', $checks->problem('seats', 0));
        $this->assertNull($checks->problem('unchecked', 'anything'));
        $this->expectException(\LogicException::class);
        $checks->add('seats', static fn (string|int|bool|array $value): ?string => null);
    }

    public function test_the_value_rule_takes_anything_and_the_patch_rule_only_an_object(): void
    {
        $this->assertTrue($this->passes('value', [1, 2], new AnyValue));
        $this->assertTrue($this->passes('patch', ['a' => 1], new AnyObject));
        $this->assertTrue($this->passes('patch', [], new AnyObject));
        $this->assertFalse($this->passes('patch', [1, 2], new AnyObject));
        $this->assertFalse($this->passes('patch', 'text', new AnyObject));
        $this->assertTrue($this->passes('patch', [5], new AnyObject(static fn (): mixed => (object) ['0' => 5])), 'An object keyed by numbers, as sent.');
        $this->assertFalse($this->passes('patch', [5], new AnyObject(static fn (): mixed => [5])), 'A list, as sent.');
        $this->assertSame(['x-freeForm' => true], (new AnyValue)->contractSchema());
        $this->assertSame(['type' => 'object', 'x-freeForm' => true, 'additionalProperties' => true], (new AnyObject)->contractSchema());
    }

    /**
     * Whether Laravel's validator passes a field under a rule.
     *
     * @param  string  $field  The field.
     * @param  string|array<array-key, mixed>  $value  Its value.
     * @param  ValidationRule  $rule  The rule.
     */
    private function passes(string $field, string|array $value, ValidationRule $rule): bool
    {
        return $this->app->make(Factory::class)->make([$field => $value], [$field => [$rule]])->passes();
    }
}
