<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\ShowEvent;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Support\InPlace;

/**
 * An event's page is its form (docs/design.md D317): the head names the form and takes the event's new
 * tag after a press on an attached record, the form holds what is no field before its first section, a
 * group is open only to who may change it and is not read where it is posted anyway, and a double
 * booking is drawn at the place with Book anyway beside its words.
 */
final class EventPageFormTest extends EventsScreenTestCase
{
    /** The event's page. */
    private const string PAGE = 'http://localhost/admin/events/'.self::EVENT;

    public function test_the_head_names_the_form_renews_its_tag_and_the_form_holds_what_is_no_field_before_its_first_section(): void
    {
        $this->managing();
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        $head = $document->getElementById('eventHead');
        $this->assertNotNull($head);
        $this->assertSame(ShowEvent::FORM_ID, $head->getAttribute('data-mh-record-form'));
        $this->assertTrue($head->hasAttribute('data-mh-record-renews'), 'A press on an attached record leaves the form as typed and takes the event\'s new tag.');
        $form = $document->getElementById(ShowEvent::FORM_ID);
        $this->assertNotNull($form);
        foreach (['_token', '_method', 'etag', 'idempotencyKey'] as $name) {
            $field = $form->querySelector('input[name="'.$name.'"]');
            $this->assertNotNull($field, $name.' is drawn.');
            $this->assertNull($field->closest('[data-mh-record-section]'), $name.' stands in no section, so it is never read as a change.');
        }
        $this->assertSame(0, $form->querySelectorAll('form, details.mh-confirm-action')->length, 'No form and no box that asks first stands inside the form.');
        $this->assertSame('eventDetails', $form->parentElement?->getAttribute('id'));
    }

    public function test_a_picture_set_by_someone_else_is_a_field_drawn_otherwise_so_the_head_takes_no_new_tag_over_it(): void
    {
        $this->managing();
        $this->scriptChoices();
        $general = static fn (?string $pictureId): array => self::managed([], ['type' => 'generalEvent', 'course' => null,
            ...($pictureId === null ? [] : ['picture' => ['id' => $pictureId, 'etag' => '"rfb5ff656390935ab3817f727ac188b89"', 'url' => 'https://server.example.org/api/v1/events/'.self::EVENT.'/pictures/'.$pictureId, 'width' => 640, 'height' => 360]])]);
        // Each read of the page is answered the next of these, in turn.
        foreach (['PicturePicturePicture1', 'PicturePicturePicture1', 'PicturePicturePicture2', null] as $pictureId) {
            $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $general($pictureId));
        }
        $drawn = fn (): array => self::compared((string) $this->get(self::PAGE)->assertOk()->getContent());

        $first = $drawn();

        $this->assertSame($first, $drawn(), 'The page read again as it was draws every field as it was, so the head may take its new tag.');
        $this->assertNotSame($first, $drawn(), 'Another picture set since is a field drawn otherwise.');
        $this->assertNotSame($first, $drawn(), 'The picture removed since is a field drawn otherwise.');
    }

    public function test_a_person_who_may_change_nothing_finds_every_group_disabled_and_a_form_posted_anyway_calls_nothing(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::AccessAreaView, PermissionKey::AccessToolView);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $everything = [...self::unchangedEdit(self::managed()), 'note' => 'Bring gloves.', 'registration' => 'none', 'reason' => 'Moved.',
            'access' => ['drawn' => 'drawn', 'areaIds' => [self::AREA], 'startsBeforeMinutes' => '5', 'endsAfterMinutes' => '5'],
            'links' => [['title' => 'Slides', 'address' => 'https://example.org/slides', 'position' => '1']], 'linksDrawn' => 'drawn',
            'pay' => ['type' => 'none', 'sent' => '1'], 'taxClasses' => ['classSeat' => 'supplies'], 'itemIdsDrawn' => '1', 'itemIds' => [self::AREA]];
        $this->patch(self::PAGE, $everything);

        foreach (['eventOwnFields', 'eventWhoFields', 'eventPriceFields', 'eventTimes', 'eventPlace', 'eventAccessGroup', 'eventOwnFieldsAfter'] as $group) {
            $fieldset = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('fieldset[data-testid="'.$group.'"]');
            $this->assertNotNull($fieldset, $group.' is drawn.');
            $this->assertTrue($fieldset->hasAttribute('disabled'), $group.' is drawn disabled.');
        }
        self::assertControlDisabled($this->get(self::PAGE)->assertOk(), 'save');
        $this->assertSame([], array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')), 'Nothing posted is read: no call is made.');
    }

    public function test_a_double_booking_is_drawn_in_the_card_location_with_book_anyway_beside_it_and_what_was_typed_kept(): void
    {
        $this->managing();
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $clash = 'Area one is booked then by Laser night, from 6:00 PM to 8:00 PM.';
        $this->api->respond('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 409, self::refused('areaClash', $clash));
        $moved = self::unchangedEdit(self::managed());
        $moved['meetings'][0]['startsAt'] = self::typed(self::at('+3 days'));

        $this->patch(self::PAGE, $moved)->assertRedirect(self::PAGE);
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $place = (string) HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="place"]')?->outerHTML;
        $this->assertStringContainsString($clash, $place);
        $this->assertMatchesRegularExpression('#data-testid="doubleBooking".*name="allowDoubleBooking" value="1"[^>]*data-testid="saveAnyway">Book anyway</button>#s', $place, 'Book anyway stands beside the server\'s words, in the card.');
        $this->assertStringNotContainsString('data-testid="saveAnyway"', InPlace::part($html, 'eventHead'));
        $this->assertStringContainsString('value="'.self::typed(self::at('+3 days')).'"', $html, 'What was typed is kept.');
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($html, 'eventHead'), 'The head holds the changes not saved.');
    }

    /**
     * What the head's script compares to renew the form's tag (public/assets/recordHead.js, `valuesOf`): each
     * named field the form sends inside each of its sections that is not disabled, a box only where ticked,
     * by the section's id.
     *
     * @param  string  $html  The page.
     * @return array<string, list<array{0: string, 1: string}>>
     */
    private static function compared(string $html): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $form = $document->getElementById(ShowEvent::FORM_ID);
        self::assertNotNull($form);
        $sections = [];
        foreach ($form->querySelectorAll('[data-mh-record-section]') as $section) {
            $values = [];
            foreach ($section->querySelectorAll('input[name], select[name], textarea[name]') as $field) {
                if ($field->closest('fieldset[disabled]') !== null || $field->hasAttribute('disabled')) {
                    continue;
                }
                $type = strtolower($field->getAttribute('type') ?? '');
                $value = match (true) {
                    $field->tagName === 'SELECT' => implode('/', array_map(static fn (Element $option): string => (string) $option->getAttribute('value'), iterator_to_array($field->querySelectorAll('option[selected]')))),
                    $field->tagName === 'TEXTAREA' => (string) $field->textContent,
                    in_array($type, ['checkbox', 'radio'], true) => $field->hasAttribute('checked') ? (string) $field->getAttribute('value') : null,
                    $type === 'file' => '',
                    default => (string) $field->getAttribute('value'),
                };
                if ($value !== null) {
                    $values[] = [(string) $field->getAttribute('name'), $value];
                }
            }
            $sections[(string) $section->getAttribute('id')] = $values;
        }

        return $sections;
    }

    /**
     * Sign in an admin who changes the event and repeats it.
     */
    private function managing(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventPublish, PermissionKey::EventsEventCreate);
    }
}
