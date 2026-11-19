{{--
    The Payments page's first filter, drawn at the top of the list of payments and of the payments to
    recover, as a strip of two tabs: every payment received, or the failed payments still being followed
    up, which opens the board's Open view. $at is `all` or `toRecover`. A tab whose list the person may
    not open is drawn disabled, with the kit's sentence.
--}}
@use('App\ApiClient\PermissionKey')
@use('App\Http\Controllers\Admin\Money\Recovery\RecoveryCaseList')
@use('App\Support\Kit\NoPermission')
@inject('person', 'App\Services\Admin\CurrentPerson')
<x-tabs label="Show" :tabs="['admin.payments.index' => 'All payments', 'admin.recoveryCases.index' => 'To recover']"
        :queries="['admin.recoveryCases.index' => RecoveryCaseList::openQuery()]"
        :current="$at === 'toRecover' ? 'admin.recoveryCases.index' : 'admin.payments.index'"
        :disabled="NoPermission::tabs(['admin.payments.index' => PermissionKey::MoneyPaymentList, 'admin.recoveryCases.index' => PermissionKey::MoneyRecoveryList], $person->holds(...))"
        class="mb-3" data-testid="paymentsFilter" />
