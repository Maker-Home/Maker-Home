<?php

declare(strict_types=1);

namespace Tests\Unit\Hardware;

use App\Contracts\Hardware\HardwareTypeDefinition;
use App\Enums\Catalogue\HardwareType;
use PHPUnit\Framework\TestCase;

/**
 * The classes of the hardware types (docs/design.md HW-2): every class in `app/Support/Hardware/Types/` states
 * one type's facts and is named by exactly one case of the catalogue's enum, so a class added there and not
 * listed, or listed twice, fails here.
 */
final class HardwareTypeDefinitionsTest extends TestCase
{
    public function test_every_class_of_the_types_folder_is_reached_by_exactly_one_case_of_the_list(): void
    {
        $folder = dirname(__DIR__, 3).'/app/Support/Hardware/Types';
        $classes = [];
        foreach (glob($folder.'/*.php') ?: [] as $file) {
            $class = 'App\\Support\\Hardware\\Types\\'.basename($file, '.php');
            $this->assertTrue(is_subclass_of($class, HardwareTypeDefinition::class), "{$class} states a type's facts.");
            $classes[] = $class;
        }
        $this->assertContains('App\\Support\\Hardware\\Types\\Reader', $classes, 'The folder read is the real one.');

        $reached = array_map(static fn (HardwareType $type): string => $type->definition()::class, HardwareType::cases());
        sort($classes);
        $listed = $reached;
        sort($listed);
        $this->assertSame($classes, $listed, 'Each class is named by one case, and each case by its own class.');
    }

    public function test_a_choices_catalogue_row_carries_its_words_where_the_values_do_not_read_as_words(): void
    {
        $rows = [];
        foreach ([HardwareType::CameraReader, HardwareType::LegacyReader] as $type) {
            foreach ($type->settings() as $setting) {
                $rows[$type->value.'.'.$setting->name] = $setting->toCatalogue();
            }
        }

        $this->assertSame(['reolinkDoorbell', 'rtsp'], $rows['cameraReader.cameraType']['choices']);
        $this->assertSame(['Reolink video doorbell', 'Any RTSP camera'], $rows['cameraReader.cameraType']['choiceLabels'], 'Each value has its words, in its order.');
        $this->assertSame([], $rows['legacyReader.lockOnLevel']['choiceLabels'], 'Values that read well carry none.');
    }
}
