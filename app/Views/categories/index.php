<?php
/** @var list<array<string, mixed>> $categories */
use App\Core\View;

$canManage = hasPermission('items.manage');
?>
<div class="grid gap-4 <?= $canManage ? 'xl:grid-cols-3' : '' ?>">
    <div class="<?= $canManage ? 'xl:col-span-2' : '' ?>">
        <div class="card overflow-hidden">
            <?= View::component('data_table', [
                'caption' => 'Product categories',
                'empty' => 'No categories yet.',
                'columns' => array_values(array_filter([
                    ['key' => 'name', 'label' => 'Category', 'render' => static fn ($c) => '<span class="font-semibold text-slate-900">' . e($c['name']) . '</span>'
                        . ($c['description'] ? '<div class="mt-0.5 text-xs text-slate-500">' . e($c['description']) . '</div>' : '')],
                    ['key' => 'product_count', 'label' => 'Products', 'align' => 'end', 'render' => static fn ($c) => '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('products.index', ['category' => $c['id']])) . '">' . e(number_format((int) $c['product_count'])) . '</a>'],
                    ['key' => 'is_active', 'label' => 'Status', 'render' => static fn ($c) => $c['is_active'] ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-neutral">Inactive</span>'],
                    $canManage ? ['key' => 'id', 'label' => 'Actions', 'align' => 'end', 'render' => static fn ($c) =>
                        '<div class="inline-flex flex-wrap justify-end gap-1"><a class="btn btn-secondary btn-sm" href="' . e(route('categories.edit', ['id' => $c['id']])) . '">Edit</a>'
                        . '<form method="post" class="m-0" action="' . e(route('categories.status', ['id' => $c['id']])) . '">' . csrf_field()
                        . '<input type="hidden" name="active" value="' . ($c['is_active'] ? '0' : '1') . '">'
                        . '<button class="btn btn-sm ' . ($c['is_active'] ? 'btn-danger' : 'btn-primary') . '" type="submit">' . ($c['is_active'] ? 'Deactivate' : 'Activate') . '</button></form></div>'] : null,
                ])),
                'rows' => $categories,
            ]) ?>
        </div>
    </div>
    <?php if ($canManage): ?>
    <div>
        <div class="card">
            <div class="card-header"><h2 class="section-title">Add a category</h2></div>
            <div class="card-body">
                <form method="post" action="<?= e(route('categories.store')) ?>" novalidate>
                    <?= csrf_field() ?>
                    <?= View::component('form_field', ['name' => 'name', 'label' => 'Name', 'required' => true, 'attrs' => ['maxlength' => 80]]) ?>
                    <?= View::component('form_field', ['name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'attrs' => ['rows' => 2, 'maxlength' => 255]]) ?>
                    <button type="submit" class="btn btn-primary">Add category</button>
                </form>
                <p class="mt-4 text-xs text-slate-500">Categories cannot be deleted, only deactivated, so past products and reports keep their grouping.</p>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
