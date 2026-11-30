<?php
/** @var array<string, mixed> $account */
use App\Core\View;
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Accounts', 'fallbackRoute' => 'funds.accounts']) ?></div>
<div class="card form-narrow">
    <div class="card-body">
        <form method="post" action="<?= e(route('funds.accounts.update', ['id' => $account['id']])) ?>" novalidate>
            <?= csrf_field() ?><input type="hidden" name="_method" value="PUT">
            <?= View::component('form_field', ['name' => 'name', 'label' => 'Name', 'required' => true, 'value' => $account['name'], 'attrs' => ['maxlength' => 80]]) ?>
            <?= View::component('form_select', ['name' => 'account_type', 'label' => 'Type', 'required' => true, 'options' => ['cash' => 'Cash', 'bank' => 'Bank', 'ewallet' => 'E-wallet'], 'value' => $account['account_type']]) ?>
            <?= View::component('form_field', ['name' => 'account_last4', 'label' => 'Last 4 digits (optional)', 'value' => (string) ($account['account_last4'] ?? ''), 'attrs' => ['maxlength' => 4, 'inputmode' => 'numeric']]) ?>
            <div class="flex gap-2">
                <button type="submit" class="btn btn-primary">Save</button>
                <a class="btn btn-secondary" href="<?= e(route('funds.accounts')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
