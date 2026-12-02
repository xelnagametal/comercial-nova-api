<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Valida una imagen enviada como data URI en base 64 (data:image/png;base64,...).
 *
 * Comprueba que el contenido decodificado sea realmente una imagen del tipo declarado
 * y que no supere el tamaño máximo.
 */
class ImagenBase64 implements ValidationRule
{
    /**
     * Tipos MIME de imagen aceptados.
     *
     * @var list<string>
     */
    public const array TIPOS_PERMITIDOS = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /**
     * Tamaño máximo de la imagen decodificada, en kilobytes.
     */
    public const int TAMANO_MAXIMO_KB = 2048;

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('#^data:(image/[a-z]+);base64,(.+)$#s', $value, $partes) !== 1) {
            $fail('El campo :attribute debe ser una imagen en base 64 con formato data:image/<tipo>;base64,<datos>.');

            return;
        }

        [, $tipoDeclarado, $datos] = $partes;

        if (! in_array($tipoDeclarado, self::TIPOS_PERMITIDOS, true)) {
            $fail('El campo :attribute debe ser una imagen JPEG, PNG, WEBP o GIF.');

            return;
        }

        $contenido = base64_decode($datos, true);

        if ($contenido === false) {
            $fail('El campo :attribute no contiene base 64 válido.');

            return;
        }

        if (strlen($contenido) > self::TAMANO_MAXIMO_KB * 1024) {
            $fail('El campo :attribute no debe superar los '.self::TAMANO_MAXIMO_KB.' KB.');

            return;
        }

        $informacion = @getimagesizefromstring($contenido);

        if ($informacion === false || $informacion['mime'] !== $tipoDeclarado) {
            $fail('El campo :attribute no contiene una imagen válida del tipo declarado.');
        }
    }
}
