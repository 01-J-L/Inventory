<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Controller;
use App\Middleware\PermissionMiddleware;
use App\Services\FinanceService;
use App\Services\ImportService;
use App\Support\Spreadsheet\SpreadsheetReader;

/**
 * Excel import (Phase 13). Every route needs import.run; each kind of import
 * also needs its own permission (see ImportService::types()).
 */
final class ImportController extends Controller
{
    private function imports(): ImportService
    {
        return new ImportService(Database::instance());
    }

    /** @return array<string, array<string, mixed>> */
    private function allowed(): array
    {
        return ImportService::allowedTypes(Auth::permissions());
    }

    /** @return array<string, mixed> the batch, if this user may work with its type */
    private function batchOr404(Request $request): array
    {
        $batch = $this->imports()->find((int) $request->param('id')) ?? $this->abort(404, 'Import not found.');
        if (!isset($this->allowed()[$batch['entity']])) {
            PermissionMiddleware::recordDenial([ImportService::types()[$batch['entity']]['permission'] ?? 'import.run']);
            $this->abort(403, 'You do not have access to this import.');
        }
        return $batch;
    }

    public function index(Request $request): Response
    {
        $filters = $this->filters($request, ['type', 'status']);
        $allowed = $this->allowed();
        return $this->view('imports/index', [
            'title' => 'Excel import',
            'types' => $allowed,
            'pager' => $this->imports()->history(array_keys($allowed), $filters, $this->page($request)),
            'query' => $filters,
            'engine' => SpreadsheetReader::engine(),
        ]);
    }

    public function create(Request $request): Response
    {
        $allowed = $this->allowed();
        if ($allowed === []) {
            $this->abort(403, 'Your role cannot import anything.');
        }
        $type = (string) $request->query('type', '');
        return $this->view('imports/create', ['title' => 'New import', 'types' => $allowed, 'selected' => isset($allowed[$type]) ? $type : array_key_first($allowed)]);
    }

    public function store(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $id = $this->imports()->upload((string) $request->input('type'), $request->file('file'), $this->actorId(), Auth::permissions());
            return $this->redirectTo('imports.map', ['id' => $id]);
        }, 'imports.create');
    }

    public function show(Request $request): Response
    {
        $batch = $this->batchOr404($request);
        if (in_array($batch['status'], ['uploaded'], true)) {
            return $this->redirectTo('imports.map', ['id' => $batch['id']]);
        }
        if ($batch['status'] === 'previewed') {
            return $this->redirectTo('imports.preview', ['id' => $batch['id']]);
        }
        $result = (string) $request->query('result', '');
        return $this->view('imports/show', [
            'title' => 'Import #' . $batch['id'],
            'batch' => $batch,
            'type' => ImportService::types()[$batch['entity']],
            'results' => $this->imports()->results((int) $batch['id'], $result, $this->page($request)),
            'result' => $result,
        ]);
    }

    public function map(Request $request): Response
    {
        $batch = $this->batchOr404($request);
        if (!in_array($batch['status'], ['uploaded', 'previewed'], true)) {
            return $this->redirectTo('imports.show', ['id' => $batch['id']]);
        }
        $sheet = $request->query('sheet');
        $header = $request->query('header_row');
        return $this->attempt($request, function () use ($batch, $sheet, $header): Response {
            $layout = $this->imports()->layout($batch, is_string($sheet) ? $sheet : null, is_string($header) && ctype_digit($header) ? (int) $header : null);
            return $this->view('imports/map', [
                'title' => 'Import #' . $batch['id'] . ': choose the columns',
                'batch' => $batch,
                'type' => ImportService::types()[$batch['entity']],
                'layout' => $layout,
                'accounts' => $batch['entity'] === 'expenses' ? (new FinanceService(Database::instance()))->accounts(true) : [],
            ]);
        }, 'imports.index');
    }

    public function saveMap(Request $request): Response
    {
        $batch = $this->batchOr404($request);
        return $this->attempt($request, function () use ($request, $batch): Response {
            $this->imports()->saveMapping((int) $batch['id'], $request->all(), $this->actorId(), Auth::permissions());
            return $this->redirectTo('imports.preview', ['id' => $batch['id']]);
        }, 'imports.map', ['id' => $batch['id']]);
    }

    public function preview(Request $request): Response
    {
        $batch = $this->batchOr404($request);
        if ($batch['status'] !== 'previewed') {
            return $this->redirectTo('imports.show', ['id' => $batch['id']]);
        }
        return $this->attempt($request, function () use ($batch, $request): Response {
            $analysis = $this->imports()->analyse($batch);
            $show = (string) $request->query('show', '');
            $rows = $show !== '' ? array_values(array_filter($analysis['rows'], static fn ($r) => $r['status'] === $show)) : $analysis['rows'];
            return $this->view('imports/preview', [
                'title' => 'Import #' . $batch['id'] . ': check before importing',
                'batch' => $batch,
                'type' => ImportService::types()[$batch['entity']],
                'analysis' => $analysis,
                'rows' => array_slice($rows, 0, 300),
                'shown' => count($rows),
                'show' => $show,
                'sameFile' => $this->imports()->sameFileImports($batch),
            ]);
        }, 'imports.map', ['id' => $batch['id']]);
    }

    public function confirm(Request $request): Response
    {
        $batch = $this->batchOr404($request);
        return $this->attempt($request, function () use ($request, $batch): Response {
            if (!in_array($request->input('confirmed'), ['1', 'on'], true)) {
                throw new \DomainException('Tick the box to confirm you checked the preview.');
            }
            $c = $this->imports()->commit((int) $batch['id'], $this->actorId(), Auth::permissions());
            $this->flash($c['errors'] > 0 ? 'warning' : 'success', sprintf('Import finished: %d added, %d updated, %d skipped, %d with errors.', $c['inserted'], $c['updated'], $c['skipped'], $c['errors']));
            return $this->redirectTo('imports.show', ['id' => $batch['id']]);
        }, 'imports.preview', ['id' => $batch['id']]);
    }

    public function cancel(Request $request): Response
    {
        $batch = $this->batchOr404($request);
        return $this->attempt($request, function () use ($batch): Response {
            $this->imports()->cancel((int) $batch['id'], $this->actorId(), Auth::permissions());
            $this->flash('success', 'Import cancelled. Nothing was imported.');
            return $this->redirectTo('imports.index');
        }, 'imports.index');
    }

    public function template(Request $request): Response
    {
        $type = (string) $request->param('type');
        if (!isset(ImportService::types()[$type])) {
            $this->abort(404, 'No such template.');
        }
        if (!isset($this->allowed()[$type])) {
            PermissionMiddleware::recordDenial([ImportService::types()[$type]['permission']]);
            $this->abort(403, 'You cannot import this kind of data.');
        }
        [$body, $mime, $name] = ImportService::template($type, (string) $request->param('format'));
        return (new Response($body, 200))
            ->header('Content-Type', $mime)
            ->header('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('Cache-Control', 'no-store');
    }
}
