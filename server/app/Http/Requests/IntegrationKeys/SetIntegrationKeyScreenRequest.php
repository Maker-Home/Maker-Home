<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\IntegrationKeys\KeyScreen;
use Illuminate\Validation\Validator;

/**
 * The input of setting what an integration key is told to show while it waits (docs/design.md API-22,
 * INT-14): a layout's name and its named values, both always sent, which replace the whole. Read as sent:
 * an empty layout is the empty text and no values is an empty object, and the two together clear it.
 *
 * The rules give the types and the bounds; the shape of each name and value is {@see KeyScreen}'s to
 * check, and `after()` hands each fault it finds to the field it is about: the layout, the values, or
 * the one value by its name. An empty layout is a value of its own here, so the blank the API layer
 * refuses elsewhere is taken in that field and checked by the shape.
 */
#[Describes('What the thing behind the key shows while it waits, sent whole: it replaces what was set. An empty layout with no values clears it. The words are read by whoever stands near, so nothing about a person and nothing that is a key, a code or a password belongs here.')]
#[Describes('The name of a layout the thing behind the key knows, which its maker lists: empty, or a letter followed by letters and digits, at most 32 of them. The server knows no layout, and keeps any name of that shape.', field: 'layout', checkedBeyondRules: true)]
#[Describes('Up to eight named lines, in the order they are to be kept. Each name is a letter followed by letters and digits, at most 32 of them; each line is one line of plain text with no control character, neither < nor >, and nothing that begins as a key (mhk_) or a printed code (mhc_). Lines need a layout: with an empty layout, send none.', field: 'values', checkedBeyondRules: true)]
final class SetIntegrationKeyScreenRequest extends ApiRequest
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
            'layout' => ['present', 'string', 'max:'.KeyScreen::LAYOUT_LENGTH],
            'values' => ['present', 'array', 'max:'.KeyScreen::MOST_VALUES],
            'values.*' => ['string', 'min:1', 'max:'.KeyScreen::VALUE_LENGTH],
        ];
    }

    /**
     * The checks of the shape, which {@see KeyScreen} makes: of the layout, and of the values with each
     * one by its name. A field of the wrong type is the rules' to refuse, and is not looked at here.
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
                    if ($field !== 'layout') {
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
    public function screen(): KeyScreen
    {
        $layout = $this->validated('layout');
        $values = [];
        foreach ((array) $this->validated('values') as $name => $value) {
            $values[(string) $name] = (string) $value;
        }

        return new KeyScreen(is_string($layout) ? $layout : '', $values);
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
     * The faults of the shape, where both fields are of their types; none otherwise.
     *
     * @return array<string, string>
     */
    private function faults(): array
    {
        $layout = $this->input('layout');
        $values = $this->input('values');

        return is_string($layout) && is_array($values) ? KeyScreen::faults($layout, $values) : [];
    }
}
