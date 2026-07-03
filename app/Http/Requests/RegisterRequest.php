<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [

            'tenant_id'=>[
                'required',
                'exists:tenants,id'
            ],

            'name'=>[
                'required',
                'string',
                'max:255'
            ],

            'email'=>[
                'required',
                'email',
                'unique:users,email'
            ],

            'password'=>[
                'required',
                'min:6'
            ],

            'role'=>[
                'required',
                'in:Admin,Staff'
            ]

        ];
    }
}
