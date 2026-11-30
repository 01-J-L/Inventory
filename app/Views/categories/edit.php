<?php
/** @var array<string, mixed> $category */
use App\Core\View;
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Categories', 'fallbackRoute' => 'categories.index']) ?></div>
<div class="card form-narrow">
    <div class="card-body">
        <form method="post" action="<?= e(route('categories.update', ['id' => $category['id']])) ?>" novalidate>
            <?= csrf_field() ?><input type="hidden" name="_method" value="PUT">
            <?= View::component('form_field', ['name' => 'name', 'label' => 'Name', 'value' => $category['name'], 'required' => true, 'attrs' => ['maxlength' => 80]]) ?>
            <?= View::component('form_field', ['name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'value' => (string) ($category['description'] ?? ''), 'attrs' => ['rows' => 2, 'maxlength' => 255]]) ?>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary">Save</button>
                <a class="btn btn-secondary" href="<?= e(route('categories.index')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
