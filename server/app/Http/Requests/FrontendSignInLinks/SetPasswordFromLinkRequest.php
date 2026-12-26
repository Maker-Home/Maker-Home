<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSignInLinks;

use App\Http\Requests\ApiRequest;
use App\Services\SignInPages\Passwords;
use App\Support\Challenges\SentChallengeAnswer;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NotARecord;
use App\Support\Contract\SecretInput;
use App\Support\PublicId;

/**
 * The input of setting a password from the set-up or reset link a browser opened (SEC-20,
 * SEC-21, SEC-32): the password chosen, and the id of the opening the page showed, so the password is set
 * from that link and from no link opened in the browser since. How long it must be is the person's, so it is checked by
 * {@see Passwords} once the link names the person, and answered `invalidArgument` naming `password`.
 */
#[Example(['password' => 'correct horse battery staple', 'openingId' => 'Zr2gY6nB'])]
#[SecretInput('password')]
#[Describes('The new password. Its least length is the person\'s, which opening the link answers.', field: 'password')]
#[Describes('The id of the opening the page that is pressed showed, as `openSignInLink` answered it. A password sent for an opening the browser no longer holds, another link having been opened in it since, is refused `anotherLinkOpened` and nothing is changed.', field: 'openingId')]
#[NotARecord('openingId', 'The id of a sign-in link\'s opening, a step of signing in that the link\'s own code reads, and no record.')]
#[Describes('The answer to the challenge readSignInChallenge gave: the challenge\'s id, a full stop, and the response. Demanded of a caller who is nobody while a challenge plugin is on, as the organization\'s challengeRequired says.', field: 'challengeAnswer')]
final class SetPasswordFromLinkRequest extends ApiRequest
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
            'password' => ['required', 'string', 'max:'.Passwords::GREATEST_LENGTH],
            'openingId' => ['required', 'string', 'regex:/^[0-9A-Za-z]{'.PublicId::LENGTH.'}$/'],
            'challengeAnswer' => ['sometimes', 'string', 'max:'.SentChallengeAnswer::MAX_LENGTH],
        ];
    }

    /**
     * The password chosen, as it was typed.
     */
    public function password(): string
    {
        return (string) $this->validated('password');
    }

    /**
     * The id of the opening the password is set from.
     */
    public function openingId(): string
    {
        return (string) $this->validated('openingId');
    }

    /**
     * The answer to the challenge of signing in; null where none is sent.
     */
    public function challengeAnswer(): ?string
    {
        $value = $this->validated('challengeAnswer');

        return is_string($value) ? $value : null;
    }
}
