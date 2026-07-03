<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class StoreOrderRequest extends BaseFormRequest
{
    /**
     * Authorization (role check) is enforced by the `role:Admin,Staff`
     * route middleware, so any authenticated request reaching here is allowed.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Pull the Idempotency-Key header into the validated data set, so it's
     * validated (and accessible via validated()) the same way as body fields.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'idempotency_key' => $this->header('Idempotency-Key'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $tenantId = auth()->user()->tenant_id;

        return [
            'items' => ['required', 'array', 'min:1'],

            // Product must exist and belong to the current tenant.
            'items.*.product_id' => [
                'required',
                'integer',
                Rule::exists('products', 'id')
                    ->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],

            'items.*.quantity' => ['required', 'integer', 'min:1'],

            'idempotency_key' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'At least one order item is required.',
            'items.min' => 'At least one order item is required.',
            'items.*.product_id.exists' => 'One or more products do not exist or do not belong to your tenant.',
            'items.*.quantity.min' => 'Quantity must be greater than zero.',
        ];
    }
}
