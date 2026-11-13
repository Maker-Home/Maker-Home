<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Services\Integrations\ProviderIds;
use App\Support\PublicId;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * The id of a provider with no record yet (docs/design.md SEC-10, INT-2): the same for a name every time
 * it is asked, so the record made later can keep it, and not to be worked out from the name without the
 * master key.
 */
final class ProviderIdsTest extends TestCase
{
    public function test_a_name_gives_the_same_id_every_time_and_another_name_another(): void
    {
        $ids = $this->ids('1:'.str_repeat('ab', MasterKey::BYTES));

        $this->assertSame($ids->forName('SampleMail')->value, $ids->forName('SampleMail')->value);
        $this->assertNotSame($ids->forName('SampleMail')->value, $ids->forName('SampleChat')->value);
        $this->assertSame(PublicId::LENGTH, strlen($ids->forName('SampleMail')->value));
    }

    public function test_without_the_master_key_the_id_cannot_be_worked_out_from_the_name(): void
    {
        $ours = $this->ids('1:'.str_repeat('ab', MasterKey::BYTES))->forName('SampleMail')->value;
        $another = $this->ids('1:'.str_repeat('cd', MasterKey::BYTES))->forName('SampleMail')->value;

        $this->assertNotSame($ours, $another);
        $this->assertNotSame(PublicId::fromBits(substr(hash('sha256', 'SampleMail', true), 0, 16))->value, $ours, 'It is not a plain hash of the name.');
    }

    /**
     * The ids under one master key.
     *
     * @param  string  $masterKey  The key, as the environment gives it.
     */
    private function ids(string $masterKey): ProviderIds
    {
        return new ProviderIds(new Keyring(MasterKey::fromText($masterKey), [], new FixedRandomSource));
    }
}
