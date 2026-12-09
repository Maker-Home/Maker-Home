<?php

declare(strict_types=1);

namespace App\Http\Requests\Tools;

use App\Enums\Access\ToolSessionMode;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Models\Tools\Tool;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of making a tool (docs/design.md ACC-29, D284, ACC-9): its name, and the area it belongs to,
 * how its sessions run and for how long, each if wanted.
 */
#[Describes('What the organization calls the tool, as its members know it.', field: 'name')]
#[Describes('The area it belongs to, by its id, which the caller must reach. Left out or null for none, which makes it a system admin\'s alone; an area\'s steward names their own area or one inside it.', field: 'areaId')]
#[Describes('How its sessions run: `onOnly`, on only for a set time, which the holder\'s scan again extends, or `onAndOff`, which the holder\'s scan again ends. Left out for `onAndOff`.', field: 'sessionMode')]
#[Describes('How long a session runs, in seconds, from 60 to 86400. Left out for 14400, four hours.', field: 'sessionSeconds')]
#[Example(['name' => 'Laser engraver', 'areaId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'sessionMode' => 'onAndOff', 'sessionSeconds' => 14400])]
final class CreateToolRequest extends ApiRequest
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
            'name' => ['required', ...PlaceFields::NAME_RULES],
            'areaId' => ['sometimes', 'nullable', 'string', PlaceFields::ID_PATTERN],
            'sessionMode' => ['sometimes', 'string', Rule::enum(ToolSessionMode::class)],
            'sessionSeconds' => ['sometimes', 'integer:strict', 'min:'.Tool::FEWEST_SESSION_SECONDS, 'max:'.Tool::MOST_SESSION_SECONDS],
        ];
    }

    /**
     * The name asked for.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * The area asked for; null for none.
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
