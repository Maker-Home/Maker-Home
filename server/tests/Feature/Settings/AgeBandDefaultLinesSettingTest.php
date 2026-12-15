<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Enums\Catalogue\Permission;
use App\Support\Sessions\AgeLineSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\System\SystemTestCase;

/**
 * The setting of each age band's default line (docs/design.md AGE-3): a list of lines, each with the age
 * its band starts at, is taken; a value that is not such a list is refused, and nothing is stored.
 */
final class AgeBandDefaultLinesSettingTest extends SystemTestCase
{
    /**
     * Each value the check refuses.
     *
     * @return array<string, array{0: string|int|bool|array<array-key, mixed>}>
     */
    public static function refused(): array
    {
        $many = [];
        for ($age = 0; $age <= AgeLineSettings::MOST; $age++) {
            $many[] = ['fromAge' => $age, 'line' => 'alone'];
        }

        return [
            'not a list' => [['zero' => ['fromAge' => 0, 'line' => 'alone']]],
            'more than twenty' => [$many],
            'an entry not an object' => [['notAtAll']],
            'an entry with another field' => [[['fromAge' => 0, 'line' => 'alone', 'until' => 16]]],
            'an age not whole' => [[['fromAge' => '0', 'line' => 'alone']]],
            'an age below zero' => [[['fromAge' => -1, 'line' => 'alone']]],
            'an age above 150' => [[['fromAge' => 151, 'line' => 'alone']]],
            'an unknown line' => [[['fromAge' => 0, 'line' => 'sometimes']]],
            'an age given twice' => [[['fromAge' => 16, 'line' => 'alone'], ['fromAge' => 16, 'line' => 'notAtAll']]],
        ];
    }

    /**
     * @param  string|int|bool|array<array-key, mixed>  $value  The value sent.
     */
    #[DataProvider('refused')]
    public function test_a_value_that_is_not_a_list_of_lines_is_refused_and_nothing_is_stored(string|int|bool|array $value): void
    {
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->authorizeSetting($adminId, AgeLineSettings::DEFAULT_LINES);

        $this->callOperation('PUT', '/api/v1/settings/'.AgeLineSettings::DEFAULT_LINES, ['value' => $value], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['value']]]);

        $this->assertSame(0, DB::table('settings')->where('name', AgeLineSettings::DEFAULT_LINES)->count());
    }

    public function test_a_list_of_lines_is_taken(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->authorizeSetting($adminId, AgeLineSettings::DEFAULT_LINES);
        $lines = [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian'], ['fromAge' => 150, 'line' => 'alone']];

        $this->callOperation('PUT', '/api/v1/settings/'.AgeLineSettings::DEFAULT_LINES, ['value' => $lines], $as)
            ->assertStatus(200)->assertJsonPath('value', $lines);
    }
}
