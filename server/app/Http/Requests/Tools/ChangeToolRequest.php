<?php

declare(strict_types=1);

namespace App\Http\Requests\Tools;

use App\Enums\Access\ToolSessionMode;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Models\Tools\Tool;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of changing a tool (docs/design.md ACC-29, D284, ACC-9): any of its name, its area, how its
 * sessions run and for how long.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[Describes('What the tool is called; a tool always has a name.', field: 'name', checkedBeyondRules: true)]
#[Describes('The area it now belongs to, by its id, which the caller must reach too; null for none, which makes it a system admin\'s alone.', field: 'areaId')]
#[Describes('How its sessions now run: `onOnly`, on only for a set time, which the holder\'s scan again extends, or `onAndOff`, which the holder\'s scan again ends. A session open now keeps how it runs.', field: 'sessionMode')]
#[Describes('How long a session now runs, in seconds, from 60 to 86400. A session open now keeps its limit, and an extension of one that runs on only takes the new time.', field: 'sessionSeconds')]
#[Example(['name' => 'Laser engraver 2', 'areaId' => null, 'sessionMode' => 'onOnly', 'sessionSeconds' => 1800])]
final class ChangeToolRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['sometimes', ...PlaceFields::NAME_RULES],
            'areaId' => ['sometimes', 'nullable', 'string', PlaceFields::ID_PATTERN],
            'sessionMode' => ['sometimes', 'string', Rule::enum(ToolSessionMode::class)],
            'sessionSeconds' => ['sometimes', 'integer:strict', 'min:'.Tool::FEWEST_SESSION_SECONDS, 'max:'.Tool::MOST_SESSION_SECONDS],
        ];
    }

    /**
     * The checks the rules cannot state: a name sent is not empty.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['name' => function (Validator $validator): void {
            if ($this->input('name') === '') {
                $validator->errors()->add('name', 'A tool has a name.');
            }
        }];
    }

    /**
     * The new name; null when not sent.
     */
    public function name(): ?string
    {
        $name = $this->validated('name');

        return is_string($name) ? $name : null;
    }

    /**
     * Whether the area is sent, to an area or to none.
     */
    public function changesArea(): bool
    {
        return array_key_exists('areaId', $this->validated());
    }

    /**
     * The new area; null for none, or when not sent.
     */
    public function areaId(): ?string
    {
        $id = $this->validated('areaId');

        return is_string($id) ? $id : null;
    }

    /**
     * How its sessions run, as sent; null when not sent.
     */
    public function sessionMode(): ?ToolSessionMode
    {
        $mode = $this->validated('sessionMode');

        return is_string($mode) ? ToolSessionMode::from($mode) : null;
    }

    /**
     * How long a session runs, in seconds, as sent; null when not sent.
     */
    public function sessionSeconds(): ?int
    {
        $seconds = $this->validated('sessionSeconds');

        return is_int($seconds) ? $seconds : null;
    }
}
