<?php
/**
 * One shared confirmation dialog. Any form with data-confirm="Question?" asks
 * here before it is submitted (app.js). Optional: data-confirm-title,
 * data-confirm-button, data-confirm-variant (danger, primary ...).
 */
?>
<div class="app-modal" id="confirmModal" role="dialog" aria-modal="true" aria-labelledby="confirmModalTitle" aria-hidden="true" hidden>
    <div class="app-modal-backdrop" data-confirm-cancel></div>
    <div class="app-modal-panel">
        <h2 class="text-lg font-bold text-slate-900" id="confirmModalTitle">Please confirm</h2>
        <p class="mt-2 text-sm text-slate-600" id="confirmModalBody"></p>
        <div class="mt-5 flex flex-wrap justify-end gap-2">
            <button type="button" class="btn btn-secondary" data-confirm-cancel>Cancel</button>
            <button type="button" class="btn btn-danger" id="confirmModalOk">Confirm</button>
        </div>
    </div>
</div>
