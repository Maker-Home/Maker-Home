<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessWords;
use PHPUnit\Framework\TestCase;

/**
 * The words a reader shows (docs/design.md ACC-3, ACC-8, PAY-23, EVT-34): each refusal's two lines word
 * for word, naming nobody; a class pass before its window says when the next opens on the organization's
 * clock, and a canceled class says so; an allowed answer's first line the display name, never split,
 * cut to fit with a mark at its end; and no line over twenty characters, whatever the name or the moment.
 */
final class AccessWordsTest extends TestCase
{
    public function test_each_refusal_has_its_two_lines_word_for_word_and_names_nobody(): void
    {
        $expected = [
            'credentialUnknown' => ['Code not known', 'Ask for a new one'],
            'badgeExpired' => ['Code too old', 'Show the badge again'],
            'badgeReplayed' => ['Code already used', 'Wait for a new code'],
            'enrollmentRevoked' => ['Phone not enrolled', 'Set up phone again'],
            'suspended' => ['Access suspended', 'Ask an admin'],
            'noMembership' => ['No membership', 'Join to use this'],
            'membershipPending' => ['Not a member yet', 'Finish joining'],
            'membershipLapsed' => ['Dues not paid', 'Pay to use this'],
            'keyInDemonstration' => ['Demonstration only', 'Nobody is let in'],
            'outOfService' => ['Out of service', 'Ask an admin'],
            'passNotValidNow' => ['Pass has ended', 'The class is over'],
            'passNotValidHere' => ['Not valid here', 'Ask your instructor'],
            'registrationCanceled' => ['Pass not valid', 'Seat was canceled'],
            'addressNotConfirmed' => ['Email not confirmed', 'Use button in email'],
            'instructorNotPresent' => ['Not open yet', 'Wait for instructor'],
            'agreementMissing' => ['Waiver not signed', 'Sign on your phone'],
            'ageLimit' => ['Not old enough', 'Ask an admin'],
            'guardianRequired' => ['Guardian needed', 'Guardian scans first'],
            'certificationMissing' => ['Not certified', 'Ask an admin'],
            'certificationExpired' => ['Cert expired', 'Renew to use this'],
        ];
        $this->assertSame(array_keys($expected), array_values(array_filter(array_map(static fn (AccessReason $reason): string => $reason->value, AccessReason::cases()))));

        foreach ($expected as $reason => [$line1, $line2]) {
            $refusal = AccessReason::from($reason);
            // A certification reason comes with what lacks, whose lines its own test holds; here, none is known.
            $lines = in_array($refusal, [AccessReason::CertificationMissing, AccessReason::CertificationExpired], true)
                ? AccessWords::refusal($refusal)
                : AccessWords::of(AccessAnswer::refused($refusal), 'Sample Member One');

            $this->assertSame([$line1, $line2], [$lines->line1, $lines->line2]);
            $this->assertLessThanOrEqual(AccessWords::LONGEST, mb_strlen($lines->line1));
            $this->assertLessThanOrEqual(AccessWords::LONGEST, mb_strlen($lines->line2));
        }
    }

    public function test_out_of_service_shows_the_reason_given_cut_to_fit_a_line(): void
    {
        $lines = AccessWords::of(AccessAnswer::refused(AccessReason::OutOfService), 'Sample Member One', '  Blade being replaced this week  ');

        $this->assertSame(['Out of service', 'Blade being replaced'], [$lines->line1, $lines->line2]);
        $this->assertSame('Belt off', AccessWords::refusal(AccessReason::OutOfService, 'Belt off')->line2);
    }

    public function test_a_pass_before_its_window_says_when_it_opens_the_same_day_within_six_days_and_beyond(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        $now = (new \DateTimeImmutable('@0'))->setTimezone($zone)->modify('+400 days')->setTime(9, 0);
        $wide = $now->modify('+10 days');
        while ((int) $wide->format('j') < 10) {
            $wide = $wide->modify('+1 day');
        }
        $cases = [
            [$now->setTime(17, 45), 'From 5:45 pm'],
            [$now->setTime(23, 59), 'From 11:59 pm'],
            [$now->modify('+1 day')->setTime(0, 15), 'From '.$now->modify('+1 day')->format('D').' 12:15 am'],
            [$now->modify('+6 days')->setTime(12, 45), 'From '.$now->modify('+6 days')->format('D').' 12:45 pm'],
            [$now->modify('+7 days')->setTime(8, 5), 'From '.$now->modify('+7 days')->format('M j').' 8:05 am'],
            [$wide->setTime(12, 45), 'From '.$wide->format('M j').' 12:45 pm'],
        ];

        foreach ($cases as [$opens, $line2]) {
            $lines = AccessWords::of(AccessAnswer::passNotValidNow($opens->setTimezone(new \DateTimeZone('UTC'))), 'Sample Member One', '', null, $now);

            $this->assertSame(['Not valid yet', $line2], [$lines->line1, $lines->line2], $line2);
            $this->assertLessThanOrEqual(AccessWords::LONGEST, mb_strlen($lines->line2));
        }
        $this->assertGreaterThanOrEqual(19, mb_strlen($cases[5][1]), 'The longest a line of it can be is tried.');
    }

    public function test_a_canceled_class_a_canceled_seat_and_a_refunded_seat_each_say_which(): void
    {
        $class = AccessWords::of(AccessAnswer::registrationCanceled(true), 'Sample Member One');
        $seat = AccessWords::of(AccessAnswer::registrationCanceled(false), 'Sample Member One');
        $refunded = AccessWords::of(AccessAnswer::registrationRefunded(), 'Sample Member One');

        $this->assertSame(['Pass not valid', 'Class was canceled'], [$class->line1, $class->line2]);
        $this->assertSame(['Pass not valid', 'Seat was canceled'], [$seat->line1, $seat->line2]);
        $this->assertSame(['Pass not valid', 'Seat was refunded'], [$refunded->line1, $refunded->line2]);
        $this->assertSame(AccessReason::RegistrationCanceled, AccessAnswer::registrationRefunded()->reason(), 'The record keeps the one reason.');
    }

    public function test_a_next_window_is_never_worded_without_the_moment_of_the_check(): void
    {
        $this->expectException(\LogicException::class);

        AccessWords::of(AccessAnswer::passNotValidNow(new \DateTimeImmutable('@0')), 'Sample Member One');
    }

    public function test_an_allowed_answer_names_the_person_shortly_and_says_to_go_ahead_or_that_payment_is_overdue(): void
    {
        $good = AccessWords::of(AccessAnswer::allowed(), 'Sample Member One');
        $grace = AccessWords::of(AccessAnswer::allowed(AccessNotice::PaymentOverdue), 'Sample Member One');

        $this->assertSame(['Sample Member One', 'Go ahead'], [$good->line1, $good->line2]);
        $this->assertSame(['Sample Member One', 'Payment overdue'], [$grace->line1, $grace->line2]);
    }

    public function test_a_newly_enrolled_phone_is_told_on_the_second_line_before_a_payment_overdue(): void
    {
        $good = AccessWords::of(AccessAnswer::allowed(), 'Sample Member One', '', AccessNotice::NewPhoneEnrolled);
        $grace = AccessWords::of(AccessAnswer::allowed(AccessNotice::PaymentOverdue), 'Sample Member One', '', AccessNotice::NewPhoneEnrolled);
        $refused = AccessWords::of(AccessAnswer::refused(AccessReason::MembershipLapsed), 'Sample Member One', '', AccessNotice::NewPhoneEnrolled);

        $this->assertSame(['Sample Member One', 'New phone enrolled'], [$good->line1, $good->line2]);
        $this->assertSame(['Sample Member One', 'New phone enrolled'], [$grace->line1, $grace->line2]);
        $this->assertSame(['Dues not paid', 'Pay to use this'], [$refused->line1, $refused->line2], 'A refusal tells nothing of the phone.');
    }

    public function test_a_name_is_shown_whole_where_it_fits_and_never_split_into_first_and_last(): void
    {
        $this->assertSame('Ana María Souza', AccessWords::shortName('Ana María Souza'));
        $this->assertSame('Sample Member One', AccessWords::shortName("  Sample \t Member\nOne  "));
        $this->assertSame('J', AccessWords::shortName('J'));
        $this->assertSame('Welcome', AccessWords::shortName(" \t\n "));
        $this->assertSame(str_repeat('a', 20), AccessWords::shortName(str_repeat('a', 20)));
    }

    public function test_a_long_name_is_cut_between_whole_characters_with_the_mark_at_its_end(): void
    {
        $this->assertSame('Alexandria Montgome…', AccessWords::shortName('Alexandria Montgomery-Okafor'));
        $this->assertSame(str_repeat('a', 19).'…', AccessWords::shortName(str_repeat('a', 21)));
        $this->assertSame('Sample Member Long…', AccessWords::shortName('Sample Member Long Name'), 'The space before the mark is removed.');

        // An accent written as its own character after its letter stays with it: "e" and U+0301 make one character a person reads.
        $accented = str_repeat('a', 17)."e\u{0301}xyz";
        $this->assertSame(str_repeat('a', 17)."e\u{0301}…", AccessWords::shortName($accented));
        $split = str_repeat('a', 18)."e\u{0301}xyz";
        $this->assertSame(str_repeat('a', 18).'…', AccessWords::shortName($split), 'The letter is not kept without its accent.');

        foreach (['A', 'A B', str_repeat('Long', 30).' '.str_repeat('Name', 30), str_repeat('x', 19).' Y', str_repeat('名', 30), str_repeat("e\u{0301}", 30)] as $name) {
            $short = AccessWords::shortName($name);
            $this->assertNotSame('', $short);
            $this->assertLessThanOrEqual(AccessWords::LONGEST, mb_strlen($short), $name);
        }
    }

    public function test_a_refusal_never_carries_the_empty_reason(): void
    {
        $this->expectException(\LogicException::class);

        AccessWords::refusal(AccessReason::None);
    }
}
