<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * What the standards test's rule `moneyArithmetic` reads, and what it passes ({@see StandardsChecker}):
 * arithmetic on money is `Money`'s (docs/codingStandards.md, Database and data).
 *
 * It reads the code of the server's `app/`, of the plugins and of the frontend's `app/`. A test, a plugin's
 * own included, is not read. The ground of money and the two formatters are not read either
 * ({@see GROUND}): they are where money is worked and written.
 *
 * In the money parts ({@see PARTS}) every division, remainder and rounding call is a finding. A division
 * there that is not of money (of days, of seconds, of a count) is passed by the function it is in
 * ({@see NOT_MONEY}), each with its reason.
 */
final class MoneyArithmeticAllowlist
{
    /** @var list<string> The folders read, from the repository's root. */
    private const array READS = ['server/app/', 'server/plugins/', 'referenceFrontend/app/'];

    /** @var list<string> The ground of money and the formatters, which work and write money, from the repository's root. */
    public const array GROUND = [
        'server/app/Support/Memberships/Money.php',
        'server/app/Support/Money/Allocation.php',
        'server/app/Support/Money/Currencies.php',
        'server/app/Support/Money/Rounding.php',
        'server/app/Support/Ledger/LedgerAmounts.php',
        'referenceFrontend/app/Support/Admin/MoneyAmount.php',
    ];

    /**
     * @var list<string> The money parts, from the repository's root: the ledger, pricing, billing, purchases,
     *                   registrations, memberships, instructor pay, items, payments and the money reports,
     *                   and the payment plugins.
     */
    public const array PARTS = [
        'server/app/Services/Ledger/', 'server/app/Support/Ledger/',
        'server/app/Services/Pricing/', 'server/app/Support/Pricing/',
        'server/app/Services/Billing/', 'server/app/Support/Billing/',
        'server/app/Services/Purchases/', 'server/app/Support/Purchases/',
        'server/app/Services/Registrations/', 'server/app/Support/Registrations/',
        'server/app/Services/Memberships/', 'server/app/Support/Memberships/',
        'server/app/Services/InstructorPay/', 'server/app/Support/InstructorPay/',
        'server/app/Services/Items/', 'server/app/Support/Items/',
        'server/app/Services/Payments/', 'server/app/Support/Payments/',
        'server/app/Services/PaymentReports/', 'server/app/Support/PaymentReports/',
        'server/app/Services/Reports/Money/',
        'server/plugins/PayPal/', 'server/plugins/Square/', 'server/plugins/AffiniPay/',
    ];

    /**
     * @var array<string, string> The divisions in a money part that are not of money, by file from the
     *                            repository's root and the function they are in, each with its reason.
     */
    public const array NOT_MONEY = [
        'server/app/Support/Billing/BillingDay.php  BillingDay::monthsAfter' => 'Months counted into years and months of a calendar.',
        'server/app/Support/Registrations/SessionPassText.php  SessionPassText::base62' => 'A number written in base 62 for a session pass\'s text.',
        'server/app/Support/Memberships/GracePeriods.php  GracePeriods::daysOf' => 'Seconds counted in whole days.',
        'server/app/Services/Registrations/SignatureRequestEmails.php  SignatureRequestEmails::personOverLimit' => 'The seconds until a limit on emails lifts, rounded up.',
        'server/app/Services/Registrations/SignatureRequestEmails.php  SignatureRequestEmails::withinLimits' => 'The seconds until a limit on emails lifts, rounded up.',
        'server/app/Services/Memberships/MembershipMetrics.php  MembershipMetrics::statements' => 'A count of rows divided into batches.',
        'server/app/Services/InstructorPay/PayArrangementReader.php  PayArrangementReader::sharesInForce' => 'A hundred percent divided equally among a class\'s instructors: a percent of a count of people.',
        'server/app/Services/InstructorPay/Reports/InstructorPayReportWords.php  InstructorPayReportWords::hours' => 'Seconds written as hours.',
        'server/app/Services/PaymentReports/ProviderReferences.php  ProviderReferences::mismatchOf' => 'Days between two dates.',
        'server/app/Services/Reports/Money/MoneyReportWords.php  MoneyReportWords::rate' => 'A tax rate in millionths written as a percent.',
        'server/plugins/Square/SquareReading.php  SquareReading::listExternalPayments' => 'A list of pairs walked by its place.',
        'server/plugins/AffiniPay/TransactionReading.php  TransactionReading::page' => 'A page\'s size halved.',
    ];

    /**
     * Whether the rule reads a file.
     *
     * @param  string  $relative  The file, from the repository's root.
     */
    public static function reads(string $relative): bool
    {
        if (in_array($relative, self::GROUND, true) || str_contains($relative, '/Tests/') || str_ends_with($relative, '.blade.php')) {
            return false;
        }

        return array_filter(self::READS, static fn (string $folder): bool => str_starts_with($relative, $folder)) !== [];
    }

    /**
     * Whether a file is in a money part.
     *
     * @param  string  $relative  The file, from the repository's root.
     */
    public static function inPart(string $relative): bool
    {
        return array_filter(self::PARTS, static fn (string $folder): bool => str_starts_with($relative, $folder)) !== [];
    }

    /**
     * Whether a function of a file is on the list of divisions that are not of money.
     *
     * @param  string  $relative  The file, from the repository's root.
     * @param  string  $function  The function, `Class::method` for a method.
     */
    public static function isNotMoney(string $relative, string $function): bool
    {
        return isset(self::NOT_MONEY[$relative.'  '.$function]);
    }
}
