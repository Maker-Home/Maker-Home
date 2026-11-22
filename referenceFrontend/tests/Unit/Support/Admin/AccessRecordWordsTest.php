<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\AccessAction;
use App\ApiClient\AccessCredentialType;
use App\ApiClient\AccessReason;
use App\ApiClient\ListAccessRecordsReason;
use App\Support\Admin\AccessRecordWords;
use PHPUnit\Framework\TestCase;

/**
 * The access record's words: every reason a check refuses for, every type of credential and each action in plain
 * words, the same for the case and the text the API sent, a value this client does not know read as
 * plain words, and nothing where the API gave none.
 */
final class AccessRecordWordsTest extends TestCase
{
    public function test_every_reason_has_words_and_no_code_value_is_shown(): void
    {
        foreach (ListAccessRecordsReason::cases() as $reason) {
            $this->assertNotSame($reason->value, AccessRecordWords::reason($reason));
            $this->assertSame(AccessRecordWords::reason($reason), AccessRecordWords::reason($reason->value), 'The text the API sent reads as its case does.');
            $this->assertSame(AccessRecordWords::reason($reason), AccessRecordWords::reason(AccessReason::from($reason->value)), 'Both of the client\'s lists of reasons read alike.');
        }
        $this->assertSame('Unknown credential', AccessRecordWords::reason(AccessReason::CredentialUnknown));
        $this->assertSame('Membership lapsed', AccessRecordWords::reason('membershipLapsed'));
        $this->assertSame('In use', AccessRecordWords::reason(AccessReason::InUse));
        $this->assertSame('Session ended', AccessRecordWords::reason(ListAccessRecordsReason::SessionEnded));
    }

    public function test_every_credential_type_has_words_and_no_code_value_is_shown(): void
    {
        foreach (AccessCredentialType::cases() as $type) {
            $this->assertNotSame($type->value, AccessRecordWords::credentialType($type));
            $this->assertSame(AccessRecordWords::credentialType($type), AccessRecordWords::credentialType($type->value));
        }
        $this->assertSame('Badge', AccessRecordWords::credentialType(AccessCredentialType::Badge));
        $this->assertSame('Access card', AccessRecordWords::credentialType(AccessCredentialType::AccessCard));
    }

    public function test_each_action_has_its_word(): void
    {
        $this->assertSame(['Start', 'Ask', 'Unlocked'], array_map(AccessRecordWords::action(...), AccessAction::cases()));
        $this->assertSame('Ask', AccessRecordWords::action('ask'));
    }

    public function test_a_value_the_list_does_not_know_reads_as_plain_words(): void
    {
        $this->assertSame('Face scan', AccessRecordWords::credentialType('faceScan'));
        $this->assertSame('Reader busy', AccessRecordWords::reason('readerBusy'));
    }

    public function test_nothing_is_said_where_the_api_gave_nothing(): void
    {
        $this->assertSame('', AccessRecordWords::reason(null));
        $this->assertSame('', AccessRecordWords::reason(AccessReason::Value));
        $this->assertSame('', AccessRecordWords::credentialType(null));
    }
}
