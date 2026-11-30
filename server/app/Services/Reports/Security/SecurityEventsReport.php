<?php

declare(strict_types=1);

namespace App\Services\Reports\Security;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Memberships\MembershipDays;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Memberships\Money;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The refusals and limits counted over a period (docs/design.md REP-4, SEC-7, SEC-28, REP-9): for each
 * type of security event, and for a limit each rate limit class, the refusals counted and the sources
 * they came from. It answers the rate limit hits (over a limit, a failure limit reached), the refused
 * sign-ins (a wrong password, by the caller's address and for one sign-in address) and the permission
 * refusals in one report, with the other types beside them.
 *
 * A security event is one source's refusals of one type in one window, counted as they happen
 * ({@see SecurityEvents}); one whose last count fell in the period is counted in it whole. The events are
 * kept for the days the setting `securityEventKeepDays` gives after they were last counted, so a period
 * older than that counts what is left. A row is about a type and names no subject, so it holds no
 * personal data; it is read in one statement and stores nothing. It is compared with the period before.
 * It is run only by a caller who holds the permission that views the limits for every record
 * ({@see WholeReport}).
 */
final readonly class SecurityEventsReport implements WholeReport
{
    /**
     * @param  MembershipDays  $days  Where the period starts.
     * @param  SecurityEvents  $events  What was counted.
     */
    public function __construct(
        private MembershipDays $days,
        private SecurityEvents $events,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'securityEvents';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Refusals and limits';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each type of security event, and each rate limit, how many refusals were counted in the period and how many sources they came from.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('Type', 'What was refused or noticed: a caller over a rate limit, a source reaching its failure limit, a wrong password, a permission refused, and the others. A type with nothing counted in the period has no row.'),
            new ReportNumber('Rate limit', 'For a limit, the rate limit class it is of; empty for any other type.'),
            new ReportNumber('Refusals', 'The refusals counted of that type, for a limit of that class, by the events last counted in the period. An event is one source\'s refusals in one window, and is counted whole in the period its last refusal fell in. Events are kept for the days the setting securityEventKeepDays gives ('.RateLimitSettings::DEFAULT_SECURITY_EVENT_KEEP_DAYS.' to start) after they were last counted, so a period older than that counts what is left.'),
            new ReportNumber('Sources', 'How many events those refusals are: each one source, such as an address or a key, in one window. A source refused again in another window is counted again.'),
        ];
    }

    /**
     * It has no parameter of its own.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
    }

    /**
     * Its columns: the refusals and the sources are totaled.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('type', 'Type', ReportColumnType::Text),
            new ReportColumn('rateLimit', 'Rate limit', ReportColumnType::Text),
            new ReportColumn('refusals', 'Refusals', ReportColumnType::Integer, totaled: true),
            new ReportColumn('sources', 'Sources', ReportColumnType::Integer, totaled: true),
        ];
    }

    /**
     * It is run over a period.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Period;
    }

    /**
     * It is compared with the period before.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return true;
    }

    /**
     * The permission that views the limits and what they caught.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::SystemSecurityEventView];
    }

    /**
     * It holds no personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
    }

    /**
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * No row is about a person; the class is a name's, asked of none.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
    }

    /**
     * A past day tells nothing of a person.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It has no money column.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * One row for each type, and for a limit each class, counted in the period, the most refusals first.
     *
     * @param  ReportQuery  $query  The days and the moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $rows = [];
        foreach ($this->events->countedBetween($this->days->startOf($query->from), $query->at, $limit + 1) as $row) {
            $type = SecurityEventType::tryFrom((string) $row->type);
            $class = $row->rate_limit_class;
            $rows[] = new ReportRowValues(null, [
                'type' => $type === null ? (string) $row->type : self::words($type),
                'rateLimit' => $class === null ? null : (string) $class,
                'refusals' => (int) $row->refusals,
                'sources' => (int) $row->sources,
            ]);
        }

        return $rows;
    }

    /**
     * A type in words.
     *
     * @param  SecurityEventType  $type  The type.
     */
    private static function words(SecurityEventType $type): string
    {
        return match ($type) {
            SecurityEventType::OverLimit => 'Over a rate limit',
            SecurityEventType::FailureLimitReached => 'Failure limit reached',
            SecurityEventType::BadCredential => 'Unknown or expired credential',
            SecurityEventType::AddressBlocked => 'Blocked address',
            SecurityEventType::WrongPassword => 'Wrong password',
            SecurityEventType::WrongPasswordForAddress => 'Wrong password for one sign-in address',
            SecurityEventType::PermissionRefused => 'Permission refused',
            SecurityEventType::KeyNewAddress => 'Integration key from a new address',
            SecurityEventType::KeyAddressNotAllowed => 'Integration key from a network not allowed',
            SecurityEventType::PlainHttpRefused => 'Integration key sent over plain HTTP: replace it',
            SecurityEventType::KeyUnusualVolume => 'Integration key with unusual volume',
            SecurityEventType::KeyPasswordChecksOverLimit => 'Frontend over its password checks',
            SecurityEventType::KeyLinkRequestsOverLimit => 'Frontend over its sign-in links',
            SecurityEventType::KeyBrowsersOverLimit => 'Frontend over its new browsers',
            SecurityEventType::MarkedKeyOutlivesMaker => 'Frontend key outlives its maker',
            SecurityEventType::ChallengeNotChecked => 'Checkout challenge not checked',
        };
    }
}
