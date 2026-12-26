<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Http\Requests\ApiRequest;
use App\Models\Hardware\Hardware;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Hardware\Screen;
use Illuminate\Validation\Validator;

/**
 * The input of setting what a piece of hardware is told to show while it waits (HW-9,
 * INT-14): a layout's name and its named values, both always sent, and a web page address, which
 * replace the whole. Read as sent: an empty layout is the empty text, no values is an empty object and no
 * address is null or left out, and the three together clear it.
 *
 * The rules give the types and the bounds; the shape of each name and value is {@see Screen}'s to
 * check, and `after()` hands each fault it finds to the field it is about: the layout, the values, or
 * the one value by its name. For a type that states its layouts (HW-9) the shape is checked against them:
 * the layout is one of them or empty, and no values are taken; an address is taken with an empty layout
 * alone, and only by such a type. An empty layout is a value of its own here, so the blank the API layer
 * refuses elsewhere is taken in that field and checked by the shape.
 */
#[Example(['layout' => 'welcome', 'values' => ['headline' => 'Welcome to the shop']])]
#[Describes('What the hardware shows while it waits, sent whole: it replaces what was set. An empty layout with no values and no url clears it. The words are read by whoever stands near, so nothing about a person and nothing that is a key, a code or a password belongs here.')]
#[Describes('The name of a layout the hardware knows, which its maker lists: empty, or a letter followed by letters and digits, at most 32 of them. For a type that states its layouts (x-catalogues.hardwareTypes, layouts), it is one of them or empty. For any other type the server knows no layout, and keeps any name of that shape.', field: 'layout', checkedBeyondRules: true)]
#[Describes('Up to eight named lines, in the order they are to be kept. Each name is a letter followed by letters and digits, at most 32 of them; each line is one line of plain text with no control character, neither < nor >, and nothing that begins as a key (mhk_). Lines need a layout: with an empty layout, send none. A type that states its layouts takes none.', field: 'values', checkedBeyondRules: true)]
#[Describes('A web page to show in place of a layout, for a type that states its layouts: an absolute https address with a host and no user or password, at most 2,048 characters, with no control character. Given, layout is empty. Null, or left out, for none. It grants the hardware\'s key nothing. It is kept on the record and in the audit trail whole, and the display shows whoever stands near it with no query, so it carries no secret.', field: 'url', checkedBeyondRules: true)]
final class SetHardwareScreenRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'layout' => ['present', 'string', 'max:'.Screen::LAYOUT_LENGTH],
            'values' => ['present', 'array', 'max:'.Screen::MOST_VALUES],
            'values.*' => ['string', 'min:1', 'max:'.Screen::VALUE_LENGTH],
            'url' => ['nullable', 'string', 'max:'.Screen::URL_LENGTH],
        ];
    }

    /**
     * The checks of the shape, which {@see Screen} makes: of the layout, of the values with each one by
     * its name, and of the web page address. A field of the wrong type is the rules' to refuse, and is not looked at here.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'layout' => function (Validator $validator): void {
                foreach ($this->faults() as $field => $fault) {
                    if ($field === 'layout') {
                        $validator->errors()->add($field, $fault);
                    }
                }
            },
            'values' => function (Validator $validator): void {
                foreach ($this->faults() as $field => $fault) {
                    if ($field !== 'layout' && $field !== 'url') {
                        $validator->errors()->add($field, $fault);
                    }
                }
            },
            'url' => function (Validator $validator): void {
                foreach ($this->faults() as $field => $fault) {
                    if ($field === 'url') {
                        $validator->errors()->add($field, $fault);
                    }
                }
            },
        ];
    }

    /**
     * What is to be shown, checked.
     *
     * @throws \InvalidArgumentException When it was not checked: the request is read before it passed.
     */
    public function screen(): Screen
    {
        $layout = $this->validated('layout');
        $values = [];
        foreach ((array) $this->validated('values') as $name => $value) {
            $values[(string) $name] = (string) $value;
        }

        $url = $this->validated('url');

        return new Screen(is_string($layout) ? $layout : '', $values, is_string($url) ? $url : null);
    }

    /**
     * The layout's field, whose empty text is a value of its own.
     *
     * @return list<string>
     */
    #[\Override]
    protected function ownValues(): array
    {
        return ['layout'];
    }

    /**
     * The faults of the shape, where the fields are of their types; none otherwise. They are checked
     * against the layouts of the type of the piece the path named.
     *
     * @return array<string, string>
     */
    private function faults(): array
    {
        $layout = $this->input('layout');
        $values = $this->input('values');
        $url = $this->input('url');

        $hardware = $this->route('hardwareId');
        $layouts = $hardware instanceof Hardware ? $hardware->typeOf()->layouts() : null;

        return is_string($layout) && is_array($values) && ($url === null || is_string($url)) ? Screen::faults($layout, $values, $layouts, $url) : [];
    }
}
