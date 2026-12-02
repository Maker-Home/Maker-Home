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
        foreach ([HardwareType::CameraBarcodeReader, HardwareType::LegacyReader] as $type) {
            foreach ($type->settings() as $setting) {
                $rows[$type->value.'.'.$setting->name] = $setting->toCatalogue();
            }
        }

        $this->assertSame(['reolinkDoorbell', 'rtsp'], $rows['cameraBarcodeReader.cameraType']['choices']);
        $this->assertSame(['Reolink video doorbell', 'Any RTSP camera'], $rows['cameraBarcodeReader.cameraType']['choiceLabels'], 'Each value has its words, in its order.');
        $this->assertSame([], $rows['legacyReader.lockOnLevel']['choiceLabels'], 'Values that read well carry none.');
    }

    public function test_a_setting_used_with_some_choices_of_another_says_which_in_its_catalogue_row(): void
    {
        $rows = [];
        foreach (HardwareType::CameraBarcodeReader->settings() as $setting) {
            $rows[$setting->name] = $setting->toCatalogue();
        }

        $this->assertSame(['setting' => 'allowedSays', 'choices' => ['quickReply']], $rows['allowedQuickReply']['usedWhen']);
        $this->assertSame(['setting' => 'allowedSays', 'choices' => ['speech']], $rows['allowedSpeech']['usedWhen']);
        $this->assertSame(['setting' => 'refusedSays', 'choices' => ['quickReply']], $rows['refusedQuickReply']['usedWhen']);
        $this->assertSame(['setting' => 'refusedSays', 'choices' => ['speech']], $rows['refusedSpeech']['usedWhen']);
        $this->assertNull($rows['address']['usedWhen'], 'A setting always used says none.');
        foreach ($rows as $name => $row) {
            if ($row['usedWhen'] !== null) {
                $this->assertContains($row['usedWhen']['setting'], array_keys($rows), "{$name} names a setting of its own type.");
                $this->assertSame([], array_diff($row['usedWhen']['choices'], $rows[$row['usedWhen']['setting']]['choices']), "{$name} names choices that setting has.");
            }
        }
    }
}
