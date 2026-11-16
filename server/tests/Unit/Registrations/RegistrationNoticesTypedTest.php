<?php

declare(strict_types=1);

namespace Tests\Unit\Registrations;

use App\Services\Registrations\RegistrationNotices;
use App\Support\Notifications\NotificationEntry;
use PHPUnit\Framework\TestCase;

/**
 * What a registration's notice carries to an address nobody confirmed (docs/design.md SEC-14): neither the
 * name typed for the buyer nor the name typed for the person registered, a child's among them, each put
 * out for its neutral words.
 */
final class RegistrationNoticesTypedTest extends TestCase
{
    public function test_each_notice_puts_out_the_typed_names_of_the_buyer_and_the_person_registered(): void
    {
        foreach (RegistrationNotices::entries() as $entry) {
            $this->assertInstanceOf(NotificationEntry::class, $entry);
            $neutral = $entry->neutralized(['name' => 'Sample Buyer Typed', 'person' => 'Sample Child Typed', 'event' => 'Sample class']);

            $this->assertSame('there', $neutral['name'], $entry->key);
            $this->assertSame('the person you registered', $neutral['person'], $entry->key);
            $this->assertSame('Sample class', $neutral['event'], 'What nobody typed is left as it is.');
        }
    }
}
