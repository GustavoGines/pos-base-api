<?php

namespace App\Http\Requests\Category;

use App\Models\Concerns\SchemaSafeSoftDeletes;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

class UpdateCategoryRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $featuresJson = DB::table('business_settings')
            ->where('key', 'license_features_dict')
            ->value('value');
        $features = $featuresJson ? json_decode($featuresJson, true) : [];
        $isPremium = ! empty($features['multi_rubro']);

        $categoryId = $this->route('category')?->id ?? $this->route('category');

        $rules = [
            'name' => ['sometimes', 'string', 'max:255', SchemaSafeSoftDeletes::uniqueNotDeleted('categories', 'name')->ignore($categoryId)],
            'description' => 'nullable|string',
        ];

        if ($isPremium) {
            $rules['rubro_id'] = ['sometimes', 'nullable', 'integer', 'min:1', SchemaSafeSoftDeletes::existsNotDeleted('rubros', 'id')];
        }

        return $rules;
    }
}
