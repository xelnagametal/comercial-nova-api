<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Valida los parámetros de una prueba de concurrencia: el producto (opcional, el primero activo
 * por defecto) y cuántas peticiones simultáneas lanzar.
 */
class PruebaConcurrenciaRequest extends FormRequest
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
        return [
            'producto_id' => [
                'sometimes',
                'integer',
                Rule::exists('productos', 'id')->withoutTrashed()->where('activo', true),
            ],
            'peticiones' => ['sometimes', 'integer', 'min:2', 'max:50'],
        ];
    }
}
