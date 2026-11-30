<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\CategoryService;

final class CategoryController extends Controller
{
    private function categories(): CategoryService
    {
        return new CategoryService(Database::instance());
    }

    public function index(Request $request): Response
    {
        return $this->view('categories/index', ['title' => 'Product categories', 'categories' => $this->categories()->all()]);
    }

    public function store(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $this->categories()->create($request->all(), $this->actorId());
            $this->flash('success', 'Category added.');
            return $this->redirectTo('categories.index');
        }, 'categories.index');
    }

    public function edit(Request $request): Response
    {
        $category = $this->categories()->find((int) $request->param('id')) ?? $this->abort(404, 'Category not found.');
        return $this->view('categories/edit', ['title' => 'Edit category', 'category' => $category]);
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->categories()->update($id, $request->all(), $this->actorId());
            $this->flash('success', 'Category saved.');
            return $this->redirectTo('categories.index');
        }, 'categories.edit', ['id' => $id]);
    }

    public function status(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $active = $request->input('active') === '1';
            $this->categories()->setActive($id, $active, $this->actorId());
            $this->flash('success', $active ? 'Category activated.' : 'Category deactivated. Existing products keep it.');
            return $this->redirectTo('categories.index');
        }, 'categories.index');
    }
}
