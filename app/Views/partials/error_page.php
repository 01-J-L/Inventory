<?php
/**
 * Shared body for all error pages.
 *
 * @var int $status
 * @var string $title
 * @var string $message
 * @var string|null $detail  only set when APP_DEBUG=true
 * @var string|null $hint
 */
?>
<div class="card">
    <div class="card-body p-6 sm:p-8">
        <p class="error-code mb-2"><?= e($status) ?></p>
        <h1 class="text-xl font-bold text-slate-900"><?= e($title) ?></h1>
        <p class="mt-2 text-sm text-slate-600"><?= e($message) ?></p>
        <?php if (!empty($hint)): ?><p class="mt-2 text-sm text-slate-500"><?= e($hint) ?></p><?php endif; ?>
        <a class="btn btn-primary mt-4" href="<?= e(url('/')) ?>">Go to the dashboard</a>
        <?php if (!empty($detail)): ?>
            <details open class="mt-6">
                <summary class="cursor-pointer text-sm font-semibold text-slate-700">Debug details (shown because APP_DEBUG=true)</summary>
                <pre class="debug-pre mt-2 rounded-lg bg-slate-100 p-3"><?= e($detail) ?></pre>
            </details>
        <?php endif; ?>
    </div>
</div>
