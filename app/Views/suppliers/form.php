<?php
/** @var array<string, mixed> $supplier */
use App\Core\View;

$editing = isset($supplier['id']);
$v = static fn (string $k): string => (string) ($supplier[$k] ?? '');
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Suppliers', 'fallbackRoute' => 'suppliers.index']) ?></div>
<div class="card form-medium">
    <div class="card-body">
        <form method="post" action="<?= e($editing ? route('suppliers.update', ['id' => $supplier['id']]) : route('suppliers.store')) ?>" novalidate>
            <?= csrf_field() ?>
            <?php if ($editing): ?><input type="hidden" name="_method" value="PUT"><?php endif; ?>
            <?= View::component('form_field', ['name' => 'name', 'label' => 'Supplier name', 'value' => $v('name'), 'required' => true, 'attrs' => ['maxlength' => 150]]) ?>
            <div class="grid gap-x-4 md:grid-cols-2">
                <div><?= View::component('form_field', ['name' => 'contact_person', 'label' => 'Contact person', 'value' => $v('contact_person'), 'attrs' => ['maxlength' => 120]]) ?></div>
                <div><?= View::component('form_field', ['name' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'value' => $v('phone'), 'attrs' => ['maxlength' => 40, 'placeholder' => '09XX XXX XXXX']]) ?></div>
            </div>
            <?= View::component('form_field', ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'value' => $v('email'), 'attrs' => ['maxlength' => 190]]) ?>
            <?= View::component('form_field', ['name' => 'address', 'label' => 'Address', 'type' => 'textarea', 'value' => $v('address'), 'attrs' => ['rows' => 2, 'maxlength' => 255]]) ?>
            <?= View::component('form_field', ['name' => 'notes', 'label' => 'Notes', 'type' => 'textarea', 'value' => $v('notes'), 'help' => 'Payment terms, delivery days, anything useful.', 'attrs' => ['rows' => 2, 'maxlength' => 2000]]) ?>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary"><?= $editing ? 'Save changes' : 'Add supplier' ?></button>
                <a class="btn btn-secondary" href="<?= e($editing ? route('suppliers.show', ['id' => $supplier['id']]) : route('suppliers.index')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
