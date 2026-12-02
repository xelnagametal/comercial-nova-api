<?php

namespace App\Http\Requests;

use App\Enums\TipoMovimiento;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Valida una entrada o un ajuste manual de inventario.
 *
 * Una entrada suma unidades (cantidad positiva). Un ajuste corrige el stock en cualquier sentido
 * (cantidad con signo, distinta de cero) y exige un motivo. Las ventas y anulaciones no pasan por
 * aquí: las registra la API al emitir o anular facturas.
 */
class MovimientoInventarioRequest extends FormRequest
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
        $esEntrada = $this->input('tipo') === TipoMovimiento::Entrada->value;

        return [
            'producto_id' => ['required', 'integer', Rule::exists('productos', 'id')->withoutTrashed()],
            'tipo' => ['required', Rule::enum(TipoMovimiento::class)->only(TipoMovimiento::manuales())],
            'cantidad' => [
                'required',
                'integer',
                'max:100000',
                $esEntrada ? 'min:1' : 'min:-100000',
                Rule::notIn([0]),
            ],
            'motivo' => [
                Rule::requiredIf($this->input('tipo') === TipoMovimiento::Ajuste->value),
                'nullable',
                'string',
                'max:255',
            ],
        ];
    }
}
