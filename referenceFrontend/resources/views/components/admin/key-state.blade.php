{{--
    How an integration key stands, as the API answers it (`state`, docs/design.md API-22, INT-14): revoked,
    past its end, or working, and a working key expected to call that has not is shown gone quiet. A state
    this frontend does not know is shown in the API's own word. With $since, a revoked key says when.
--}}
@props(['key', 'since' => false])
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php($state = $key->state instanceof \App\ApiClient\IntegrationKeyState ? $key->state : null)
@if ($state === \App\ApiClient\IntegrationKeyState::Revoked)
    <span class="badge bg-danger-lt" data-testid="keyState">Revoked{{ $since && $key->revokedAt !== null ? ' '.$moments->show($key->revokedAt) : '' }}</span>
@elseif ($state === \App\ApiClient\IntegrationKeyState::Ended)
    <span class="badge bg-secondary-lt" data-testid="keyState">Ended</span>
@elseif ($state === null)
    <span class="badge bg-secondary-lt" data-testid="keyState">{{ is_string($key->state) ? $key->state : '' }}</span>
@elseif ($key->quiet)
    <span class="badge bg-warning-lt" data-testid="keyState">Gone quiet</span>
@else
    <span class="badge bg-success-lt" data-testid="keyState">Works</span>
@endif
