<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\CategoryService;
use App\Services\InventoryService;
use App\Services\ProductService;
use App\Services\SupplierService;

/**
 * Products. Viewing needs items.view; registering and editing need
 * items.manage (Warehouse, Owner, Admin). Enforced on the routes.
 */
final class ProductController extends Controller
{
    private function products(): ProductService
    {
        return new ProductService(Database::instance());
    }

    /** @return array<string, mixed> select-list data for the form and filters */
    private function lists(): array
    {
        $db = Database::instance();
        return [
            'categories' => (new CategoryService($db))->all(true),
            'suppliers' => (new SupplierService($db))->options(),
        ];
    }

    public function index(Request $request): Response
    {
        $filters = $this->filters($request, ['q', 'category', 'supplier', 'status', 'stock']);
        return $this->view('products/index', [
            'title' => 'Products',
            'pager' => $this->products()->search($filters, $this->page($request)),
            'query' => $filters,
        ] + $this->lists());
    }

    public function create(Request $request): Response
    {
        return $this->view('products/form', [
            'title' => 'Register a product',
            'product' => ['status' => 'draft', 'reorder_level' => (string) \App\Services\SettingsService::int('inventory.default_reorder_level', 10)],
            'nextSku' => $this->products()->generateSku(),
        ] + $this->lists());
    }

    public function store(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $id = $this->products()->create($request->all(), $this->actorId());
            $this->flash('success', 'Product registered.');
            return $this->redirectTo('products.show', ['id' => $id]);
        }, 'products.create');
    }

    public function show(Request $request): Response
    {
        $id = (int) $request->param('id');
        $product = $this->products()->find($id) ?? $this->abort(404, 'Product not found.');
        return $this->view('products/show', [
            'title' => $product['name'],
            'product' => $product,
            'movements' => (new InventoryService(Database::instance()))->movements(['product' => (string) $id], 1, 10)['data'],
            'history' => $this->products()->history($id, 30),
            'prices' => $this->products()->priceHistory($id, 30),
        ]);
    }

    public function edit(Request $request): Response
    {
        $product = $this->products()->find((int) $request->param('id')) ?? $this->abort(404, 'Product not found.');
        return $this->view('products/form', [
            'title' => 'Edit ' . $product['name'],
            'product' => $product,
            'nextSku' => null,
        ] + $this->lists());
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $changed = $this->products()->update($id, $request->all(), $this->actorId());
            $this->flash($changed === [] ? 'info' : 'success', $changed === [] ? 'No changes to save.' : 'Product updated.');
            return $this->redirectTo('products.show', ['id' => $id]);
        }, 'products.edit', ['id' => $id]);
    }

    public function status(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $status = (string) $request->input('status');
            $this->products()->setStatus($id, $status, $this->actorId());
            $this->flash('success', match ($status) {
                'active' => 'Product is now active and can be sold.',
                'inactive' => 'Product deactivated. It is hidden from lists and cannot be sold or adjusted.',
                default => 'Product moved back to draft.',
            });
            return $this->redirectTo('products.show', ['id' => $id]);
        }, 'products.show', ['id' => $id]);
    }
}
