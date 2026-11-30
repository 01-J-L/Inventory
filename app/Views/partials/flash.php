<?php
/** One-time message shown inline (used on sign-in pages). The app layout shows toasts instead. */
$message = \App\Core\Session::getFlash('message');
$types = ['success', 'info', 'warning', 'danger'];
if (is_array($message) && isset($message['text'])):
    $type = in_array($message['type'] ?? '', $types, true) ? $message['type'] : 'info';
?>
<div class="alert alert-<?= e($type) ?> mb-4" role="<?= $type === 'danger' ? 'alert' : 'status' ?>"><?= e($message['text']) ?></div>
<?php endif; ?>
