<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Contracts\Permissions\ScopeSubjectResolver;
use App\Contracts\Stubs\StubBinding;
use App\Support\Api\Caller;
use Illuminate\Database\Eloquent\Model;

/**
 * The subjects of scoped tokens until the sign-in part binds its own (docs/design.md API-24, SEC-32): no
 * token has one, so a link's or a hand-over's token reaches no record.
 */
final readonly class NoScopeSubjectResolver implements ScopeSubjectResolver, StubBinding
{
    /**
     * None.
     *
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function getSubject(Caller $caller): ?Model
    {
        return null;
    }
}
