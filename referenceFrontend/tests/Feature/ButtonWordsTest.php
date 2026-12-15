<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ViewMarkup;
use Tests\TestCase;

/**
 * A button's word is the table's, or the act's own verb (docs/codingStandards.md, Pages). Every view is
 * walked, its comments removed, and the words of each button are read: the words of a `<button>`, of an
 * element of the class btn and of `<x-button>`, the value of an input that sends a form, the label of
 * `<x-permitted-action>` and of `<x-confirm-action>` with its confirm, and the `save` of `<x-modal-page>`
 * and of `<x-record-head>`, a page's Save, Create on a new record's page.
 * A word given by a quoted string or a class's constant is read; one worked out when the page is drawn
 * is not. The test refuses:
 * - a word the table replaces, standing first: Update, Submit, Change, Retire, and Save followed by more
 *   words;
 * - a reserved word out of its meaning, where the test can tell: Save on a form or a record's head whose
 *   title starts with New, Create on a form whose title starts with Edit, and Cancel alone on a button that sends a form or
 *   opens a confirm, where Cancel alone is only a link out of a form.
 *
 * What breaks the rule today is named in {@see NOT_MOVED}, each as its view, its words and the word the
 * table gives in their place, in order. One named there that is gone fails the test, so the list only
 * shrinks.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class ButtonWordsTest extends TestCase
{
    /**
     * The buttons whose words the table refuses, each as its view, its words and the word in their
     * place, in order.
     *
     * @var list<string>
     */
    private const array NOT_MOVED = [];

    /**
     * The words the table replaces, each with the word that stands in its place.
     *
     * @var array<string, string>
     */
    private const array REPLACED = ['Update' => 'Save', 'Submit' => 'Save, or Create', 'Change' => 'Edit', 'Retire' => 'Delete'];

    /**
     * The props of a component that are the words of a button, by the component.
     *
     * @var array<string, list<string>>
     */
    private const array PROPS = ['x-permitted-action' => ['label'], 'x-confirm-action' => ['label', 'confirm'], 'x-modal-page' => ['save'], 'x-record-head' => ['save']];

    public function test_every_button_says_the_tables_word_or_the_acts_own_verb(): void
    {
        $found = $this->walk(ViewMarkup::views(resource_path('views')));

        $sorted = self::NOT_MOVED;
        sort($sorted);
        $this->assertSame($sorted, array_values(array_unique(self::NOT_MOVED)), 'NOT_MOVED is in order, each button once.');
        $this->assertSame([], array_values(array_diff($found, self::NOT_MOVED)), 'Each of these buttons says a word the table refuses: say the word after "use".');
        $this->assertSame([], array_values(array_diff(self::NOT_MOVED, $found)), 'Each of these says the table\'s word now, or is gone: take it out of NOT_MOVED.');
    }

    public function test_the_check_refuses_each_word_the_table_replaces_and_each_reserved_word_out_of_its_meaning(): void
    {
        $found = $this->walk(['words.blade.php' => ViewMarkup::withoutComments(<<<'BLADE'
            @use('App\Enums\PageReason')
            {{-- <button>Change</button> is a comment --}}
            <button type="submit" class="btn btn-primary"><x-icon name="pencil" /> Update</button>
            <a class="btn" href="{{ $back }}">+ Add price</a>
            <a class="btn" href="{{ $back }}">Cancel</a>
            <button>{{ $label }}</button>
            <button>Cancel</button>
            <button class="btn">Enable</button>
            <input type="submit" value="Submit">
            <x-modal-page title="Edit plan" save="Save the plan" :back="$back">
                <form method="post"><button class="btn">{{ 'Retire' }}</button></form>
            </x-modal-page>
            <x-modal-page title="New plan" save="Save" :back="$back"></x-modal-page>
            <x-modal-page :title="'Edit '.$plan->name" save="Create" :back="$back"></x-modal-page>
            <x-modal-page title="New plan" save="Create" :back="$back"></x-modal-page>
            <x-confirm-action id="end" :label="$hold ? 'Cancel' : 'End it'" title="End it?" :confirm="'Cancel the class'" action="/" />
            <x-permitted-action :label="PageReason::class" testid="t"><a class="btn">Change plan</a></x-permitted-action>
            BLADE)]);

        $this->assertSame([
            'words.blade.php: Cancel (use Cancel and the thing)',
            'words.blade.php: Change plan (use Edit)',
            'words.blade.php: Create (use Save)',
            'words.blade.php: Retire (use Delete)',
            'words.blade.php: Save (use Create)',
            'words.blade.php: Save the plan (use Save)',
            'words.blade.php: Submit (use Save, or Create)',
            'words.blade.php: Update (use Save)',
        ], $found);

        $heads = $this->walk(['head.blade.php' => <<<'BLADE'
            <x-record-head title="New program" form="programForm" save="Save" />
            <x-record-head title="New program" form="programForm" save="Create" />
            <x-record-head title="Spring" form="codeForm" save="Update" />
            <x-record-head :title="$program->name" form="programForm" />
            BLADE]);

        $this->assertSame(['head.blade.php: Save (use Create)', 'head.blade.php: Update (use Save)'], $heads, 'A record\'s head is read as a form is: Save on a new record\'s page, and a word the table replaces.');
    }

    /**
     * Each button whose words the table refuses, as its view, its words and the word in their place,
     * each once, in order.
     *
     * @param  array<string, string>  $views  The views, by path, their comments removed.
     * @return list<string>
     */
    private function walk(array $views): array
    {
        $found = [];
        foreach ($views as $path => $blade) {
            $imports = ViewMarkup::imports($blade);
            $tags = ViewMarkup::tags($blade);
            foreach ($tags as $index => $tag) {
                if ($tag['closing']) {
                    continue;
                }
                $title = in_array($tag['name'], ['x-modal-page', 'x-record-head'], true) ? $this->firstWord($this->said($tag['attributes'], 'title', $imports)[0] ?? '') : null;
                foreach ($this->words($blade, $tags, $index, $imports) as [$words, $sends]) {
                    $words = trim((string) preg_replace(['/\s+/', '/^(?:\+|&[a-z]+;|&#\d+;|\s)+/i'], [' ', ''], $words));
                    $instead = $this->instead($words, $sends, $title);
                    if ($instead !== null) {
                        $found[] = $path.': '.$words.' (use '.$instead.')';
                    }
                }
            }
        }
        $found = array_values(array_unique($found));
        sort($found);

        return $found;
    }

    /**
     * The word the table gives in place of a button's words, or null where they are the table's word or
     * the act's own verb.
     *
     * @param  string  $words  The button's words, trimmed.
     * @param  bool  $sends  Whether the button sends a form or opens a confirm, and is no link out.
     * @param  ?string  $title  The first word of the form's title, for a form's own save; null for any other button.
     */
    private function instead(string $words, bool $sends, ?string $title): ?string
    {
        $first = $this->firstWord($words);

        return match (true) {
            $first === null => null,
            isset(self::REPLACED[$first]) => self::REPLACED[$first],
            $first === 'Save' && $words !== 'Save' => 'Save',
            $first === 'Save' && $title === 'New' => 'Create',
            $first === 'Create' && $title === 'Edit' => 'Save',
            $words === 'Cancel' && $sends => 'Cancel and the thing',
            default => null,
        };
    }

    /**
     * The words a tag shows as a button, each with whether the button sends a form or opens a confirm;
     * none where it is no button or its words are worked out when the page is drawn.
     *
     * @param  string  $blade  The view's source, its comments removed.
     * @param  list<array{name: string, attributes: string, closing: bool, selfClosing: bool, start: int, end: int}>  $tags  Its tags.
     * @param  int  $index  The tag's place.
     * @param  array<string, string>  $imports  The classes the view names, by their short names.
     * @return list<array{string, bool}>
     */
    private function words(string $blade, array $tags, int $index, array $imports): array
    {
        $tag = $tags[$index];
        $words = [];
        foreach (self::PROPS[$tag['name']] ?? [] as $prop) {
            foreach ($this->said($tag['attributes'], $prop, $imports) as $said) {
                $words[] = [$said, $tag['name'] !== 'x-permitted-action'];
            }
        }
        $type = strtolower(ViewMarkup::attribute($tag['attributes'], 'type')['value'] ?? '');
        if ($tag['name'] === 'input') {
            if (in_array($type, ['submit', 'button'], true)) {
                foreach ($this->said($tag['attributes'], 'value', $imports) as $said) {
                    $words[] = [$said, $type === 'submit'];
                }
            }

            return $words;
        }
        $button = in_array($tag['name'], ['button', 'x-button'], true) || (! str_starts_with($tag['name'], 'x-') && in_array('btn', ViewMarkup::classes($tag['attributes']), true));
        if ($button && ! $tag['selfClosing']) {
            $content = ViewMarkup::content($blade, $tags, $index, $imports);
            if ($content !== null) {
                $link = $tag['name'] === 'a' || ($tag['name'] === 'x-button' && ViewMarkup::attribute($tag['attributes'], 'href') !== null);
                $words[] = [$content, ! $link && $type !== 'button'];
            }
        }

        return $words;
    }

    /**
     * What an attribute says: its words as written, or the words its expression can give.
     *
     * @param  string  $attributes  The tag's attributes.
     * @param  string  $name  The attribute.
     * @param  array<string, string>  $imports  The classes the view names, by their short names.
     * @return list<string>
     */
    private function said(string $attributes, string $name, array $imports): array
    {
        $value = ViewMarkup::attribute($attributes, $name);
        if ($value === null) {
            return [];
        }

        return $value['bound'] ? ViewMarkup::strings($value['value'], $imports) : [$value['value']];
    }

    /**
     * The first word of a button's words, after a leading mark such as "+"; null where they start with
     * no word, as an icon's "?".
     *
     * @param  string  $words  The words.
     */
    private function firstWord(string $words): ?string
    {
        $words = (string) preg_replace('/^(?:\s|\+|&[a-z]+;|&#\d+;)+/i', '', $words);

        return preg_match('/^(\p{L}[\p{L}\'’-]*)/u', $words, $first) === 1 ? $first[1] : null;
    }
}
