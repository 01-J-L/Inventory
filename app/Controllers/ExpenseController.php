<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Exceptions\ValidationException;
use App\Services\ExpenseService;
use App\Services\FinanceService;
use App\Services\SaleService;

/** Expenses, supporting documents, categories and summaries. View: finance.view · record / reverse: finance.manage. */
final class ExpenseController extends Controller
{
    private function expenses(): ExpenseService
    {
        return new ExpenseService(Database::instance(), timezone: (string) Config::get('app.timezone', 'Asia/Manila'));
    }

    public function index(Request $request): Response
    {
        $filters = $this->filters($request, ['q', 'category', 'account', 'method', 'status', 'from', 'to']);
        return $this->view('expenses/index', [
            'title' => 'Expenses',
            'pager' => $this->expenses()->search($filters, $this->page($request)),
            'query' => $filters,
            'categories' => $this->expenses()->categories(),
            'accounts' => (new FinanceService(Database::instance()))->accounts(),
        ]);
    }

    public function create(Request $request): Response
    {
        $key = old('form_key', '');
        return $this->view('expenses/create', [
            'title' => 'Record an expense',
            'categories' => $this->expenses()->categories(true),
            'accounts' => (new FinanceService(Database::instance()))->accounts(true),
            'methods' => SaleService::METHODS,
            'today' => $this->expenses()->today(),
            'formKey' => is_string($key) && preg_match('/^[0-9a-f]{64}$/', $key) ? $key : ExpenseService::newFormKey(),
        ]);
    }

    public function store(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $key = trim((string) $request->input('form_key', ''));
            if (!preg_match('/^[0-9a-f]{64}$/', $key)) {
                throw new ValidationException(['form_key' => ['This form expired. Reload the page and try again.']], $request->all());
            }
            $map = Session::get('expense_form_keys', []);
            $map = is_array($map) ? $map : [];
            if (isset($map[$key])) {
                $this->flash('info', 'This expense was already saved (the form was sent twice). The account was deducted only once.');
                return $this->redirectTo('expenses.show', ['id' => (int) $map[$key]]);
            }
            $id = $this->expenses()->create($request->all(), $request->file('attachment'), $this->actorId());
            $map[$key] = $id;
            Session::set('expense_form_keys', $map);
            $this->flash('success', 'Expense recorded and deducted from the account.');
            return $this->redirectTo('expenses.show', ['id' => $id]);
        }, 'expenses.create');
    }

    public function edit(Request $request): Response
    {
        $id = (int) $request->param('id');
        $e = $this->expenses()->find($id) ?? $this->abort(404, 'Expense not found.');
        return $this->view('expenses/edit', ['title' => 'Edit expense #' . $e['id'], 'expense' => $e]);
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->param('id');
        $this->expenses()->find($id) ?? $this->abort(404, 'Expense not found.');
        return $this->attempt($request, function () use ($request, $id): Response {
            $changed = $this->expenses()->updateDetails($id, $request->all(), $this->actorId());
            $this->flash('success', $changed === [] ? 'No changes to save.' : 'Expense details updated.');
            return $this->redirectTo('expenses.show', ['id' => $id]);
        }, 'expenses.edit', ['id' => $id]);
    }

    public function show(Request $request): Response
    {
        $e = $this->expenses()->find((int) $request->param('id')) ?? $this->abort(404, 'Expense not found.');
        return $this->view('expenses/show', ['title' => 'Expense #' . $e['id'], 'expense' => $e, 'hasFile' => $this->expenses()->documentPath($e) !== null]);
    }

    public function document(Request $request): Response
    {
        $service = $this->expenses();
        $e = $service->find((int) $request->param('id')) ?? $this->abort(404, 'Expense not found.');
        $path = $service->documentPath($e) ?? $this->abort(404, 'This expense has no supporting document.');
        $inline = in_array($e['attachment_mime'], ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'], true) && $request->query('download') !== '1';
        return Response::file($path, (string) $e['attachment_mime'], (string) ($e['attachment_name'] ?? 'document'), $inline);
    }

    public function attach(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->expenses()->attachDocument($id, $request->file('attachment'), $this->actorId());
            $this->flash('success', 'Supporting document attached.');
            return $this->redirectTo('expenses.show', ['id' => $id]);
        }, 'expenses.show', ['id' => $id]);
    }

    public function reverse(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->expenses()->reverse($id, (string) $request->input('reversal_reason', ''), $this->actorId());
            $this->flash('success', 'Expense reversed. The amount was returned to the account.');
            return $this->redirectTo('expenses.show', ['id' => $id]);
        }, 'expenses.show', ['id' => $id]);
    }

    public function summary(Request $request): Response
    {
        $filters = $this->filters($request, ['from', 'to']);
        $today = $this->expenses()->today();
        $from = $filters['from'] ?? substr($today, 0, 8) . '01';
        $to = $filters['to'] ?? $today;
        return $this->view('expenses/summary', [
            'title' => 'Expense summary',
            'summary' => $this->expenses()->summary($from, $to, 6),
            'from' => $from,
            'to' => $to,
            'query' => ['from' => $from, 'to' => $to],
            'useCharts' => true,
        ]);
    }

    public function categories(Request $request): Response
    {
        return $this->view('expenses/categories', ['title' => 'Expense categories', 'categories' => $this->expenses()->categories()]);
    }

    public function storeCategory(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $this->expenses()->createCategory((string) $request->input('name', ''), $this->actorId());
            $this->flash('success', 'Category added.');
            return $this->redirectTo('expenses.categories');
        }, 'expenses.categories');
    }

    public function renameCategory(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $this->expenses()->renameCategory((int) $request->param('id'), (string) $request->input('name', ''), $this->actorId());
            $this->flash('success', 'Category renamed.');
            return $this->redirectTo('expenses.categories');
        }, 'expenses.categories');
    }

    public function categoryStatus(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $active = $request->input('active') === '1';
            $this->expenses()->setCategoryActive((int) $request->param('id'), $active, $this->actorId());
            $this->flash('success', $active ? 'Category activated.' : 'Category deactivated. Past expenses keep it.');
            return $this->redirectTo('expenses.categories');
        }, 'expenses.categories');
    }
}
