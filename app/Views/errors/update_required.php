<?php
/**
 * Shown while the database is older than the code (pending migrations), or
 * when a query hits a missing table or column.
 *
 * @var string $message
 * @var list<string> $pending
 * @var string|null $reference
 * @var string|null $detail   only with APP_DEBUG=true
 * @var bool $canUpdate       Admin (settings.manage)
 * @var array<string, string>|null $flash
 */
$php = PHP_OS_FAMILY === 'Windows' ? 'C:\\wamp64\\bin\\php\\php8.x.x\\php.exe' : 'php';
?>
<div class="card">
    <div class="card-body p-6 sm:p-8">
        <p class="error-code mb-2">503</p>
        <h1 class="text-xl font-bold text-slate-900">Database update required</h1>
        <p class="mt-2 text-sm text-slate-600"><?= e($message) ?> Nothing was changed and no data was lost.</p>
        <?php if (is_array($flash) && isset($flash['text'])): ?>
            <div class="alert alert-<?= e(($flash['type'] ?? '') === 'danger' ? 'danger' : 'info') ?> mt-4"><div><?= e($flash['text']) ?></div></div>
        <?php endif; ?>
        <?php if ($pending !== []): ?>
            <p class="mt-4 text-sm font-semibold text-slate-700">Waiting to be applied:</p>
            <ul class="mt-1 list-disc pl-5 text-sm text-slate-600"><?php foreach ($pending as $m): ?><li><code><?= e($m) ?></code></li><?php endforeach; ?></ul>
        <?php endif; ?>

        <?php if ($canUpdate): ?>
            <div class="mt-6 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                <p class="mb-2"><strong>Before updating, back up the database</strong> (phpMyAdmin → Export, or mysqldump). The update only adds tables, columns and triggers;
                    it never deletes records, and it is safe to run again if it is interrupted.</p>
                <form method="post" action="<?= e(route('system.database_update')) ?>" class="mt-3"
                      data-confirm="Apply the database update now? Make sure you have a backup." data-confirm-button="Apply update" data-confirm-variant="primary">
                    <?= csrf_field() ?>
                    <label class="mb-3 flex items-start gap-2"><input type="checkbox" class="form-check mt-1" name="backup_confirmed" value="1" required>
                        <span>I have a current backup of the database.</span></label>
                    <button type="submit" class="btn btn-primary">Apply database update</button>
                </form>
                <p class="mt-3 mb-0">Or from the command line, in the project folder: <code><?= e($php) ?> bin\migrate.php</code>, then <code>bin\verify-schema.php</code>.</p>
            </div>
        <?php else: ?>
            <p class="mt-4 text-sm text-slate-600">Please ask your Administrator to apply the database update. You can keep using the system as soon as it is done.</p>
        <?php endif; ?>
        <?php if ($reference): ?><p class="mt-4 text-xs text-slate-500">Reference: <?= e($reference) ?></p><?php endif; ?>
        <div class="mt-4 flex flex-wrap gap-2">
            <a class="btn btn-secondary" href="<?= e(url('/')) ?>">Try again</a>
            <?php if (route_exists('health')): ?><a class="btn btn-secondary" href="<?= e(route('health')) ?>">System check</a><?php endif; ?>
        </div>
        <?php if (!empty($detail)): ?>
            <details class="mt-6"><summary class="cursor-pointer text-sm font-semibold text-slate-700">Debug details (shown because APP_DEBUG=true)</summary>
                <pre class="debug-pre mt-2 rounded-lg bg-slate-100 p-3"><?= e($detail) ?></pre></details>
        <?php endif; ?>
    </div>
</div>
