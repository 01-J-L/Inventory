<?php
/** @var array<string, mixed> $user @var string $kind @var string $secret @var string $intro @var int|null $hours */
?>
<div class="card form-medium">
    <div class="card-body">
        <p class="mb-4 text-sm text-slate-600"><?= e($intro) ?></p>
        <label class="form-label" for="one-time-secret"><?= $kind === 'link' ? 'One-time reset link' : 'One-time password for ' . e($user['username']) ?></label>
        <div class="mb-3 flex gap-2">
            <input class="form-input font-mono" id="one-time-secret" type="text" value="<?= e($secret) ?>" readonly autocomplete="off" spellcheck="false">
            <button class="btn btn-secondary shrink-0" type="button" data-copy="#one-time-secret">Copy</button>
        </div>
        <ul class="mb-4 list-inside list-disc text-xs text-slate-500">
            <li>This is shown <strong>only now</strong>. It is not stored anywhere readable; leaving this page loses it.</li>
            <?php if ($kind === 'link'): ?>
                <li>The link works once and expires in <?= e((string) ($hours ?? 24)) ?> hours. Issuing another link cancels this one.</li>
            <?php else: ?>
                <li>They must choose a new password right after signing in with it.</li>
            <?php endif; ?>
            <li>Hand it over in person or through a private message, not a group chat.</li>
        </ul>
        <a class="btn btn-primary" href="<?= e(route('users.show', ['id' => $user['id']])) ?>">Done</a>
    </div>
</div>
