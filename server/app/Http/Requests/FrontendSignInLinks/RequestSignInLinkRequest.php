<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSignInLinks;

use App\Enums\FrontendSignIn\FrontendLinkKind;
use App\Enums\SignInPages\LinkKind;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Validation\Rule;

/**
 * The input of asking for a link through a first-party frontend (docs/design.md SEC-16, SEC-20): the
 * address typed and what the link is to do. Any email address is taken, on file or not, as the server's
 * page takes it, and the answer never says which.
 */
#[Describes('The address typed. A link goes to it only where somebody may sign in with it; the answer is the same either way.', field: 'address')]
#[Describes('What the link is to do: sign the browser in, or set a new password.', field: 'kind')]
#[Example(['address' => 'person@example.org', 'kind' => 'signIn'])]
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
            'kind' => ['required', Rule::enum(FrontendLinkKind::class)],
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
     * The kind of link asked for, as the sign-in pages know it.
     */
    public function linkKind(): LinkKind
    {
        return match (FrontendLinkKind::from((string) $this->validated('kind'))) {
            FrontendLinkKind::SignIn => LinkKind::SignIn,
            FrontendLinkKind::PasswordReset => LinkKind::Reset,
        };
    }

    /**
     * Where the link lands: the frontend's page for links, on the origin of its own the first-party step
     * passed.
     *
     * @throws \LogicException When the call did not come through the first-party step, which every
     *                         operation of this tag stands behind.
     */
    public function landsAt(): string
    {
        $origin = $this->attributes->get(FirstPartyCall::ORIGIN_ATTRIBUTE);
        if (! is_string($origin)) {
            throw new \LogicException('A link asked through a frontend is asked behind the first-party step, which keeps the frontend\'s origin.');
        }

        return SignInPagesAddresses::frontendLanding($origin, SignInPagesAddresses::FRONTEND_LINK);
    }
}
