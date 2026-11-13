<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * What a hook is about, as `x-catalogues.hooks` groups the hooks.
 */
enum HookArea: string
{
    case People = 'people';
    case Membership = 'membership';
    case Integrations = 'integrations';
    case Messages = 'messages';
    case SignInAndSecurity = 'signInAndSecurity';
}
