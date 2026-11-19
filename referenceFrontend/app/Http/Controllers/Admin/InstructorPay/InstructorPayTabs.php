<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\RefererPage;
use App\Support\Kit\NoPermission;
use Illuminate\Http\Request;

/**
 * The tabs of the treasurer's page of instructor pay (docs/design.md INS-5, INS-6): Waiting, Approved and
 * Paid, and Questions (INS-7), each a page of its own, and the permission each one's list asks for. A tab whose permission the person does not hold is
 * drawn disabled and says so (docs/codingStandards.md, Pages). The page opens on Waiting.
 */
final readonly class InstructorPayTabs
{
    /** The page's title, which every tab shares. */
    public const string TITLE = 'Instructor pay';

    /** @var array<string, string> Each tab's route, and what it says, in order. */
    public const array TABS = [
        'admin.instructorPay.index' => 'Waiting',
        'admin.instructorPay.approved' => 'Approved',
        'admin.instructorPay.paid' => 'Paid',
        'admin.instructorPay.questions' => 'Questions',
    ];

    /** @var array<string, PermissionKey> The permission each tab's list asks for, by its route. */
    public const array PERMISSIONS = [
        'admin.instructorPay.index' => PermissionKey::MoneyInstructorPayView,
        'admin.instructorPay.approved' => PermissionKey::MoneyInstructorPayView,
        'admin.instructorPay.paid' => PermissionKey::MoneyInstructorPayView,
        'admin.instructorPay.questions' => PermissionKey::MoneyInstructorPayView,
    ];

    /**
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(private CurrentPerson $access) {}

    /**
     * A tab's address as a row's press was made on it: where the request's Referer from this frontend is
     * that tab, with the page of the list it showed (`cursor`), so the list redrawn in place shows the rows
     * its address says; the bare tab otherwise ({@see RefererPage}).
     *
     * @param  Request  $request  The press.
     * @param  string  $tab  The tab's address.
     */
    public static function asPressedOn(Request $request, string $tab): string
    {
        $from = RefererPage::at($request, $tab);
        if ($from === null) {
            return $tab;
        }
        parse_str((string) parse_url($from, PHP_URL_QUERY), $query);
        $cursor = $query['cursor'] ?? null;

        return self::atPage($tab, is_string($cursor) && $cursor !== '' ? $cursor : null);
    }

    /**
     * The page of a tab's list a form was opened from or sends back to: the request's `cursor`, from its
     * query or its form; null for the first page.
     *
     * @param  Request  $request  The request.
     */
    public static function cursorOf(Request $request): ?string
    {
        $cursor = $request->input('cursor', $request->query('cursor'));

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }

    /**
     * A tab's address at a page of its list.
     *
     * @param  string  $tab  The tab's address.
     * @param  ?string  $cursor  The page; null for the first.
     */
    public static function atPage(string $tab, ?string $cursor): string
    {
        return $cursor === null ? $tab : $tab.'?'.http_build_query(['cursor' => $cursor]);
    }

    /**
     * The tabs the person may not open, each with what it says of itself.
     *
     * @return array<string, string>
     */
    public function disabled(): array
    {
        return NoPermission::tabs(self::PERMISSIONS, $this->access->holds(...));
    }
}
