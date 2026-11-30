<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Concerns\SchemaSafeSoftDeletes;
use App\Models\ExpenseCategory;
use App\Services\ReportCacheService;
use App\Services\TrashService;
use Illuminate\Http\Request;

class ExpenseCategoryController extends Controller
{
    public function index()
    {
        return response()->json(ExpenseCategory::all());
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', SchemaSafeSoftDeletes::uniqueNotDeleted('expense_categories', 'name')],
            'is_active' => 'boolean',
        ]);

        $category = ExpenseCategory::create($validated);

        return response()->json($category, 201);
    }

    public function show(ExpenseCategory $expenseCategory)
    {
        return response()->json($expenseCategory);
    }

    public function update(Request $request, ExpenseCategory $expenseCategory)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', SchemaSafeSoftDeletes::uniqueNotDeleted('expense_categories', 'name')->ignore($expenseCategory->id)],
            'is_active' => 'boolean',
        ]);

        $expenseCategory->update($validated);

        return response()->json($expenseCategory);
    }

    public function destroy(Request $request, ExpenseCategory $expenseCategory)
    {
        TrashService::stampDeletedBy($expenseCategory, $request);
        $expenseCategory->delete();
        ReportCacheService::flush();

        return response()->json(['message' => 'Categoría enviada a la papelera correctamente.'], 200);
    }
}
