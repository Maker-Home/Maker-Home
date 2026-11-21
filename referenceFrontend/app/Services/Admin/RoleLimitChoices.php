<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\GivenRole;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\HoldingLimitType;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Support\Admin\AreaTree;
use App\Support\Admin\PlaceShown;
use App\Support\Admin\Roles\LimitChoices;

/**
 * The records a holding of a role can be limited to, read from the API (docs/design.md PRM-5): the areas
 * the person may see ({@see Places}), drawn as their tree; the courses `listCourses` answers; and the
 * mailing lists `listMailingLists` answers, one page of the largest size each. Which of them the API
 * answers is the API's: a read that is refused, or whose answer cannot be read, is null, and the form says
 * so in its group. The forms read all three; a list of holdings reads only the types its holdings are
 * limited to, each once.
 */
final readonly class RoleLimitChoices
{
    /** The most courses and mailing lists read: the largest page a list gives (SEC-48). */
    private const int READ = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  Places  $places  The areas.
     */
    public function __construct(
        private ApiClient $api,
        private Places $places,
    ) {}

    /**
     * Every choice a form offers.
     */
    public function all(): LimitChoices
    {
        return new LimitChoices($this->areas(), $this->courses(), $this->lists());
    }

    /**
     * The records the holdings are limited to, read only for the types they name.
     *
     * @param  list<GivenRole>  $holdings  The holdings a page draws.
     */
    public function forHoldings(array $holdings): LimitChoices
    {
        $types = [];
        foreach ($holdings as $holding) {
            if ($holding->limit !== null && $holding->limit->type instanceof HoldingLimitType) {
                $types[$holding->limit->type->value] = true;
            }
        }

        return new LimitChoices(
            isset($types[HoldingLimitType::Area->value]) ? $this->areas() : null,
            isset($types[HoldingLimitType::Course->value]) ? $this->courses() : null,
            isset($types[HoldingLimitType::MailingList->value]) ? $this->lists() : null,
        );
    }

    /**
     * The areas, each with how deep it is drawn; null where their read is refused.
     *
     * @return ?list<array{area: PlaceShown, depth: int}>
     */
    private function areas(): ?array
    {
        try {
            $areas = $this->places->all(HardwareLocationType::Area);
        } catch (UnexpectedAnswer) {
            return null;
        }

        return $areas instanceof Refusal ? null : AreaTree::of($areas)->choicesFor(null)->rows;
    }

    /**
     * Each course's name by its id, in the order the API answers them; null where their read is refused.
     *
     * @return ?array<string, string>
     */
    private function courses(): ?array
    {
        try {
            $courses = $this->api->listCourses(limit: self::READ);
        } catch (UnexpectedAnswer) {
            return null;
        }
        if ($courses instanceof Refusal) {
            return null;
        }
        $names = [];
        foreach ($courses->items as $course) {
            $names[$course->id] = $course->name;
        }

        return $names;
    }

    /**
     * Each mailing list's name by its id, in the order the API answers them; null where their read is refused.
     *
     * @return ?array<string, string>
     */
    private function lists(): ?array
    {
        try {
            $lists = $this->api->listMailingLists(limit: self::READ);
        } catch (UnexpectedAnswer) {
            return null;
        }
        if ($lists instanceof Refusal) {
            return null;
        }
        $names = [];
        foreach ($lists->items as $list) {
            $names[$list->id] = $list->name;
        }

        return $names;
    }
}
