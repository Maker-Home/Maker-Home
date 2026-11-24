<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\ClassDemand\ClassDemandTabs;
use App\Http\Controllers\Admin\People\ShowEditDetails;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListBars;
use App\Support\Kit\NoPermission;
use Tests\TestCase;

/**
 * The kit's parts for a control a person lacks the permission for (docs/codingStandards.md, Pages): the
 * one sentence, the tabs it disables, `<x-permitted-action>`, the menu's entry, the admin form's field,
 * and the component page's section that shows each.
 */
final class KitNoPermissionTest extends TestCase
{
    public function test_one_sentence_is_said_and_no_part_holds_its_own(): void
    {
        $this->assertSame('You do not have permission for this.', NoPermission::WORDS);
        foreach ([AdminMenuEntry::class, ListBars::class, ShowEditDetails::class, ClassDemandTabs::class] as $class) {
            $this->assertFalse(defined($class.'::NO_PERMISSION'), $class.' says the kit\'s sentence and holds none of its own.');
        }
    }

    public function test_the_tabs_the_person_may_not_open_are_each_given_the_sentence(): void
    {
        $holds = static fn (PermissionKey $key): bool => $key === PermissionKey::EventsDemandView, PermissionKey::EventsDemandMineView;

        $disabled = NoPermission::tabs([
            'admin.classDemand.index' => PermissionKey::EventsDemandView, PermissionKey::EventsDemandMineView,
            'admin.classDemand.suggestions' => PermissionKey::EventsClassRequestView, PermissionKey::EventsClassRequestMineView,
            'admin.classDemand.offers' => PermissionKey::EventsTeachingOfferView, PermissionKey::EventsTeachingOfferMineView,
        ], $holds);

        $this->assertSame(['admin.classDemand.suggestions' => NoPermission::WORDS, 'admin.classDemand.offers' => NoPermission::WORDS], $disabled);
    }

    public function test_a_permitted_action_draws_the_working_control_or_a_disabled_button_that_says_why(): void
    {
        $working = '<a class="btn btn-primary" href="/close" data-testid="close">Close</a>';
        $words = NoPermission::WORDS;

        $this->assertSame($working, trim((string) $this->blade('<x-permitted-action :when="true" label="Close" testid="close">'.$working.'</x-permitted-action>')));
        $this->assertSame(
            '<button type="button" class="btn btn-outline-secondary" disabled title="'.$words.'" data-testid="close">Close<span class="visually-hidden">, '.$words.'</span></button>',
            trim((string) $this->blade('<x-permitted-action :when="false" label="Close" testid="close">'.$working.'</x-permitted-action>')),
        );
        $this->assertSame(
            '<button type="button" class="btn btn-outline-secondary btn-sm ms-2" disabled title="'.$words.'" data-testid="remove">Remove<span class="visually-hidden">, '.$words.'</span></button>',
            trim((string) $this->blade('<x-permitted-action :when="false" label="Remove" testid="remove" small class="ms-2">'.$working.'</x-permitted-action>')),
        );
    }

    public function test_a_menu_entry_the_person_may_not_open_is_drawn_disabled_with_the_sentence(): void
    {
        $words = NoPermission::WORDS;

        $this->assertSame(
            '<span class="nav-link disabled" aria-disabled="true" title="'.$words.'"><span class="nav-link-title">Audit trail</span><span class="visually-hidden">, '.$words.'</span></span>',
            trim((string) $this->blade('<x-menu.entry href="/admin/audit" label="Audit trail" no-permission />')),
        );
        $this->assertSame(
            '<span class="nav-link disabled" aria-disabled="true"><span class="nav-link-title">Home</span></span>',
            trim((string) $this->blade('<x-menu.entry href="/" label="Home" disabled />')),
            'An entry greyed offline says nothing of permission.',
        );
    }

    public function test_a_field_the_person_may_not_change_is_drawn_disabled_with_its_value_and_the_sentence_as_its_hint(): void
    {
        $faults = new FormFaults;
        $input = (string) $this->blade("@include('admin.shared.field', ['form' => 'details', 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'value' => 'Sample Person', 'hint' => 'As on the badge.', 'noPermission' => true])", ['faults' => $faults]);
        $textarea = (string) $this->blade("@include('admin.shared.field', ['form' => 'details', 'field' => 'note', 'name' => 'note', 'label' => 'Note', 'type' => 'textarea', 'value' => 'Bring glasses.', 'noPermission' => true])", ['faults' => $faults]);

        $this->assertMatchesRegularExpression('#<input type="text" class="form-control" id="details-name" name="name"\s+value="Sample Person"[^>]*\sdisabled\s[^>]*aria-describedby="details-name-hint"#', $input);
        $this->assertStringContainsString('<div class="form-hint" id="details-name-hint">'.NoPermission::WORDS.'</div>', $input);
        $this->assertStringNotContainsString('As on the badge.', $input, 'The sentence stands in place of the hint given.');
        $this->assertMatchesRegularExpression('#<textarea [^>]*name="note"[^>]*\sdisabled\s[^>]*>Bring glasses\.</textarea>#', $textarea);
        $this->assertStringContainsString(NoPermission::WORDS.'</div>', $textarea);
    }

    public function test_the_component_page_shows_each_part_for_a_person_without_the_permission(): void
    {
        $html = (string) $this->get('/components')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<section class="mh-kit-part" aria-labelledby="noPermissionTitle" data-testid="noPermission">(.*?)</section>#s', $html, $found));
        $part = $found[1] ?? '';
        $words = NoPermission::WORDS;

        $this->assertStringContainsString('<a class="btn btn-primary" href="'.url('/components').'" data-testid="samplePermitted">Close</a>', $part);
        $this->assertStringContainsString('disabled title="'.$words.'" data-testid="sampleNotPermitted">Close', $part);
        $this->assertStringContainsString('class="btn btn-outline-secondary btn-sm" disabled title="'.$words.'" data-testid="sampleNotPermittedSmall">Remove', $part);
        $this->assertStringContainsString('aria-disabled="true" title="'.$words.'"><span class="nav-link-title">Audit trail</span>', $part);
        $this->assertStringContainsString('<a class="opacity-50" aria-disabled="true" title="'.$words.'">Offers', $part);
        $this->assertStringNotContainsString('aria-disabled="true" title="'.$words.'">Demand', $part);
        $this->assertMatchesRegularExpression('#name="name"\s+value="Sample Person"[^>]*\sdisabled\s#', $part);
        $this->assertMatchesRegularExpression('#<fieldset disabled>.*data-testid="sampleNoPermissionSave">Save the note.*</fieldset>#s', $part);
        $this->assertStringNotContainsString('type="submit"', $part, 'The form\'s submit is drawn disabled in its place.');
    }
}
