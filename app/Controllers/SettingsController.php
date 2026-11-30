<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Services\SettingsService;
use App\Support\SettingsCatalog;

/** System Settings (Phase 12). Admin edits; Owner reads; others have no access. */
final class SettingsController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->view('settings/index', [
            'title' => 'System settings',
            'catalog' => SettingsCatalog::all(),
            'stored' => SettingsService::stored(),
            'canManage' => hasPermission('settings.manage'),
        ]);
    }

    public function update(Request $request): Response
    {
        $group = (string) $request->param('group');
        return $this->attempt($request, function () use ($request, $group): Response {
            $changed = SettingsService::saveGroup($group, $request->all(), $this->actorId());
            $label = SettingsCatalog::GROUPS[$group][0];
            $this->flash('success', $changed === [] ? "{$label}: nothing changed." : "{$label} saved (" . count($changed) . ' ' . (count($changed) === 1 ? 'change' : 'changes') . ').');
            return Response::redirect(route('settings.index') . '#group-' . $group);
        }, 'settings.index');
    }
}
