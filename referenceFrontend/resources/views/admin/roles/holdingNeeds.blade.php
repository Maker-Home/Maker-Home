{{--
    Under one holding of a role in the report of who has which role (admin.roles.holdings): each
    certification its role needs that the holder lacks now, and where one is due for renewal the day it
    stops (App\Support\Admin\Roles\GivenRoleNeeds), every word from the server's answer. Included with
    $holding.
--}}
@use('App\Support\Admin\Roles\GivenRoleNeeds')
@foreach (GivenRoleNeeds::outOfDate($holding) as $line)
    <div class="small text-danger" data-testid="trainingOutOfDate">{{ $line }}</div>
@endforeach
@php($stops = GivenRoleNeeds::stops($holding))
@if ($stops !== null)
    <div class="small text-warning" data-testid="roleStopsOn">{{ $stops }}</div>
@endif
