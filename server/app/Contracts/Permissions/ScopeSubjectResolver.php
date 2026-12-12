<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Support\Api\Caller;
use Illuminate\Database\Eloquent\Model;

/**
 * The subject of a caller's scoped token (docs/design.md API-24, SEC-32, SEC-33): the one record a
 * single-purpose link's token or a hand-over's was issued for. The sign-in part, which issues those
 * tokens, answers it; until it does, no token has a subject, so a scoped token reaches nothing.
 */
interface ScopeSubjectResolver
{
    /**
     * The record the caller's token was issued for: null for a caller with no token, a token issued for
     * no record (the scope everything, a personal token), or one whose record is gone.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function getSubject(Caller $caller): ?Model;
}
