<?php
/** @var array<string, mixed> $pager @var array<string, string> $query */
use App\Core\View;
?>
<?php if (hasPermission('items.manage')): ?>
<div class="mb-4 flex justify-end"><a class="btn btn-primary" href="<?= e(route('suppliers.create')) ?>"><?= icon('plus') ?>Add supplier</a></div>
<?php endif; ?>
<?= View::component('filters', ['route' => 'suppliers.index', 'query' => $query, 'fields' => [
    ['name' => 'q', 'label' => 'Search name, contact, phone or email', 'type' => 'search'],
    ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['' => 'All', 'active' => 'Active', 'inactive' => 'Inactive']],
]]) ?>
<div class="card overflow-hidden">
    <?= View::component('data_table', [
        'caption' => 'Suppliers',
        'empty' => $query === [] ? 'No suppliers added yet.' : 'No suppliers match these filters.',
        'columns' => [
            ['key' => 'name', 'label' => 'Supplier', 'render' => static fn ($s) => '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('suppliers.show', ['id' => $s['id']])) . '">' . e($s['name']) . '</a>'],
            ['key' => 'contact_person', 'label' => 'Contact', 'render' => static fn ($s) => e($s['contact_person'] ?? '—')],
            ['key' => 'phone', 'label' => 'Phone', 'class' => 'whitespace-nowrap', 'render' => static fn ($s) => e($s['phone'] ?? '—')],
            ['key' => 'email', 'label' => 'Email', 'render' => static fn ($s) => e($s['email'] ?? '—')],
            ['key' => 'product_count', 'label' => 'Products', 'align' => 'end', 'render' => static fn ($s) => e(number_format((int) $s['product_count']))],
            ['key' => 'status', 'label' => 'Status', 'render' => static fn ($s) => $s['status'] === 'active' ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-neutral">Inactive</span>'],
        ],
        'rows' => $pager['data'],
    ]) ?>
    <div class="border-t border-slate-100 px-5 py-3"><?= View::component('pagination', ['pager' => $pager, 'route' => 'suppliers.index', 'query' => $query]) ?></div>
</div>
