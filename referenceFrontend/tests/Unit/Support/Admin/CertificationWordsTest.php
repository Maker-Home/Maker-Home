<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\CertificationGrant;
use App\ApiClient\CertificationState as ApiState;
use App\ApiClient\GrantMethod;
use App\ApiClient\RenewalMethod;
use App\Enums\CertificationGrantMethod;
use App\Enums\CertificationState;
use App\Enums\Tone;
use App\Support\Admin\CertificationWords;
use PHPUnit\Framework\TestCase;

/**
 * A certification's words: how long a period lasts, each way of renewal in plain words and the same for the
 * case and the text the API sent, a holding's state with its tone and its last grant as a row shows them, its note cut short, a
 * value this client does not know read as plain words or as a state that does not count, and the day of a
 * grant told in the organization's time zone.
 */
final class CertificationWordsTest extends TestCase
{
    public function test_a_validity_reads_in_days_or_as_never_expiring(): void
    {
        $this->assertSame('Does not expire', CertificationWords::validity(null));
        $this->assertSame('1 day', CertificationWords::validity(1));
        $this->assertSame('365 days', CertificationWords::validity(365));
        $this->assertSame('60 days', CertificationWords::days(60));
    }

    public function test_every_way_of_renewal_has_words_and_none_reads_as_earned_again(): void
    {
        foreach (RenewalMethod::cases() as $method) {
            $this->assertNotSame($method->value, CertificationWords::renewalMethod($method));
            $this->assertSame(CertificationWords::renewalMethod($method), CertificationWords::renewalMethod($method->value), 'The text the API sent reads as its case does.');
        }
        $this->assertSame('Refresher program, New grant by hand', CertificationWords::renewal([RenewalMethod::RefresherProgram, 'grant']));
        $this->assertSame('None. It is earned again from the start each time.', CertificationWords::renewal([]));
        $this->assertSame('Retake', CertificationWords::renewalMethod('retake'), 'A way this client does not know reads as plain words.');
    }

    public function test_a_holdings_state_is_the_kits_and_one_unknown_does_not_count(): void
    {
        foreach (ApiState::cases() as $state) {
            $this->assertSame($state->value, CertificationWords::state($state)->value);
            $this->assertSame(CertificationWords::state($state), CertificationWords::state($state->value));
        }
        $this->assertSame('Due for renewal', CertificationWords::stateWord(ApiState::DueForRenewal));
        $this->assertSame(CertificationState::Lapsed, CertificationWords::state('suspended'));
        $this->assertSame(Tone::Warning, CertificationWords::stateTone(ApiState::DueForRenewal));
        $this->assertSame(Tone::Neutral, CertificationWords::stateTone('suspended'));
    }

    public function test_a_grants_way_and_day_are_the_cards_in_the_organizations_zone(): void
    {
        $grant = new CertificationGrant('GrantGrantGrantGrant01', '"r1cb3b2bd65dd88210b3384d95db7992a"', GrantMethod::Hand, null, null, null, new \DateTimeImmutable('today 02:00', new \DateTimeZone('UTC')), 'unused', null, null);
        $zone = new \DateTimeZone('America/New_York');

        $this->assertSame(CertificationGrantMethod::Hand, CertificationWords::method($grant));
        $this->assertSame('Granted by hand', CertificationWords::methodWords($grant));
        $this->assertSame((new \DateTimeImmutable('today 02:00', new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d'), CertificationWords::grantedOn($grant, $zone));
        $this->assertNotSame((new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->format('Y-m-d'), CertificationWords::grantedOn($grant, $zone), 'Two in the morning in UTC is the evening before in that zone.');

        $other = new CertificationGrant('GrantGrantGrantGrant02', '"r56618c165062588976ff0398f35f51a9"', 'transfer', null, null, null, new \DateTimeImmutable('now'), 'unused', null, null);
        $this->assertNull(CertificationWords::method($other));
        $this->assertSame('Transfer', CertificationWords::methodWords($other));
    }

    public function test_a_grants_note_is_one_line_cut_short_and_none_where_it_has_none(): void
    {
        $grant = static fn (?string $note): CertificationGrant => new CertificationGrant('GrantGrantGrantGrant01', '"r1cb3b2bd65dd88210b3384d95db7992a"', GrantMethod::Hand, null, null, $note, new \DateTimeImmutable('now'), 'unused', null, null);

        $this->assertNull(CertificationWords::note($grant(null)));
        $this->assertNull(CertificationWords::noteShown($grant('  ')));
        $this->assertSame('Checked the fence and the push stick.', CertificationWords::note($grant("Checked the fence\n and the push stick.")));
        $long = str_repeat('word ', 30);
        $this->assertSame(trim($long), CertificationWords::note($grant($long)));
        $this->assertSame(60, mb_strwidth((string) CertificationWords::noteShown($grant($long))));
        $this->assertStringEndsWith('…', (string) CertificationWords::noteShown($grant($long)));
    }
}
