{{--
    How an integration key stands, as the API answers it (`state`, `quiet`, `permissions` and
    `grantedPermissions`, docs/design.md API-22, INT-14, R130): revoked, past its end, or working. A working key
    reads what it holds now beside what it was given: nothing, less than it was given, or all of it, and
    then gone quiet where it is expected to call and has not, else working. Nothing is worked out here but
    the words. A state this frontend does not know is shown in the API's own word. With $since, a revoked
    key says when.
--}}
@props(['key', 'since' => false])
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php($state = $key->state instanceof \App\ApiClient\IntegrationKeyState ? $key->state : null)
@if ($state === \App\ApiClient\IntegrationKeyState::Revoked)
    <x-status tone="danger" data-testid="keyState">Revoked{{ $since && $key->revokedAt !== null ? ' '.$moments->show($key->revokedAt) : '' }}</x-status>
@elseif ($state === \App\ApiClient\IntegrationKeyState::Ended)
    <x-status tone="neutral" data-testid="keyState">Expired</x-status>
@elseif ($state === null)
    <x-status tone="neutral" data-testid="keyState">{{ is_string($key->state) ? $key->state : '' }}</x-status>
@elseif ($key->grantedPermissions === [])
    <x-status tone="danger" data-testid="keyState">Has no permissions now</x-status>
@elseif (array_diff($key->permissions, $key->grantedPermissions) !== [])
    <x-status tone="warning" data-testid="keyState">Has fewer permissions than it was given</x-status>
@elseif ($key->quiet)
    <x-status tone="warning" data-testid="keyState">Gone quiet</x-status>
@else
    <x-status tone="success" data-testid="keyState">Active</x-status>
@endif
