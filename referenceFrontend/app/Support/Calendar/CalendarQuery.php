<?php

declare(strict_types=1);

namespace App\Support\Calendar;

use App\Enums\CalendarShow;
use App\Enums\CalendarView;

/**
 * What the calendar's address asks: the view (`view`), the month (`month`, as `Y-m`) and the filter's
 * words (`show`, comma-separated). Every link the calendar draws (a chip, a view, a month's arrow) is
 * this with one thing changed, so a link carries the calendar's own words and nothing else of the page's
 * address. A word that is not the calendar's is dropped, never refused: an address someone shared still
 * opens the calendar.
 */
final readonly class CalendarQuery
{
    /** @var list<CalendarShow> The filter's words, in the order the chips stand. */
    public array $show;

    /**
     * @param  CalendarView  $view  How the calendar is shown.
     * @param  ?string  $month  The month asked, as `Y-m`; null for today's.
     * @param  list<CalendarShow>  $show  The filter's words.
     */
    public function __construct(
        public CalendarView $view = CalendarView::List,
        public ?string $month = null,
        array $show = [],
    ) {
        $this->show = array_values(array_filter(
            CalendarShow::cases(),
            static fn (CalendarShow $word): bool => in_array($word, $show, true),
        ));
    }

    /**
     * What a page's address asks of the calendar.
     *
     * @param  array<array-key, mixed>  $query  The address's query, as the request gives it.
     */
    public static function fromQuery(array $query): self
    {
        $view = is_string($query['view'] ?? null) ? CalendarView::tryFrom($query['view']) : null;
        $month = is_string($query['month'] ?? null) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $query['month']) === 1 ? $query['month'] : null;
        $show = [];
        if (is_string($query['show'] ?? null)) {
            foreach (explode(',', $query['show']) as $word) {
                $known = CalendarShow::tryFrom($word);
                if ($known !== null) {
                    $show[] = $known;
                }
            }
        }

        return new self($view ?? CalendarView::List, $month, $show);
    }

    /**
     * Whether a word of the filter is set.
     *
     * @param  CalendarShow  $word  The word.
     */
    public function shows(CalendarShow $word): bool
    {
        return in_array($word, $this->show, true);
    }

    /**
     * Whether any word of the filter is set.
     */
    public function isFiltered(): bool
    {
        return $this->show !== [];
    }

    /**
     * Whether an event is shown under the filter: it matches every word set.
     *
     * @param  CalendarEvent  $event  The event.
     */
    public function matches(CalendarEvent $event): bool
    {
        foreach ($this->show as $word) {
            if (! in_array($word, $event->matches, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The same with one word of the filter added, or dropped where it is set.
     *
     * @param  CalendarShow  $word  The word.
     */
    public function toggled(CalendarShow $word): self
    {
        $show = $this->shows($word)
            ? array_values(array_filter($this->show, static fn (CalendarShow $set): bool => $set !== $word))
            : [...$this->show, $word];

        return new self($this->view, $this->month, $show);
    }

    /**
     * The same with no filter.
     */
    public function everything(): self
    {
        return new self($this->view, $this->month);
    }

    /**
     * The same in another view.
     *
     * @param  CalendarView  $view  The view.
     */
    public function inView(CalendarView $view): self
    {
        return new self($view, $this->month, $this->show);
    }

    /**
     * The same in another month.
     *
     * @param  string  $month  The month, as `Y-m`.
     */
    public function inMonth(string $month): self
    {
        return new self($this->view, $month, $this->show);
    }

    /**
     * The query a link writes, with what is the default left out.
     *
     * @return array<string, string>
     */
    public function toQuery(): array
    {
        $query = [];
        if ($this->view !== CalendarView::List) {
            $query['view'] = $this->view->value;
        }
        if ($this->month !== null) {
            $query['month'] = $this->month;
        }
        if ($this->show !== []) {
            $query['show'] = implode(',', array_map(static fn (CalendarShow $word): string => $word->value, $this->show));
        }

        return $query;
    }

    /**
     * A link to a page with this query.
     *
     * @param  string  $page  The page's address, with no query.
     */
    public function link(string $page): string
    {
        $query = $this->toQuery();

        return $query === [] ? $page : $page.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
