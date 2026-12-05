<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\FieldType;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ViewMarkup;
use Tests\TestCase;

/**
 * A field is as wide as what goes in it (docs/codingStandards.md, Pages). Every view is walked, its
 * comments removed, and each `<x-field>` is read. One that holds a thing of a known length names its
 * `width`, written or bound: a field of the type date, time, number, tel, email or url, given as written
 * words or as a case of `FieldType`, and a field whose `field` or `name`, as written, ends in postalCode,
 * region, city, phone or email. A type or a name worked out when the page is drawn is not read.
 *
 * It keeps no list of views left out: when it passes, every view follows the rule.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class FieldWidthsTest extends TestCase
{
    /**
     * The types of a field that holds a thing of a known length.
     *
     * @var list<string>
     */
    private const array SIZED_TYPES = ['date', 'time', 'number', 'tel', 'email', 'url'];

    /** The ends of a field's name that hold a thing of a known length. */
    private const string SIZED_NAMES = '/(?:postalCode|region|city|phone|email)$/';

    public function test_every_field_of_a_known_length_names_its_width(): void
    {
        $views = ViewMarkup::views(resource_path('views'));

        $this->assertNotSame([], $this->sized($views), 'The walk finds the fields of a known length.');
        $this->assertSame([], $this->unsized($views), 'Each of these fields holds a thing of a known length: give it the width of what goes in it, short, medium or long (App\Enums\FieldWidth).');
    }

    public function test_the_check_finds_a_field_of_a_known_length_with_no_width_and_passes_one_with_a_width(): void
    {
        $found = $this->unsized(['sample.blade.php' => ViewMarkup::withoutComments(<<<'BLADE'
            {{-- <x-field field="startsOn" label="Starts" type="date" /> is a comment --}}
            <x-field field="startsOn" label="Starts" type="date" />
            <x-field field="seats" label="Seats" :type="\App\Enums\FieldType::Number" />
            <x-field field="postalAddress.city" label="City" />
            <x-field field="contact" name="emergencyContact[phone]" label="Phone" />
            <x-field field="note" label="Note" type="textarea" />
            <x-field field="name" label="Name" />
            <x-field field="endsOn" label="Ends" type="date" width="short" />
            <x-field field="email" label="Email" type="email" :width="$wide ? 'long' : 'full'" />
            <x-field :field="$field" label="Any" :type="$type" />
            <x-field-row testid="row"></x-field-row>
            BLADE)]);

        $this->assertSame([
            'sample.blade.php: startsOn',
            'sample.blade.php: seats',
            'sample.blade.php: postalAddress.city',
            'sample.blade.php: contact',
        ], $found);
    }

    /**
     * Each field of a known length that names no width, as its view and its field.
     *
     * @param  array<string, string>  $views  The views, by path, their comments removed.
     * @return list<string>
     */
    private function unsized(array $views): array
    {
        $found = [];
        foreach ($this->sized($views) as [$view, $field, $attributes]) {
            if (ViewMarkup::attribute($attributes, 'width') === null) {
                $found[] = $view.': '.$field;
            }
        }

        return $found;
    }

    /**
     * Each field of a known length, as its view, its field as written, and its attributes.
     *
     * @param  array<string, string>  $views  The views, by path, their comments removed.
     * @return list<array{string, string, string}>
     */
    private function sized(array $views): array
    {
        $sized = [];
        foreach ($views as $view => $blade) {
            foreach (ViewMarkup::tags($blade) as $tag) {
                if ($tag['name'] !== 'x-field' || $tag['closing']) {
                    continue;
                }
                $field = ViewMarkup::attribute($tag['attributes'], 'field');
                if (in_array($this->type($tag['attributes']), self::SIZED_TYPES, true) || $this->sizedName($tag['attributes'])) {
                    $sized[] = [$view, $field['value'] ?? '', $tag['attributes']];
                }
            }
        }

        return $sized;
    }

    /**
     * A field's type as written or as a case of `FieldType`; null where it is worked out when the page is drawn.
     *
     * @param  string  $attributes  The tag's attributes.
     */
    private function type(string $attributes): ?string
    {
        $type = ViewMarkup::attribute($attributes, 'type');
        if ($type === null) {
            return FieldType::Text->value;
        }
        if (! $type['bound']) {
            return $type['value'];
        }
        if (preg_match('/^\\\\?(?:App\\\\Enums\\\\)?FieldType::(\w+)$/', trim($type['value']), $case) === 1) {
            foreach (FieldType::cases() as $known) {
                if ($known->name === $case[1]) {
                    return $known->value;
                }
            }
        }

        return null;
    }

    /**
     * Whether the field's `field` or `name`, as written, ends in the name of a thing of a known length.
     *
     * @param  string  $attributes  The tag's attributes.
     */
    private function sizedName(string $attributes): bool
    {
        foreach (['field', 'name'] as $prop) {
            $value = ViewMarkup::attribute($attributes, $prop);
            if ($value !== null && ! $value['bound'] && preg_match(self::SIZED_NAMES, rtrim($value['value'], ']')) === 1) {
                return true;
            }
        }

        return false;
    }
}
