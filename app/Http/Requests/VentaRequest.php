<?php

namespace App\Http\Requests;

use App\Enums\FormaPago;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Valida el registro de una venta (emisión de factura).
 *
 * Solo se reciben el cliente, la forma de pago y las cantidades: precios, IVA y totales los
 * calcula la API con los datos guardados. El stock se verifica después, con los productos
 * bloqueados, porque aquí podría cambiar entre la validación y el guardado.
 */
class VentaRequest extends FormRequest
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
            'cliente_id' => [
                'required',
                'integer',
                Rule::exists('clientes', 'id')->withoutTrashed()->where('activo', true),
            ],
            'forma_pago' => ['required', Rule::enum(FormaPago::class)],
            'observacion' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.producto_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('productos', 'id')->withoutTrashed()->where('activo', true),
            ],
            'items.*.cantidad' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.descuento' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0'],
        ];
    }
}
