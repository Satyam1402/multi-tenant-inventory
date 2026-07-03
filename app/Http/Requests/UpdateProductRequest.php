<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class UpdateProductRequest extends BaseFormRequest
{
    /**
     * Authorization (role check) is enforced by the `role:Admin` route
     * middleware, so any authenticated request reaching here is allowed.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],

            // SKU must stay unique per tenant, ignoring the product being updated.
            'sku' => [
                'sometimes',
                'required',
                'string',
                'max:100',
                Rule::unique('products', 'sku')
                    ->ignore($this->route('id'))
                    ->where(fn ($query) => $query->where('tenant_id', auth()->user()->tenant_id)),
            ],

            'description' => ['nullable', 'string'],

            'price' => ['sometimes', 'required', 'numeric', 'min:0'],

            'stock' => ['sometimes', 'required', 'integer', 'min:0'],

            'status' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'sku.unique' => 'This SKU is already in use for your tenant.',
        ];
    }
}
