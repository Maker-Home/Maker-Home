<?php

declare(strict_types=1);

namespace Tests\Unit\Enums;

use App\Enums\CalendarSeats;
use App\Enums\CalendarShow;
use App\Enums\CalendarTone;
use App\Enums\CalendarView;
use App\Enums\PageArea;
use App\Enums\PageWidth;
use App\Enums\ScanTone;
use PHPUnit\Framework\TestCase;

final class KitEnumsTest extends TestCase
{
    public function test_a_page_says_its_width_with_one_of_two_words(): void
    {
        $this->assertSame(['full', 'reading'], array_map(static fn (PageWidth $width): string => $width->value, PageWidth::cases()));
        $this->assertSame('mh-page', PageWidth::Full->classes());
        $this->assertSame('mh-page mh-page--reading', PageWidth::Reading->classes());
    }

    public function test_only_the_admin_area_has_its_menu_down_the_side(): void
    {
        $this->assertSame(['public', 'member', 'admin'], array_map(static fn (PageArea $area): string => $area->value, PageArea::cases()));
        $this->assertTrue(PageArea::Admin->menuDownTheSide());
        $this->assertFalse(PageArea::Member->menuDownTheSide());
        $this->assertFalse(PageArea::Public->menuDownTheSide());
        $this->assertSame('mh-area-admin', PageArea::Admin->bodyClass());
    }

    public function test_the_calendars_views_and_chips_say_their_words_the_list_first(): void
    {
        $this->assertSame(['List', 'Month', 'Week'], array_map(static fn (CalendarView $view): string => $view->label(), CalendarView::cases()));
        $this->assertSame(['Classes', 'No sign-up needed', 'Free', 'Mine'], array_map(static fn (CalendarShow $word): string => $word->label(), CalendarShow::cases()));
        $this->assertSame([CalendarShow::Classes], array_values(array_filter(CalendarShow::cases(), static fn (CalendarShow $word): bool => $word->beforeCategories())));
    }

    public function test_each_mark_of_a_line_has_its_own_class(): void
    {
        $seats = array_map(static fn (CalendarSeats $seats): string => $seats->classes(), CalendarSeats::cases());
        $tones = array_map(static fn (CalendarTone $tone): string => $tone->classes(), CalendarTone::cases());

        $this->assertSame($seats, array_unique($seats));
        $this->assertSame($tones, array_unique($tones));
        $this->assertSame('mh-seats mh-seats--full', CalendarSeats::Full->classes());
        $this->assertSame('badge bg-warning-lt', CalendarTone::Lacking->classes());
    }

    public function test_each_tone_of_a_scans_answer_has_its_own_icon_and_its_own_word(): void
    {
        $this->assertSame(['accepted', 'warning', 'refused'], array_map(static fn (ScanTone $tone): string => $tone->value, ScanTone::cases()));
        $this->assertSame(['circle-check', 'alert-triangle', 'circle-x'], array_map(static fn (ScanTone $tone): string => $tone->icon(), ScanTone::cases()));
        $this->assertSame(['Accepted', 'Warning', 'Not accepted'], array_map(static fn (ScanTone $tone): string => $tone->word(), ScanTone::cases()));
        foreach (ScanTone::cases() as $tone) {
            $this->assertFileExists(dirname(__DIR__, 3).'/resources/icons/'.$tone->icon().'.svg');
        }
    }
}
