<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Agreements;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * Where the page on which a parent or guardian signs their part of their child's agreement comes back
 * to (docs/design.md AGR-5, AGR-8): the child's registrations, named by `from=registrations` in the
 * field {@see AgreementReturn::FROM} of its address or its form; or else the child's page. Only that one
 * word is taken, never an address, so the page leads nowhere else.
 */
final readonly class ChildAgreementReturn
{
    /** The value of {@see AgreementReturn::FROM} for the child's registrations. */
    public const string FROM_REGISTRATIONS = 'registrations';

    /**
     * @param  bool  $registrations  Whether the page comes back to the child's registrations.
     */
    private function __construct(public bool $registrations) {}

    /**
     * Where a request to the page or its form comes back to: the child's registrations, where it names
     * them; or else the child's page.
     *
     * @param  Request  $request  The page's request, or its form's.
     */
    public static function of(Request $request): self
    {
        $from = $request->input(AgreementReturn::FROM, $request->query(AgreementReturn::FROM));

        return new self($from === self::FROM_REGISTRATIONS);
    }

    /**
     * The address it comes back to.
     *
     * @param  UrlGenerator  $urls  The routes.
     * @param  string  $personId  The child's id.
     */
    public function address(UrlGenerator $urls, string $personId): string
    {
        return $urls->route($this->registrations ? 'portal.profile.child.registrations' : 'portal.profile.child', ['personId' => $personId]);
    }

    /**
     * The words of the way back.
     *
     * @param  string  $childName  The child's name.
     */
    public function label(string $childName): string
    {
        return $this->registrations ? $childName.'\'s registrations' : $childName;
    }

    /**
     * What the page's own address and its form carry, so the way back is kept: the child's
     * registrations, or nothing.
     *
     * @return array<string, string>
     */
    public function carried(): array
    {
        return $this->registrations ? [AgreementReturn::FROM => self::FROM_REGISTRATIONS] : [];
    }
}
