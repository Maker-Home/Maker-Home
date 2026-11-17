{{--
    How an integration key stands, as the API answers it (`state`, `quiet`, `permissions` and
    `permissionsHeld`, docs/design.md API-22, INT-14, R130): revoked, past its end, or working. A working key
    reads what it holds now beside what it was given: nothing, less than it was given, or all of it, and
    then gone quiet where it is expected to call and has not, else working. Nothing is worked out here but
    the words. A state this frontend does not know is shown in the API's own word. With $since, a revoked
    key says when.
--}}
@props(['key', 'since' => false])
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php($state = $key->state instanceof \App\ApiClient\IntegrationKeyState ? $key->state : null)
@if ($state === \App\ApiClient\IntegrationKeyState::Revoked)
    <span class="badge bg-danger-lt" data-testid="keyState">Revoked{{ $since && $key->revokedAt !== null ? ' '.$moments->show($key->revokedAt) : '' }}</span>
@elseif ($state === \App\ApiClient\IntegrationKeyState::Ended)
    <span class="badge bg-secondary-lt" data-testid="keyState">Expired</span>
@elseif ($state === null)
    <span class="badge bg-secondary-lt" data-testid="keyState">{{ is_string($key->state) ? $key->state : '' }}</span>
@elseif ($key->permissionsHeld === [])
    <span class="badge bg-danger-lt" data-testid="keyState">Has no permissions now</span>
@elseif (array_diff($key->permissions, $key->permissionsHeld) !== [])
    <span class="badge bg-warning-lt" data-testid="keyState">Has fewer permissions than it was given</span>
@elseif ($key->quiet)
    <span class="badge bg-warning-lt" data-testid="keyState">Gone quiet</span>
@else
    <span class="badge bg-success-lt" data-testid="keyState">Active</span>
@endif
