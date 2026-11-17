{{--
    The Payments page's first filter, drawn at the top of the list of payments and of the payments to
    recover: every payment received, or the failed payments still being followed up. $at is `all` or
    `toRecover`. The second is offered only to a person who may list them.
--}}
@use('App\ApiClient\PermissionKey')
@inject('person', 'App\Services\Admin\CurrentPerson')
@if ($at === 'toRecover' || $person->holds(PermissionKey::MoneyRecoveryList))
    <x-chips label="Show" :chips="[
        ['label' => 'All payments', 'href' => route('admin.payments.index'), 'current' => $at === 'all'],
        ['label' => 'To recover', 'href' => route('admin.recoveryCases.index'), 'current' => $at === 'toRecover'],
    ]" class="mb-3" data-testid="paymentsFilter" />
@endif
