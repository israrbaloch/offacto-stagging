<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCompanyRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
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

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $company = $this->user()->activeCompany();

        return [
            'first_name' => ['required', 'string', 'max:255'],
            'surname' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('companies', 'email')->ignore($company?->id)],
            'phone' => ['required', 'string', 'max:255', Rule::unique('companies', 'phone')->ignore($company?->id)],
            'vat_number' => ['nullable', 'string', 'max:255'],
            'enterprise_number' => ['nullable', 'string', 'max:32'],
            'company_name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'legal_form' => ['nullable', 'string', 'in:vzw,bv,sole_trader,nv'],
            'court_division' => ['nullable', 'string', 'max:120'],
            'street' => ['required', 'string', 'max:255'],
            'house' => ['required', 'string', 'max:255'],
            'postal_code' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:255'],
            'language' => ['required', 'exists:languages,id'],
            'self_employed_activity' => ['nullable', 'in:main_profession,secondary_profession'],
            'iban' => ['nullable', 'string', 'max:64'],
        ];
    }
}
