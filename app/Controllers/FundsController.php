<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\FinanceService;
use App\Services\SaleService;
use App\Services\SupplierService;

/**
 * Funds: accounts, balances, the money ledger and manual entries.
 * View: finance.view · record / reverse: finance.manage (Finance, Owner, Admin).
 * Warehouse Staff have no access.
 */
final class FundsController extends Controller
{
    private function finance(): FinanceService
    {
        return new FinanceService(Database::instance(), timezone: (string) Config::get('app.timezone', 'Asia/Manila'));
    }

    public function index(Request $request): Response
    {
        $f = $this->finance();
        return $this->view('funds/index', [
            'title' => 'Funds',
            'accounts' => $f->accounts(),
            'monitor' => $f->monitor(30),
            'recent' => $f->ledger([], 1, 10)['data'],
            'useCharts' => true,
        ]);
    }

    public function transactions(Request $request): Response
    {
        $filters = $this->filters($request, ['account', 'type', 'direction', 'from', 'to', 'q']);
        $f = $this->finance();
        return $this->view('funds/transactions', [
            'title' => 'Financial transaction history',
            'pager' => $f->ledger($filters, $this->page($request)),
            'query' => $filters,
            'accounts' => $f->accounts(),
        ]);
    }

    public function entryForm(Request $request): Response
    {
        return $this->view('funds/entry', ['title' => 'Record income or an adjustment', 'accounts' => $this->finance()->accounts(true), 'today' => $this->finance()->today()]);
    }

    public function storeEntry(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $this->finance()->recordEntry($request->all(), $this->actorId());
            $this->flash('success', 'Entry recorded.');
            return $this->redirectTo('funds.transactions', []);
        }, 'funds.entry');
    }

    public function transferForm(Request $request): Response
    {
        return $this->view('funds/transfer', ['title' => 'Transfer between accounts', 'accounts' => $this->finance()->accounts(true), 'today' => $this->finance()->today()]);
    }

    public function storeTransfer(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $this->finance()->transfer($request->all(), $this->actorId());
            $this->flash('success', 'Transfer recorded.');
            return $this->redirectTo('funds.index');
        }, 'funds.transfer');
    }

    public function depositForm(Request $request): Response
    {
        return $this->view('funds/deposit', [
            'title' => 'Supplier deposits',
            'accounts' => $this->finance()->accounts(true),
            'suppliers' => (new SupplierService(Database::instance()))->options(),
            'deposits' => $this->finance()->supplierDeposits(30),
            'methods' => SaleService::METHODS,
            'today' => $this->finance()->today(),
        ]);
    }

    public function storeDeposit(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $this->finance()->supplierDeposit($request->all(), $this->actorId());
            $this->flash('success', 'Supplier deposit recorded.');
            return $this->redirectTo('funds.deposit');
        }, 'funds.deposit');
    }

    public function reverseDeposit(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $this->finance()->reverseSupplierDeposit((int) $request->param('id'), (string) $request->input('reversal_reason', ''), $this->actorId());
            $this->flash('success', 'Supplier deposit reversed. The amount is back in the account.');
            return $this->redirectTo('funds.deposit');
        }, 'funds.deposit');
    }

    public function reverse(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $this->finance()->reverse((int) $request->param('id'), (string) $request->input('reversal_reason', ''), $this->actorId());
            $this->flash('success', 'Transaction reversed.');
            return Response::redirect($request->back(route('funds.transactions')));
        }, 'funds.transactions');
    }

    // ------------------------------------------------------------ accounts

    public function accounts(Request $request): Response
    {
        return $this->view('funds/accounts', ['title' => 'Financial accounts', 'accounts' => $this->finance()->accounts(), 'today' => $this->finance()->today()]);
    }

    public function storeAccount(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $this->finance()->createAccount($request->all(), $this->actorId());
            $this->flash('success', 'Account added. Record its opening balance next.');
            return $this->redirectTo('funds.accounts');
        }, 'funds.accounts');
    }

    public function editAccount(Request $request): Response
    {
        $id = (int) $request->param('id');
        $account = Database::instance()->fetch('SELECT * FROM financial_accounts WHERE id = ?', [$id]) ?? $this->abort(404, 'Account not found.');
        return $this->view('funds/account_edit', ['title' => 'Edit ' . $account['name'], 'account' => $account]);
    }

    public function updateAccount(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->finance()->updateAccount($id, $request->all(), $this->actorId());
            $this->flash('success', 'Account saved.');
            return $this->redirectTo('funds.accounts');
        }, 'funds.accounts.edit', ['id' => $id]);
    }

    public function accountStatus(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $active = $request->input('active') === '1';
            $this->finance()->setAccountActive((int) $request->param('id'), $active, $this->actorId());
            $this->flash('success', $active ? 'Account activated.' : 'Account deactivated.');
            return $this->redirectTo('funds.accounts');
        }, 'funds.accounts');
    }

    public function openingBalance(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $this->finance()->recordOpeningBalance((int) $request->param('id'), $request->all(), $this->actorId());
            $this->flash('success', 'Opening balance recorded.');
            return $this->redirectTo('funds.accounts');
        }, 'funds.accounts');
    }
}
