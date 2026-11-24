<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\RefererPage;
use App\Support\Kit\NoPermission;
use Illuminate\Http\Request;

/**
 * The four tabs of Class demand (docs/design.md EVT-17, EVT-18, EVT-20, EVT-41, REP-10): Demand,
 * Suggestions, Offers and Applications, each a page of its own, and the permission each one's list asks
 * for. A tab whose permission the person does not hold is drawn disabled and says so
 * (docs/codingStandards.md, Pages). The people interested in one course are no tab: they are opened from
 * the course's row of the Demand tab, which the strip keeps marked ({@see ShowClassRequests}).
 */
final readonly class ClassDemandTabs
{
    /** The page's title, which every tab shares. */
    public const string TITLE = 'Class demand';

    /** @var array<string, string> Each tab's route, and what it says, in order. */
    public const array TABS = [
        'admin.classDemand.index' => 'Demand',
        'admin.classDemand.suggestions' => 'Suggestions',
        'admin.classDemand.offers' => 'Offers',
        'admin.classDemand.applications' => 'Applications',
    ];

    /**
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(private CurrentPerson $access) {}

    /**
     * A tab's address as a row's press was made on it: where the request's Referer from this frontend is
     * that tab, with the course it was narrowed to and the page it showed (`courseId`, `cursor`), so the
     * list redrawn in place shows the rows its address says; the bare tab otherwise ({@see RefererPage}).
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
        $kept = array_filter(['courseId' => $query['courseId'] ?? null, 'cursor' => $query['cursor'] ?? null], static fn (mixed $value): bool => is_string($value) && $value !== '');

        return $kept === [] ? $tab : $tab.'?'.http_build_query($kept);
    }

    /**
     * The permission a tab's list asks for.
     *
     * @param  string  $route  The tab's route.
     */
    public static function permission(string $route): PermissionKey
    {
        return match ($route) {
            'admin.classDemand.suggestions' => PermissionKey::EventsClassRequestView, PermissionKey::EventsClassRequestMineView,
            'admin.classDemand.offers' => PermissionKey::EventsTeachingOfferView, PermissionKey::EventsTeachingOfferMineView,
            'admin.classDemand.applications' => PermissionKey::EventsInstructorApplicationView, PermissionKey::EventsInstructorApplicationMineView,
            default => PermissionKey::EventsDemandView, PermissionKey::EventsDemandMineView,
        };
    }

    /**
     * The tabs the person may not open, each with what it says of itself.
     *
     * @return array<string, string>
     */
    public function disabled(): array
    {
        $permissions = [];
        foreach (array_keys(self::TABS) as $route) {
            $permissions[$route] = self::permission($route);
        }

        return NoPermission::tabs($permissions, $this->access->holds(...));
    }

    /**
     * The first tab the person may open; null where they may open none.
     */
    public function firstOpen(): ?string
    {
        foreach (array_keys(self::TABS) as $route) {
            if ($this->access->holds(self::permission($route))) {
                return $route;
            }
        }

        return null;
    }
}
