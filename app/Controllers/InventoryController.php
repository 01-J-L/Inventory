<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\CategoryService;
use App\Services\InventoryService;

/**
 * Inventory summary and movement history: inventory.view (all four roles).
 * Stock adjustments and opening stock: inventory.adjust (Owner, Admin).
 * Peso valuation is shown only to roles that see finances (finance.view or reports.view).
 */
final class InventoryController extends Controller
{
    private function inventory(): InventoryService
    {
        return new InventoryService(Database::instance());
    }

    public function index(Request $request): Response
    {
        $filters = $this->filters($request, ['q', 'category', 'stock', 'status']);
        $perPage = $request->query('print') === '1' ? 100 : 25;
        return $this->view('inventory/index', [
            'title' => 'Inventory summary',
            'pager' => $this->inventory()->summary($filters, $this->page($request), $perPage),
            'query' => $filters,
            'categories' => (new CategoryService(Database::instance()))->all(true),
            'printMode' => $perPage === 100,
        ]);
    }

    public function movements(Request $request): Response
    {
        $filters = $this->filters($request, ['product', 'type', 'from', 'to', 'q']);
        return $this->view('inventory/movements', [
            'title' => 'Stock movements',
            'pager' => $this->inventory()->movements($filters, $this->page($request), 25, (string) Config::get('app.timezone')),
            'query' => $filters,
            'products' => $this->inventory()->adjustableProducts(),
        ]);
    }

    public function adjustForm(Request $request): Response
    {
        $selected = $request->query('product');
        return $this->view('inventory/adjust', [
            'title' => 'Adjust stock',
            'products' => $this->inventory()->adjustableProducts(),
            'selected' => is_string($selected) && ctype_digit($selected) ? (int) $selected : (int) old('product_id', 0),
            'recent' => array_values(array_filter(
                $this->inventory()->movements([], 1, 40)['data'],
                static fn ($m) => in_array($m['movement_type'], ['opening', 'adjustment_in', 'adjustment_out'], true)
            )),
        ]);
    }

    public function adjust(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $this->inventory()->adjust($request->all(), $this->actorId());
            $this->flash('success', 'Stock adjusted and recorded in the movement history.');
            return Response::redirect(route('inventory.adjust', ['product' => (int) $request->input('product_id')]));
        }, 'inventory.adjust');
    }
}
