<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;
use App\Support\Kit\NoPermission;

/**
 * The five tabs of Class demand (docs/design.md EVT-17, EVT-18, EVT-20, EVT-41, REP-10): Demand,
 * Interested, Suggestions, Offers and Applications, each a page of its own, and the permission each one's list asks for. A tab
 * whose permission the person does not hold is drawn disabled and says so (docs/codingStandards.md,
 * Pages).
 */
final readonly class ClassDemandTabs
{
    /** The page's title, which every tab shares. */
    public const string TITLE = 'Class demand';

    /** @var array<string, string> Each tab's route, and what it says, in order. */
    public const array TABS = [
        'admin.classDemand.index' => 'Demand',
        'admin.classDemand.requests' => 'Interested',
        'admin.classDemand.suggestions' => 'Suggestions',
        'admin.classDemand.offers' => 'Offers',
        'admin.classDemand.applications' => 'Applications',
    ];

    /**
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(private CurrentPerson $access) {}

    /**
     * The permission a tab's list asks for.
     *
     * @param  string  $route  The tab's route.
     */
    public static function permission(string $route): PermissionKey
    {
        return match ($route) {
            'admin.classDemand.requests', 'admin.classDemand.suggestions' => PermissionKey::EventsClassRequestView,
            'admin.classDemand.offers' => PermissionKey::EventsTeachingOfferView,
            'admin.classDemand.applications' => PermissionKey::EventsInstructorApplicationView,
            default => PermissionKey::EventsDemandView,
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
