<?php
/**
 * One-time message as a toast (bottom-right). Errors stay until closed;
 * other messages hide after 6 seconds (app.js).
 */
$message = \App\Core\Session::getFlash('message');
$types = ['success' => 'Done', 'info' => 'Note', 'warning' => 'Please note', 'danger' => 'Problem'];
$icons = ['success' => 'check', 'info' => 'clock', 'warning' => 'alert', 'danger' => 'alert'];
?>
<?php if (is_array($message) && isset($message['text'])):
    $type = array_key_exists($message['type'] ?? '', $types) ? $message['type'] : 'info'; ?>
<div class="app-toasts" aria-live="<?= $type === 'danger' ? 'assertive' : 'polite' ?>" aria-atomic="true">
    <div class="app-toast app-toast-<?= e($type) ?>" role="<?= $type === 'danger' ? 'alert' : 'status' ?>"
         data-toast data-toast-autohide="<?= $type === 'danger' ? 'false' : 'true' ?>">
        <span class="mt-0.5 text-brand-700<?= $type === 'danger' ? ' !text-red-600' : '' ?><?= $type === 'warning' ? ' !text-amber-600' : '' ?>"><?= icon($icons[$type] ?? 'clock') ?></span>
        <div class="min-w-0 flex-1">
            <p class="text-sm font-semibold text-slate-900"><?= e($types[$type]) ?></p>
            <p class="mt-0.5 text-sm text-slate-600"><?= e($message['text']) ?></p>
        </div>
        <button type="button" class="btn-icon -mr-2 -mt-2" data-toast-close aria-label="Close"><?= icon('x') ?></button>
    </div>
</div>
<?php endif; ?>
