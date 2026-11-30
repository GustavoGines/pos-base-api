<?php

namespace App\Http\Requests\Category;

use App\Models\Concerns\SchemaSafeSoftDeletes;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

class StoreCategoryRequest extends FormRequest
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

        $rules = [
            'name' => ['required', 'string', 'max:255', SchemaSafeSoftDeletes::uniqueNotDeleted('categories', 'name')],
            'description' => 'nullable|string',
        ];

        if ($isPremium) {
            $rules['rubro_id'] = ['nullable', 'integer', 'min:1', SchemaSafeSoftDeletes::existsNotDeleted('rubros', 'id')];
        }

        return $rules;
    }
}
