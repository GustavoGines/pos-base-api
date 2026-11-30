<?php

namespace App\Http\Requests;

use App\Models\BusinessSetting;
use App\Models\Concerns\SchemaSafeSoftDeletes;
use App\Models\Rubro;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreRubroRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', SchemaSafeSoftDeletes::uniqueNotDeleted('rubros', 'name')],
            'description' => ['nullable', 'string', 'max:255'],
            'vertical_type' => ['nullable', 'string', Rule::in(Rubro::VALID_VERTICAL_TYPES)],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if (! $this->filled('vertical_type')) {
                return;
            }
            if (! BusinessSetting::isExplicitBasicPlan()) {
                return;
            }
            $requested = strtolower(trim((string) $this->input('vertical_type')));
            $licensed = BusinessSetting::getLicensedVerticals();
            if (! in_array($requested, $licensed, true)) {
                $v->errors()->add(
                    'vertical_type',
                    'El perfil operativo seleccionado no está incluido en los rubros contratados de su Plan Básico.'
                );
            }
        });
    }
}
