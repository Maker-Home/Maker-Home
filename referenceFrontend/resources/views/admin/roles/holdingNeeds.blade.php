{{--
    Under one holding of a role: each certification its role needs that the holder lacks now, and the day the
    role stops where one is due for renewal (PRM-7), every word from the server's answer.
--}}
@use('App\Support\Admin\Roles\RoleGrantNeeds')
@foreach (RoleGrantNeeds::outOfDate($holding) as $line)
    <div class="small text-danger" data-testid="trainingOutOfDate">{{ $line }}</div>
@endforeach
@php($stops = RoleGrantNeeds::stops($holding))
@if ($stops !== null)
    <div class="small text-warning" data-testid="roleStopsOn">{{ $stops }}</div>
@endif
