<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Enums\Catalogue\Permission;
use App\Enums\Notifications\WordingVersion;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\AsksBeforeAnotherPerson;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\PublicId;
use Illuminate\Validation\Rule;

/**
 * The input of sending an admin a notification as a test (NTF-1): the version, which
 * goes by the first of the notification's channels that carries it and reaches the admin.
 */
#[Example(['version' => 'long'])]
#[AsksBeforeAnotherPerson('toPersonId', Permission::MessagesNotificationEdit)]
#[Describes('The version sent: the long one, which email carries, or the short one, which a chat message carries.', field: 'version')]
#[Describes('The person the test goes to, to their own addresses: one the caller may see. Left out, it goes to the caller; a key that calls alone names the person.', field: 'toPersonId')]
final class SendNotificationTestRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['version' => ['required', Rule::enum(WordingVersion::class)], 'toPersonId' => ['sometimes', 'string', 'regex:/^[0-9A-Za-z]{'.PublicId::LENGTH.'}$/']];
    }

    /**
     * The version.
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
