<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSignInLinks;

use App\Enums\FrontendSignIn\FrontendLinkType;
use App\Enums\SignInPages\LinkType;
use App\Http\Requests\ApiRequest;
use App\Support\Challenges\SentChallengeAnswer;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of asking for a link through a first-party frontend (docs/design.md SEC-16, SEC-20): the
 * address typed and what the link is to do. Any email address is taken, on file or not, as the server's
 * page takes it, and the answer never says which.
 */
#[Describes('The address typed. A link goes to it only where somebody may sign in with it; the answer is the same either way.', field: 'address')]
#[Describes('What the link is to do: sign the browser in, or set a new password.', field: 'type')]
#[Example(['address' => 'person@example.org', 'type' => 'signIn'])]
#[Describes('The answer to the challenge readSignInChallenge gave: the challenge\'s id, a full stop, and the response. Demanded of a caller who is nobody while a challenge plugin is on, as the organization\'s challengeRequired says.', field: 'challengeAnswer')]
final class RequestSignInLinkRequest extends ApiRequest
{
    /**
     * The fields, as the server's page asks them.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'address' => ['required', 'string', 'email', 'max:320'],
            'type' => ['required', Rule::enum(FrontendLinkType::class)->only(FrontendLinkType::asked())],
            'challengeAnswer' => ['sometimes', 'string', 'max:'.SentChallengeAnswer::MAX_LENGTH],
        ];
    }

    /**
     * The address typed, trimmed as the page trims it.
     */
    public function address(): string
    {
        return trim((string) $this->validated('address'));
    }

    /**
     * The type of link asked for, as the sign-in pages know it.
     *
     * @throws \LogicException For a type the rules do not take.
     */
    public function linkType(): LinkType
    {
        return match (FrontendLinkType::from((string) $this->validated('type'))) {
            FrontendLinkType::SignIn => LinkType::SignIn,
            FrontendLinkType::PasswordReset => LinkType::Reset,
            default => throw new \LogicException('A frontend asks for a sign-in link or a reset link, as the rules hold it.'),
        };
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
