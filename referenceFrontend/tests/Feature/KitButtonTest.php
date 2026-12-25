<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ButtonVariant;
use App\Support\Kit\NoPermission;
use Tests\TestCase;

/**
 * The kit's button (`<x-button>`): a link or a button in the look of its variant, with the marks of the modal, the
 * parts it redraws and a press that only shows, drawn disabled with the kit's one sentence where the person may not
 * make its call (`docs/reference/frontend.md`, The kit's components).
 */
final class KitButtonTest extends TestCase
{
    public function test_a_link_is_drawn_in_its_variants_look_with_the_marks_it_is_given(): void
    {
        $html = trim((string) $this->blade('<x-button variant="primary" href="/admin/plans/1/edit" modal target="planPart" testid="editPlan">Edit</x-button>'));

        $this->assertMatchesRegularExpression('#^<a class="btn btn-primary" href="/admin/plans/1/edit"\s*data-mh-modal\s+data-mh-target="planPart"\s+data-testid="editPlan"\s*>Edit</a>$#', $html);
        $this->assertSame('<a class="btn btn-primary" href="https://example.org/slides" target="_blank" rel="noopener noreferrer">Open link</a>', trim((string) $this->blade('<x-button variant="primary" href="https://example.org/slides" new-tab>Open link</x-button>')), 'A link that opens in a new tab keeps no hold on the page that opened it.');
    }

    public function test_a_button_sends_its_form_with_its_pair_small_and_in_the_secondary_look_by_default(): void
    {
        $html = trim((string) $this->blade('<x-button small name="range" value="all" of="picture 2" testid="remove">Remove</x-button>'));

        $this->assertMatchesRegularExpression('#^<button type="submit" class="btn btn-outline-primary btn-sm"\s*name="range"\s+value="all"\s+data-testid="remove"\s*>Remove<span class="visually-hidden"> picture 2</span></button>$#', $html);
        $this->assertStringContainsString('type="button"', (string) $this->blade('<x-button type="button">Close</x-button>'), 'A type given stands in place of submit.');
        $this->assertStringContainsString('class="btn btn-danger"', (string) $this->blade('<x-button :variant="$variant">Delete</x-button>', ['variant' => ButtonVariant::Danger]));
    }

    public function test_another_attribute_is_written_as_given_a_bare_one_bare_before_the_parts_and_the_testid(): void
    {
        $html = trim((string) $this->blade('<x-button variant="primary" href="/join" modal target="planPart" testid="choose" data-mh-page aria-label="Choose {{ $name }}">Choose</x-button>', ['name' => 'A & B']));

        $this->assertSame('<a class="btn btn-primary" href="/join" data-mh-modal data-mh-page aria-label="Choose A &amp; B" data-mh-target="planPart" data-testid="choose">Choose</a>', $html);
    }

    public function test_a_button_that_only_shows_is_marked_so_and_any_other_is_not(): void
    {
        $html = trim((string) $this->blade('<x-button name="preview" value="1" target="documentPreview" testid="preview" shows-only>Preview</x-button>'));

        $this->assertMatchesRegularExpression('#^<button type="submit" class="btn btn-outline-primary"\s*name="preview"\s+value="1"\s+data-mh-shows-only\s+data-mh-target="documentPreview"\s+data-testid="preview"\s*>Preview</button>$#', $html);
        $this->assertStringNotContainsString('data-mh-shows-only', (string) $this->blade('<x-button variant="primary" testid="save">Save</x-button>'), 'A button that writes carries no mark.');
    }

    public function test_a_button_the_person_may_not_press_is_drawn_disabled_with_the_sentence(): void
    {
        $words = NoPermission::WORDS;

        $this->assertSame(
            '<button type="button" class="btn btn-outline-secondary btn-sm" disabled title="'.$words.'" data-testid="addPicture">Add picture<span class="visually-hidden">, '.$words.'</span></button>',
            trim((string) $this->blade('<x-button href="/add" small :when="false" testid="addPicture">Add picture</x-button>')),
        );
        $this->assertStringContainsString('disabled', (string) $this->blade('<x-button href="/edit" operation="changePlan" testid="editPlan">Edit</x-button>'), 'A person who may not make the call is shown it disabled.');
    }
}
