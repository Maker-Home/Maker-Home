<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Services\Audit\AuditRecordNames;
use App\Services\MailingLists\ListSubscriptions;

/**
 * The audit trail names an address the mailing lists know by the person whose email address it is, never by
 * the address (docs/design.md AUD-7), and an address nobody holds by its id alone.
 */
final class AddressNamesTest extends MailingListsTestCase
{
    public function test_an_address_is_named_by_its_person_and_one_nobody_holds_has_no_name(): void
    {
        [$member, $email] = $this->knownMember();
        $held = $this->app->make(ListSubscriptions::class)->address(mb_strtoupper($email));
        $nobodys = $this->lists->address();

        $names = $this->app->make(AuditRecordNames::class)->of(['person' => [$member->public_id], 'messageAddress' => [$held->public_id, $nobodys->public_id]]);

        $this->assertNotNull($names->name('person', $member->public_id));
        $this->assertSame($names->name('person', $member->public_id), $names->name('messageAddress', $held->public_id));
        $this->assertNull($names->name('messageAddress', $nobodys->public_id));
    }
}
