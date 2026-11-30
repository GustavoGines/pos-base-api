<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Concerns\SchemaSafeSoftDeletes;
use App\Services\ReportCacheService;
use App\Services\TrashService;
use Illuminate\Http\Request;

class BrandController extends Controller
{
    public function index()
    {
        return response()->json(Brand::orderBy('name', 'asc')->get());
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', SchemaSafeSoftDeletes::uniqueNotDeleted('brands', 'name')],
            'description' => 'nullable|string',
        ]);

        $brand = Brand::create($validated);

        return response()->json($brand, 201);
    }

    public function show(Brand $brand)
    {
        return response()->json($brand);
    }

    public function update(Request $request, Brand $brand)
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255', SchemaSafeSoftDeletes::uniqueNotDeleted('brands', 'name')->ignore($brand->id)],
            'description' => 'nullable|string',
        ]);

        $brand->update($validated);
        ReportCacheService::flush();

        return response()->json($brand);
    }

    public function destroy(Request $request, Brand $brand)
    {
        $activeCount = $brand->products()->count();
        if ($activeCount > 0) {
            return response()->json([
                'message' => 'No se puede eliminar la marca "'.$brand->name.'" porque tiene '.$activeCount.' producto(s) asociado(s). Reasigne los productos antes de eliminar.',
            ], 422);
        }

        TrashService::stampDeletedBy($brand, $request);
        $brand->delete();
        ReportCacheService::flush();

        return response()->json(null, 204);
    }
}
