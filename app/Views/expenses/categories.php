<?php
/**
 * @var list<array<string, mixed>> $categories
 */
use App\Core\View;

$manage = hasPermission('finance.manage');
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Expenses', 'fallbackRoute' => 'expenses.index']) ?></div>
<div class="grid gap-4 xl:grid-cols-12">
    <div class="xl:col-span-8">
        <div class="card">
            <?= View::component('data_table', [
                'caption' => 'Expense categories',
                'empty' => 'No categories yet. Add the ones the business uses (Q9: the workbook does not list them).',
                'columns' => array_values(array_filter([
                    ['key' => 'name', 'label' => 'Category', 'render' => static fn ($c) => $manage
                        ? '<form method="post" class="flex gap-1" action="' . e(route('expenses.categories.rename', ['id' => $c['id']])) . '">' . csrf_field()
                            . '<label class="sr-only" for="cat-' . (int) $c['id'] . '">Name</label><input class="form-input text-sm" id="cat-' . (int) $c['id'] . '" name="name" value="' . e($c['name']) . '" maxlength="80" required>'
                            . '<button class="btn btn-sm btn-primary" type="submit">Rename</button></form>'
                        : '<span class="font-semibold">' . e($c['name']) . '</span>'],
                    ['key' => 'expense_count', 'label' => 'Expenses', 'align' => 'end', 'render' => static fn ($c) => '<a href="' . e(route('expenses.index', ['category' => $c['id']])) . '">' . (int) $c['expense_count'] . '</a>'],
                    ['key' => 'total', 'label' => 'Total posted', 'align' => 'end', 'render' => static fn ($c) => e(peso($c['total']))],
                    ['key' => 'is_active', 'label' => 'Status', 'render' => static fn ($c) => (int) $c['is_active'] ? '<span class="badge badge-soft-success">Active</span>' : '<span class="badge badge-soft-neutral">Inactive</span>'],
                    $manage ? ['key' => 'actions', 'label' => '', 'align' => 'end', 'render' => static fn ($c) => '<form method="post" class="m-0" action="' . e(route('expenses.categories.status', ['id' => $c['id']])) . '">' . csrf_field()
                        . '<input type="hidden" name="active" value="' . ((int) $c['is_active'] ? '0' : '1') . '"><button class="btn btn-sm ' . ((int) $c['is_active'] ? 'btn-danger' : 'btn-primary') . '" type="submit">' . ((int) $c['is_active'] ? 'Deactivate' : 'Activate') . '</button></form>'] : null,
                ])),
                'rows' => $categories,
            ]) ?>
        </div>
    </div>
    <?php if ($manage): ?>
    <div class="xl:col-span-4">
        <div class="card">
            <div class="card-header"><h2 class="section-title">Add a category</h2></div>
            <div class="card-body">
                <form method="post" action="<?= e(route('expenses.categories.store')) ?>" novalidate>
                    <?= csrf_field() ?>
                    <?= View::component('form_field', ['name' => 'name', 'label' => 'Name', 'required' => true, 'help' => 'e.g. Rent, Utilities, Delivery, Salaries, Supplies', 'attrs' => ['maxlength' => 80]]) ?>
                    <button type="submit" class="btn btn-primary">Add category</button>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
