<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\DistributorService;
use App\Services\SaleService;

/**
 * Distributors.
 *   view (and profit, with distributor_profit.view): Finance, Owner, Admin
 *   register / edit / deactivate: distributors.manage (Owner, Admin)
 *   receive payments: sales.create · reverse payments on account: sales.void
 * Warehouse Staff have no access at all.
 */
final class DistributorController extends Controller
{
    private function tz(): string
    {
        return (string) Config::get('app.timezone', 'Asia/Manila');
    }

    private function service(): DistributorService
    {
        return new DistributorService(Database::instance(), timezone: $this->tz());
    }

    private function sales(): SaleService
    {
        return new SaleService(Database::instance(), timezone: $this->tz());
    }

    public function index(Request $request): Response
    {
        $filters = $this->filters($request, ['q', 'type', 'status', 'from', 'to']);
        return $this->view('distributors/index', [
            'title' => 'Distributors',
            'data' => $this->service()->overview($filters),
            'query' => $filters,
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->view('distributors/form', ['title' => 'Register a distributor', 'distributor' => ['distributor_type' => 'distributor', 'credit_allowed' => 1]]);
    }

    public function store(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $id = $this->service()->create($request->all(), $this->actorId());
            $this->flash('success', 'Distributor registered.');
            return $this->redirectTo('distributors.show', ['id' => $id]);
        }, 'distributors.create');
    }

    public function show(Request $request): Response
    {
        $id = (int) $request->param('id');
        $service = $this->service();
        $d = $service->find($id) ?? $this->abort(404, 'Distributor not found.');
        $filters = $this->filters($request, ['from', 'to']);
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $profit = hasPermission('distributor_profit.view');
        return $this->view('distributors/show', [
            'title' => $d['name'],
            'distributor' => $d,
            'query' => $filters,
            'summary' => $service->summary($id, $from, $to),
            'products' => $profit ? $service->products($id, $from, $to) : [],
            'ledger' => $service->ledger($id, $from, $to),
            'accounts' => hasPermission('sales.create') ? $this->sales()->accountOptions() : [],
            'methods' => SaleService::allowedMethods(),
            'showProfit' => $profit,
            'printMode' => $request->query('print') === '1',
        ]);
    }

    public function edit(Request $request): Response
    {
        $d = $this->service()->find((int) $request->param('id')) ?? $this->abort(404, 'Distributor not found.');
        return $this->view('distributors/form', ['title' => 'Edit ' . $d['name'], 'distributor' => $d]);
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $changed = $this->service()->update($id, $request->all(), $this->actorId());
            $this->flash($changed === [] ? 'info' : 'success', $changed === [] ? 'No changes to save.' : 'Distributor saved.');
            return $this->redirectTo('distributors.show', ['id' => $id]);
        }, 'distributors.edit', ['id' => $id]);
    }

    public function status(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $status = (string) $request->input('status');
            $this->service()->setStatus($id, $status, $this->actorId());
            $this->flash('success', $status === 'active' ? 'Distributor activated.' : 'Distributor deactivated. They can no longer be chosen at the POS; history and balance are kept.');
            return $this->redirectTo('distributors.show', ['id' => $id]);
        }, 'distributors.show', ['id' => $id]);
    }

    public function receivePayment(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $r = $this->service()->receivePayment($id, $request->all(), $this->actorId(), $this->sales());
            $parts = array_map(static fn ($a) => $a['order'] . ' ' . peso($a['amount']), $r['applied']);
            $msg = 'Payment recorded.' . ($parts !== [] ? ' Applied to ' . implode(', ', $parts) . '.' : '')
                . ((float) $r['on_account'] > 0 ? ' ' . peso($r['on_account']) . ' kept on account as credit.' : '');
            $this->flash('success', $msg);
            return $this->redirectTo('distributors.show', ['id' => $id]);
        }, 'distributors.show', ['id' => $id]);
    }

    public function reversePayment(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->service()->reverseAccountPayment($id, (int) $request->param('payment'), (string) $request->input('reversal_reason', ''), $this->actorId());
            $this->flash('success', 'Payment on account reversed.');
            return $this->redirectTo('distributors.show', ['id' => $id]);
        }, 'distributors.show', ['id' => $id]);
    }
}
