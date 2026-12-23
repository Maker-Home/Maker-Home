<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Support\DeclaredDefaultSettings;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use PHPUnit\Framework\TestCase;

/**
 * The declared default settings: each answers its default for its own type, and a name is declared once in
 * lowerCamelCase (OPS-16).
 */
final class DeclaredDefaultSettingsTest extends TestCase
{
    public function test_each_declared_setting_answers_with_its_default(): void
    {
        $settings = new DeclaredDefaultSettings($this->declarations());

        $this->assertSame('Placeholder', $settings->text('displayName'));
        $this->assertSame(3, $settings->integer('seats'));
        $this->assertFalse($settings->boolean('publicCheckoutOpen'));
        $this->assertSame(['adult' => 18], $settings->structured('ageBands'));
        $this->assertTrue($settings->has('seats'));
        $this->assertFalse($settings->has('missing'));
    }

    public function test_a_getter_answers_only_for_its_own_type(): void
    {
        $settings = new DeclaredDefaultSettings($this->declarations());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('declared as integer, not text');
        $settings->text('seats');
    }

    public function test_an_undeclared_setting_is_an_error(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('not declared');

        (new DeclaredDefaultSettings(new SettingDeclarations))->integer('missing');
    }

    public function test_one_name_cannot_be_declared_twice(): void
    {
        $declarations = $this->declarations();

        $this->expectException(\LogicException::class);
        $declarations->declare(new SettingDeclaration('seats', SettingType::Integer, 4), SettingGroup::SysSettings);
    }

    public function test_a_default_must_be_of_its_declared_type(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SettingDeclaration('seats', SettingType::Integer, '3');
    }

    public function test_a_setting_is_named_in_lower_camel_case(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SettingDeclaration('Seats', SettingType::Integer, 3);
    }

    /**
     * Four settings, one of each type.
     */
    private function declarations(): SettingDeclarations
    {
        $declarations = new SettingDeclarations;
        $declarations->declare(new SettingDeclaration('displayName', SettingType::Text, 'Placeholder'), SettingGroup::SysSettings);
        $declarations->declare(new SettingDeclaration('seats', SettingType::Integer, 3), SettingGroup::SysSettings);
        $declarations->declare(new SettingDeclaration('publicCheckoutOpen', SettingType::Boolean, false), SettingGroup::SysSettings);
        $declarations->declare(new SettingDeclaration('ageBands', SettingType::Structured, ['adult' => 18]), SettingGroup::SysSettings);
        $this->assertCount(4, $declarations->all());

        return $declarations;
    }
}
