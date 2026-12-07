<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Hardware\HardwareKeyDelivery;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Set up of each type whose key is shown (docs/design.md HW-2, HW-4, PRM-12): the piece is added and its key
 * made through `makeIntegrationKey` with the type's preset and no end date, as the Hardware page sends it, by an
 * admin who holds what the preset gives. The legacy reader's key is sent, and its own tests hold it.
 */
final class DeviceSetUpTest extends HardwareTestCase
{
    /**
     * Each type whose key is shown.
     *
     * @return array<string, array{0: HardwareType}>
     */
    public static function shownTypes(): array
    {
        $types = [];
        foreach (HardwareType::cases() as $type) {
            if ($type->keyDelivery() === HardwareKeyDelivery::Scanned) {
                $types[$type->value] = [$type];
            }
        }

        return $types;
    }

    #[DataProvider('shownTypes')]
    public function test_a_piece_is_set_up_with_its_types_preset_and_no_end_date(HardwareType $type): void
    {
        $admin = $this->admin(self::everyPermissionOf(Area::cases(), [Permission::SystemGlobalAdmin]));
        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Device '.$this->ids->next()->value, 'type' => $type->value], $admin['headers'])->assertStatus(201);

        $made = $this->setUpWithKey($admin['headers'], (string) $added->json('id'), $type);

        $made->assertStatus(201)->assertJsonPath('integrationKey.expiresAt', null);
    }
}
