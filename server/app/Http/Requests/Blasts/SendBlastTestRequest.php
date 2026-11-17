<?php

declare(strict_types=1);

namespace App\Http\Requests\Blasts;

use App\Enums\Notifications\WordingVersion;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of sending a blast's test to the caller (docs/design.md MSG-4, D201): the version tested.
 */
#[Describes('The version tested: the long one goes to the caller by email; the short one by text where the caller may be texted, and otherwise as a chat message to the caller.', field: 'version')]
final class SendBlastTestRequest extends ApiRequest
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
            'version' => ['required', Rule::enum(WordingVersion::class)],
        ];
    }

    /**
     * The version tested.
     */
    public function version(): WordingVersion
    {
        return WordingVersion::from((string) $this->validated('version'));
    }
}
