<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCompanyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $nullable = [];
        foreach (['legal_name', 'legal_form', 'enterprise_number', 'court_division', 'vat_number'] as $field) {
            if ($this->exists($field) && trim((string) $this->input($field)) === '') {
                $nullable[$field] = null;
            }
        }

        if ($nullable !== []) {
            $this->merge($nullable);
        }
    }

    public function rules(): array
    {
        return [
            'company_name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'legal_form' => ['nullable', 'string', 'in:vzw,bv,sole_trader,nv'],
            'first_name' => ['required', 'string', 'max:255'],
            'surname' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:255'],
            'vat_number' => ['nullable', 'string', 'max:255'],
            'enterprise_number' => ['nullable', 'string', 'max:32'],
            'court_division' => ['nullable', 'string', 'max:120'],
            'street' => ['required', 'string', 'max:255'],
            'house' => ['required', 'string', 'max:255'],
            'postal_code' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:255'],
            'language' => ['required', 'exists:languages,id'],
            'self_employed_activity' => ['nullable', 'in:main_profession,secondary_profession'],
        ];
    }
}
