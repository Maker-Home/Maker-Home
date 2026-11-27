<?php

declare(strict_types=1);

namespace Tests\Unit\Enums;

use App\Enums\CalendarSeats;
use App\Enums\CalendarShow;
use App\Enums\CalendarTone;
use App\Enums\CalendarView;
use App\Enums\CertificationGrantMethod;
use App\Enums\CertificationState;
use App\Enums\CodePanelState;
use App\Enums\PageArea;
use App\Enums\PageWidth;
use App\Enums\ScanTone;
use App\Enums\Tone;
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

    public function test_each_tone_of_a_status_and_an_alert_has_its_own_colour_and_only_a_fault_interrupts(): void
    {
        $this->assertSame(['bg-success-lt', 'bg-warning-lt', 'bg-danger-lt', 'bg-info-lt', 'bg-secondary-lt'], array_map(static fn (Tone $tone): string => $tone->statusColour(), Tone::cases()));
        $this->assertSame(['alert-success', 'alert-warning', 'alert-danger', 'alert-info', 'alert-secondary'], array_map(static fn (Tone $tone): string => $tone->alertColour(), Tone::cases()));
        $this->assertSame(['status', 'status', 'alert', 'status', 'status'], array_map(static fn (Tone $tone): string => $tone->alertRole(), Tone::cases()));
    }

    public function test_each_tone_of_a_scans_answer_has_its_own_icon_and_its_own_word(): void
    {
        $this->assertSame(['accepted', 'warning', 'refused'], array_map(static fn (ScanTone $tone): string => $tone->value, ScanTone::cases()));
        $this->assertSame(['circle-check', 'alert-triangle', 'circle-x'], array_map(static fn (ScanTone $tone): string => $tone->icon(), ScanTone::cases()));
        $this->assertSame(['Accepted', 'Warning', 'Not accepted'], array_map(static fn (ScanTone $tone): string => $tone->word(), ScanTone::cases()));
        $this->assertSame([Tone::Success, Tone::Warning, Tone::Danger], array_map(static fn (ScanTone $tone): Tone => $tone->tone(), ScanTone::cases()));
        foreach (ScanTone::cases() as $tone) {
            $this->assertFileExists(dirname(__DIR__, 3).'/resources/icons/'.$tone->icon().'.svg');
        }
    }

    public function test_each_state_of_the_code_panel_has_its_own_word_and_each_line_its_own_icon(): void
    {
        $this->assertSame(['open', 'paying', 'used', 'ended'], array_map(static fn (CodePanelState $state): string => $state->value, CodePanelState::cases()));
        $this->assertSame([null, 'hourglass', 'circle-check', 'hourglass-off'], array_map(static fn (CodePanelState $state): ?string => $state->icon(), CodePanelState::cases()));
        $this->assertSame(['Open', 'Paying', 'Used', 'Ended'], array_map(static fn (CodePanelState $state): string => $state->word(), CodePanelState::cases()));
        foreach ([CodePanelState::Paying, CodePanelState::Used, CodePanelState::Ended] as $state) {
            $this->assertFileExists(dirname(__DIR__, 3).'/resources/icons/'.$state->icon().'.svg');
        }
    }

    public function test_each_state_of_a_certification_has_the_apis_value_its_own_word_and_a_tone_by_what_it_asks(): void
    {
        $this->assertSame(['current', 'dueForRenewal', 'expired', 'lapsed', 'revoked', 'notHeld'], array_map(static fn (CertificationState $state): string => $state->value, CertificationState::cases()));
        $words = array_map(static fn (CertificationState $state): string => $state->word(), CertificationState::cases());
        $this->assertSame(['Current', 'Due for renewal', 'Expired', 'Lapsed', 'Revoked', 'Not held'], $words);
        $this->assertSame($words, array_unique($words), 'Each state has its own word, so the colour is never the only sign.');
        $this->assertSame('mh-cert__state', CertificationState::Current->classes());
        $this->assertSame('mh-cert__state mh-cert__state--due', CertificationState::DueForRenewal->classes());
        $this->assertSame(CertificationState::Expired->classes(), CertificationState::Revoked->classes());
        $this->assertSame('mh-cert__state mh-cert__state--stopped', CertificationState::Expired->classes());
        $this->assertSame(CertificationState::Lapsed->classes(), CertificationState::NotHeld->classes());
        $this->assertSame('mh-cert__state mh-cert__state--none', CertificationState::NotHeld->classes());
    }

    public function test_each_way_a_certification_is_granted_has_the_apis_value_and_its_own_words(): void
    {
        $this->assertSame(['class', 'hand', 'import'], array_map(static fn (CertificationGrantMethod $method): string => $method->value, CertificationGrantMethod::cases()));
        $this->assertSame(['Granted for a class', 'Granted by hand', 'Imported'], array_map(static fn (CertificationGrantMethod $method): string => $method->words(), CertificationGrantMethod::cases()));
    }
}
