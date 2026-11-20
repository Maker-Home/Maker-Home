{{--
    The cells of a personal token's row, as the person's Sign-ins and tokens card and the Personal tokens
    section of the page of keys both draw them (docs/design.md API-18): its name, what it may do in the
    words of the server's list of the choices (`words`, an App\Support\SignIn\TokenChoiceWords), when it
    was made, when it was last used and when it ends. The headings are the table's: Name, What it may do,
    Created, Last used, Expires.
--}}
@props(['token', 'words'])
@inject('moments', 'App\Services\Admin\OrganizationTime')
<td>{{ $token->name }}</td>
<td data-testid="tokenCanDo">{{ $words->say($token->scopes, false) }}</td>
<td>{{ $moments->show($token->createdAt) }}</td>
<td>{{ $moments->show($token->lastUsedAt, 'Not used yet') }}</td>
<td>{{ $moments->show($token->expiresAt, 'No expiration') }}</td>
