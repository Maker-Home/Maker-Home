{{--
    Under a plan whose first term starts after a program, on the join list (public.join.plans) and the join plan
    page (public.join.plan) (MEM-24): when the first term starts, with the limit on its start as the
    organization's read gives it, and that the person is a member from the day they pay
    (App\Support\Admin\MembershipWords::planFirstTerm()). A plan that names no program draws nothing.
--}}
@inject('organizationTime', 'App\Services\Admin\OrganizationTime')
@php($firstTerm = \App\Support\Admin\MembershipWords::planFirstTerm($plan, $organizationTime->organization()?->firstTermStartsWithinDays))
@if ($firstTerm !== null)
    <p class="mb-1" data-testid="planFirstTerm">{{ $firstTerm }}</p>
@endif
