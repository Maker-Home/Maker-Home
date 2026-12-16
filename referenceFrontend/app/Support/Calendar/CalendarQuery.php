<?php

declare(strict_types=1);

namespace App\Support\Calendar;

use App\Enums\CalendarShow;
use App\Enums\CalendarView;
use App\Support\Ids;

/**
 * What the calendar's address asks: the view (`view`), the month (`month`, as `Y-m`), the filter's
 * words (`show`, comma-separated) and one of the organization's categories (`category`, its id). Every
 * link the calendar draws (a chip, a view, a month's arrow, the next month) is this with one thing
 * changed, so a link carries the calendar's own words and nothing else of the page's address. A word
 * that is not the calendar's is dropped, never refused: an address someone shared still opens the
 * calendar. What it asks is passed to the server, which filters; nothing here filters a session.
 */
final readonly class CalendarQuery
{
    /** How an id the API gives is written, which a category in the address must be to be passed on. */
    private const string ID = Ids::REGEX;

    /** @var list<CalendarShow> The filter's words, in the order the chips stand. */
    public array $show;

    /**
     * @param  CalendarView  $view  How the calendar is shown.
     * @param  ?string  $month  The month asked, as `Y-m`; null for today's.
     * @param  list<CalendarShow>  $show  The filter's words.
     * @param  ?string  $category  The id of the one category asked; null for none.
     */
    public function __construct(
        public CalendarView $view = CalendarView::List,
        public ?string $month = null,
        array $show = [],
        public ?string $category = null,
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
        $category = is_string($query['category'] ?? null) && preg_match(self::ID, $query['category']) === 1 ? $query['category'] : null;

        return new self($view ?? CalendarView::List, $month, $show, $category);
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
     * Whether any word of the filter, or a category, is set.
     */
    public function isFiltered(): bool
    {
        return $this->show !== [] || $this->category !== null;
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

        return new self($this->view, $this->month, $show, $this->category);
    }

    /**
     * The same with one word of the filter dropped, where it is set: for a visitor's address that names
     * the signed-in person's own.
     *
     * @param  CalendarShow  $word  The word.
     */
    public function without(CalendarShow $word): self
    {
        return $this->shows($word) ? $this->toggled($word) : $this;
    }

    /**
     * The same with a category asked, in place of any other, or with none where it is the one asked.
     * The server is asked for one category at a time.
     *
     * @param  string  $category  The category's id.
     */
    public function toggledCategory(string $category): self
    {
        return new self($this->view, $this->month, $this->show, $this->category === $category ? null : $category);
    }

    /**
     * The same with no category: for an address whose category the organization does not offer.
     */
    public function withoutCategory(): self
    {
        return new self($this->view, $this->month, $this->show);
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
        return new self($view, $this->month, $this->show, $this->category);
    }

    /**
     * The same in another month.
     *
     * @param  string  $month  The month, as `Y-m`.
     */
    public function inMonth(string $month): self
    {
        return new self($this->view, $month, $this->show, $this->category);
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
        if ($this->category !== null) {
            $query['category'] = $this->category;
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
