<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Enums\Notifications\TextNotice;
use App\Support\Notifications\TextSettings;
use PHPUnit\Framework\TestCase;

/**
 * The settings of texts and the notices that may use them (docs/design.md MSG-9, D94): a consent
 * wording's version follows its words, the words of a wording or a reply are checked, and exactly the
 * notices D94 names may go by text.
 */
final class TextSettingsTest extends TestCase
{
    public function test_the_version_of_a_wording_changes_with_any_word_and_never_otherwise(): void
    {
        $version = TextSettings::versionOf(TextSettings::DEFAULT_CONSENT_WORDING);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $version);
        $this->assertSame($version, TextSettings::versionOf(TextSettings::DEFAULT_CONSENT_WORDING));
        $this->assertNotSame($version, TextSettings::versionOf(TextSettings::DEFAULT_CONSENT_WORDING.' '));
    }

    public function test_a_wording_or_a_reply_is_words_and_the_transport_an_id_or_nothing(): void
    {
        $this->assertNull(TextSettings::wordsProblem('Reply STOP to end them.'));
        $this->assertNotNull(TextSettings::wordsProblem('  '));
        $this->assertNotNull(TextSettings::wordsProblem(str_repeat('a', TextSettings::MOST_CHARACTERS + 1)));
        $this->assertNotNull(TextSettings::wordsProblem(7));
        $this->assertNull(TextSettings::transportProblem(''));
        $this->assertNotNull(TextSettings::transportProblem('not an id'));
        $this->assertNull(TextSettings::countryCodeProblem(''));
        $this->assertNull(TextSettings::countryCodeProblem('44'));
        $this->assertNotNull(TextSettings::countryCodeProblem('+1'));
        $this->assertNotNull(TextSettings::countryCodeProblem('0'));
        $this->assertNotNull(TextSettings::countryCodeProblem(1));
    }

    public function test_only_the_notices_d94_names_and_the_code_that_confirms_a_number_may_go_by_text(): void
    {
        $this->assertSame(['recovery.paymentProblem', 'recovery.finalNotice', 'events.waitlistPlace', 'events.closure', 'events.closureLifted', 'notifications.phoneConfirmationCode'], array_column(TextNotice::cases(), 'value'));
        $this->assertTrue(TextNotice::allows('recovery.paymentProblem'));
        $this->assertFalse(TextNotice::allows('invoice.raised'));
    }
}
