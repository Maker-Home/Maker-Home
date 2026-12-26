<?php

declare(strict_types=1);

namespace App\Http\Requests\Broadcasts;

use App\Enums\Catalogue\Permission;
use App\Enums\Notifications\WordingVersion;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\AsksBeforeAnotherPerson;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\PublicId;
use Illuminate\Validation\Rule;

/**
 * The input of sending a broadcast's test to the caller (MSG-4, NTF-1): the version tested.
 */
#[Example(['version' => 'long'])]
#[AsksBeforeAnotherPerson('toPersonId', Permission::MessagesBroadcastSend)]
#[Describes('The version tested: the long one goes to the caller by email; the short one by text where the caller may be texted, and otherwise as a chat message to the caller.', field: 'version')]
#[Describes('The person the test goes to, to their own addresses: one the caller may see. Left out, it goes to the caller; a key that calls alone names the person.', field: 'toPersonId')]
final class SendBroadcastTestRequest extends ApiRequest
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
            'toPersonId' => ['sometimes', 'string', 'regex:/^[0-9A-Za-z]{'.PublicId::LENGTH.'}$/'],
        ];
    }

    /**
     * The version tested.
     */
    public function version(): WordingVersion
    {
        return WordingVersion::from((string) $this->validated('version'));
    }

    /**
     * The public id of the person the test goes to; null where none was named, so it goes to the caller.
     */
    public function toPersonId(): ?string
    {
        $id = $this->validated('toPersonId');

        return is_string($id) ? $id : null;
    }
}
