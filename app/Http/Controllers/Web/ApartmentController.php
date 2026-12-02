<?php

namespace App\Http\Controllers\Web;

use App\Enums\ApartmentOperationalStatus;
use App\Http\Controllers\Controller;
use App\Models\Apartment;
use App\Models\PropertyUnit;
use App\Policies\PropertyUnitPolicy;
use App\Services\ActiveComplexResolver;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * La escritura de la superficie de los apartamentos (specs S140-S143).
 *
 * Los apartamentos son una **extension 1:1 de una unidad** (spec §3.6) y no
 * tienen pantalla propia: viven en la ficha de la unidad
 * (`resources/js/Pages/Units/Show.vue`), que publica el sub-recurso en sus
 * props (`PropertyUnitController::show`). Este controller es la **escritura**
 * de ese sub-recurso: alta, edicion y desactivacion.
 *
 * La puerta es la de las unidades (spec S128): `unit.edit` para escribir,
 * **con el alcance de la unidad** (`PropertyUnitPolicy`): el propietario o el
 * residente con permiso gestionan los de su unidad y el administrador del
 * conjunto, todos.
 *
 * Cuatro reglas gobiernan el controller:
 *
 * 1. **La puerta va antes de la validacion** (spec S129, S143): un actor sin
 *    permiso recibe 403 aunque mande un payload invalido, y el dato
 *    rechazado queda sin cambios.
 * 2. **El aislamiento lo trae la unidad** (spec S143): una unidad de otro
 *    conjunto es 404 (no 403), porque para este conjunto no existe.
 * 3. **Nada se borra** (spec S130, S143): la baja es una **desactivacion**
 *    (`operational_status = inactive`) por POST a su propia ruta; no hay
 *    superficie de borrado duro.
 * 4. **El error de la base se traduce a 422** (spec S142): el trigger
 *    TEC-S01 y el `UNIQUE(property_unit_id)` salen con un mensaje propio del
 *    dominio, sin exponer el error crudo de Postgres.
 *
 * El campo `short_term_rental_enabled` **se muestra pero no se edita**
 * (spec S141): lo opera el modulo de rentas cortas (A-4), asi que ninguna
 * escritura del core lo cambia.
 */
class ApartmentController extends Controller
{
    /**
     * Los topes de las caracteristicas.
     *
     * Las caracteristicas son texto libre en el formulario: sin un tope, un
     * actor con permiso de escritura podria meter un bloque enorme en una
     * sola fila (el `jsonb` no tiene limite).
     */
    private const FEATURES_MAX_ITEMS = 50;

    private const FEATURES_MAX_LENGTH = 4000;

    /**
     * Alta del apartamento de una unidad (1:1).
     *
     * La puerta va **antes** de la validacion (spec S129, S143) y el error
     * de la base (el trigger TEC-S01 o el `UNIQUE(property_unit_id)`) se
     * traduce a 422 con un mensaje propio (spec S142).
     */
    public function store(Request $request, string $unit): SymfonyResponse
    {
        $propertyUnit = $this->resolveUnit($request, $unit);

        $this->authorizeWrite($request, $propertyUnit);

        $validated = $this->validatePayload($request, $propertyUnit, true);

        try {
            // La escritura va en una transaccion: si la base rechaza el
            // alta, la transaccion se revierte sola y la conexion queda
            // utilizable para responder.
            DB::transaction(function () use ($validated, $propertyUnit): void {
                Apartment::create(array_merge($validated, [
                    'residential_complex_id' => $propertyUnit->residential_complex_id,
                    'property_unit_id' => $propertyUnit->id,
                ]));
            });
        } catch (QueryException $exception) {
            return $this->databaseErrorResponse($request, $exception);
        }

        return redirect()->route('units.show', $propertyUnit->uuid)
            ->with('success', 'Apartamento creado exitosamente.');
    }

    /**
     * Edicion del apartamento de una unidad.
     *
     * La puerta va **antes** de la validacion (spec S129, S143): sin el
     * permiso el apartamento queda como estaba.
     *
     * El campo `short_term_rental_enabled` **no se escribe** (spec S141): lo
     * opera el modulo de rentas cortas (A-4).
     */
    public function update(Request $request, string $unit): SymfonyResponse
    {
        $propertyUnit = $this->resolveUnit($request, $unit);

        $this->authorizeWrite($request, $propertyUnit);

        $apartment = $this->resolveApartment($propertyUnit);

        $validated = $this->validatePayload($request, $propertyUnit, false);

        try {
            DB::transaction(function () use ($validated, $apartment): void {
                $apartment->update($validated);
            });
        } catch (QueryException $exception) {
            return $this->databaseErrorResponse($request, $exception);
        }

        return redirect()->route('units.show', $propertyUnit->uuid)
            ->with('success', 'Apartamento actualizado exitosamente.');
    }

    /**
     * Baja del apartamento: es una **desactivacion**
     * (`operational_status = inactive`) y nunca un borrado (spec S130, S143).
     */
    public function deactivate(Request $request, string $unit): RedirectResponse
    {
        $propertyUnit = $this->resolveUnit($request, $unit);

        $this->authorizeWrite($request, $propertyUnit);

        $apartment = $this->resolveApartment($propertyUnit);

        DB::transaction(function () use ($apartment): void {
            $apartment->update([
                'operational_status' => ApartmentOperationalStatus::INACTIVE->value,
            ]);
        });

        return redirect()->route('units.show', $propertyUnit->uuid)
            ->with('success', 'Apartamento desactivado exitosamente.');
    }

    // ==================== Helpers ====================

    /**
     * La politica de las unidades (spec S140): la puerta de los apartamentos
     * es la de las unidades, con su alcance.
     */
    protected function policy(): PropertyUnitPolicy
    {
        return app(PropertyUnitPolicy::class);
    }

    /**
     * La unidad dentro del conjunto activo; si no existe, 404 (ACE-C01).
     *
     * El aislamiento lo trae la propia unidad (spec S143): una unidad de otro
     * conjunto no se resuelve y no se filtra su existencia.
     */
    protected function resolveUnit(Request $request, string $value): PropertyUnit
    {
        abort_if(! Str::isUuid($value), 404, 'Unidad no encontrada.');

        $unit = PropertyUnit::query()
            ->forComplex($this->complexId($request))
            ->where('uuid', $value)
            ->first();

        abort_if($unit === null, 404, 'Unidad no encontrada.');

        return $unit;
    }

    /**
     * El apartamento de la unidad; si la unidad no tiene, 404.
     */
    protected function resolveApartment(PropertyUnit $unit): Apartment
    {
        $apartment = $unit->apartment()->first();

        abort_if($apartment === null, 404, 'Esta unidad no tiene apartamento.');

        return $apartment;
    }

    /**
     * El conjunto activo verificado por el middleware; si el middleware no
     * esta presente, se resuelve en el servidor con el mismo servicio.
     */
    protected function complexId(Request $request): int
    {
        $complexId = $request->attributes->get('complex_id');

        if ($complexId === null) {
            $complexId = app(ActiveComplexResolver::class)->resolve($request);
        }

        return (int) $complexId;
    }

    /**
     * La puerta de escritura: `unit.edit` **con el alcance de la unidad**
     * (spec S140). La comprueba `PropertyUnitPolicy::update`: el administrador
     * del conjunto gestiona todas sus unidades y el propietario o el
     * residente con permiso solo las suyas.
     *
     * Va **antes** de validar (spec S129, S143).
     */
    protected function authorizeWrite(Request $request, PropertyUnit $unit): void
    {
        abort_unless(
            $this->policy()->update($request->user(), $unit),
            403,
            'No tienes permiso para gestionar el apartamento de esta unidad.'
        );
    }

    /**
     * La validacion **inline** del payload (sin FormRequest).
     *
     * - `apartment_type_id`: opcional, y la tipologia tiene que ser del
     *   conjunto de la unidad.
     * - `bedrooms` y `bathrooms`: enteros no negativos.
     * - `operational_status`: uno de los estados del dominio.
     * - `features`: lista opcional de caracteristicas.
     *
     * `short_term_rental_enabled` **no se valida ni se escribe** (spec S141):
     * lo opera el modulo de rentas cortas (A-4), asi que el campo no llega
     * ni al modelo.
     *
     * @return array<string, mixed>
     */
    protected function validatePayload(Request $request, PropertyUnit $unit, bool $creating): array
    {
        // Las caracteristicas llegan como texto (las escriben los humanos en
        // el formulario) o como JSON (una integracion): el texto se normaliza
        // antes de validar.
        //
        // El `merge` solo ocurre si el campo **viene**: si se anadiera
        // siempre, una edicion parcial (que no manda `features`) lo
        // escribiria en null y **borraria** las caracteristicas que ya
        // tenia el apartamento.
        if ($request->has('features')) {
            $request->merge(['features' => $this->normalizeFeatures($request->input('features'))]);
        }

        $validated = $request->validate([
            'apartment_type_id' => [
                'nullable',
                'integer',
                Rule::exists('apartment_types', 'id')
                    ->where('residential_complex_id', $unit->residential_complex_id),
            ],
            'bedrooms' => ['nullable', 'integer', 'min:0', 'max:50'],
            'bathrooms' => ['nullable', 'integer', 'min:0', 'max:50'],
            'operational_status' => [
                'nullable',
                Rule::in(array_column(ApartmentOperationalStatus::cases(), 'value')),
            ],
            'features' => ['nullable', 'array'],
        ]);

        $payload = [];

        // En la edicion solo se escribe lo que llega en el payload; en el
        // alta la ficha nace completa (los defaults del dominio).
        foreach (['apartment_type_id', 'bedrooms', 'bathrooms', 'operational_status', 'features'] as $field) {
            if ($creating || array_key_exists($field, $validated)) {
                $payload[$field] = $validated[$field] ?? null;
            }
        }

        if ($creating) {
            $payload['bedrooms'] = (int) ($payload['bedrooms'] ?? 0);
            $payload['bathrooms'] = (int) ($payload['bathrooms'] ?? 0);
            $payload['operational_status'] ??= ApartmentOperationalStatus::VACANT->value;
        }

        return $payload;
    }

    /**
     * Las caracteristicas del apartamento como lista.
     *
     * Acepta la lista que llega del formulario (un texto con una
     * caracteristica por linea) y la que llega de una integracion (un arreglo
     * ya hecho). Un texto que es JSON se lee como JSON, de modo que una
     * caracteristica con estructura (un objeto o una lista anidada) conserva
     * su forma al editarse. Lo que no se puede entender se parte por lineas.
     */
    protected function normalizeFeatures(mixed $value): mixed
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        if (is_array($value)) {
            $this->guardFeatures($value);

            return $value;
        }

        if (! is_string($value)) {
            return $value;
        }

        // El texto de las caracteristicas tiene un tope: sin el, un actor con
        // permiso de escritura podria meter un bloque enorme en una sola fila.
        if (mb_strlen($value) > self::FEATURES_MAX_LENGTH) {
            throw ValidationException::withMessages([
                'features' => 'Las características admiten hasta '.self::FEATURES_MAX_LENGTH.' caracteres.',
            ]);
        }

        $trimmed = trim($value);

        // Un texto que empieza por "{" o "[" es JSON: se lee como JSON para
        // no perder la estructura (el tipo de cada valor se conserva).
        if ($trimmed !== '' && (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '['))) {
            $decoded = json_decode($trimmed, true);

            if (is_array($decoded)) {
                $this->guardFeatures($decoded);

                return $decoded;
            }
        }

        $lines = [];

        foreach (preg_split('/[\r\n]+/', $value) ?: [] as $raw) {
            $raw = trim($raw);

            if ($raw !== '') {
                $lines[] = $raw;
            }
        }

        $this->guardFeatures($lines);

        return $lines === [] ? null : $lines;
    }

    /**
     * Los topes de las caracteristicas (elementos y caracteres).
     */
    protected function guardFeatures(array $features): void
    {
        if (count($features) > self::FEATURES_MAX_ITEMS) {
            throw ValidationException::withMessages([
                'features' => 'Las características admiten hasta '.self::FEATURES_MAX_ITEMS.' elementos.',
            ]);
        }

        $encoded = json_encode($features);

        if ($encoded === false || mb_strlen($encoded) > self::FEATURES_MAX_LENGTH) {
            throw ValidationException::withMessages([
                'features' => 'Las características admiten hasta '.self::FEATURES_MAX_LENGTH.' caracteres.',
            ]);
        }
    }

    /**
     * El error de la base traducido a 422 con un mensaje propio.
     *
     * El error crudo de Postgres (SQLSTATE, nombre del indice, el texto del
     * trigger) no sale de aqui: el actor ve un mensaje del dominio
     * (spec S142).
     */
    protected function databaseErrorResponse(Request $request, QueryException $exception): SymfonyResponse
    {
        report($exception);

        $message = match ((string) $exception->getCode()) {
            // `UNIQUE(property_unit_id)`: la unidad ya tiene un apartamento.
            '23505' => 'La unidad ya tiene un apartamento registrado.',
            // El trigger TEC-S01: la unidad base no es de tipo apartamento.
            '23514' => 'La unidad debe ser de tipo apartamento.',
            default => 'No se pudo guardar el apartamento: los datos no son válidos.',
        };

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'errors' => ['apartment' => [$message]],
            ], 422);
        }

        return response($this->errorPage($message), 422);
    }

    /**
     * La pagina de error de la puerta (422).
     *
     * El mensaje es del dominio y la pagina ofrece el camino de vuelta: el
     * actor no ve ni el error crudo de la base ni una pantalla en blanco.
     */
    protected function errorPage(string $message): string
    {
        $back = htmlspecialchars($this->safeBackUrl(), ENT_QUOTES, 'UTF-8');
        $safe = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');

        return <<<HTML
        <!doctype html>
        <html lang="es">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>No se pudo guardar el apartamento</title>
        </head>
        <body style="font-family: system-ui, sans-serif; margin: 0; padding: 2rem; background: #f9fafb; color: #1d2939;">
            <main style="max-width: 32rem; margin: 0 auto; background: #ffffff; border: 1px solid #e4e7ec; border-radius: 0.75rem; padding: 1.5rem;">
                <h1 style="margin: 0 0 0.5rem; font-size: 1.25rem;">No se pudo guardar el apartamento</h1>
                <p style="margin: 0 0 1.5rem; color: #475467;">{$safe}</p>
                <a href="{$back}" style="display: inline-block; background: #465fff; color: #ffffff; border-radius: 0.5rem; padding: 0.625rem 1.25rem; font-size: 0.875rem; text-decoration: none;">Volver</a>
            </main>
        </body>
        </html>
        HTML;
    }

    /**
     * A donde vuelve el boton "Volver" de la pagina de error.
     *
     * La pagina anterior la decide el cliente (la cabecera `Referer`), asi
     * que **no se refleja tal cual**: un enlace a un host ajeno en una pagina
     * de la aplicacion es un redirect abierto. Solo se vuelve si es del mismo
     * origen; si no, a la ficha de las unidades.
     */
    protected function safeBackUrl(): string
    {
        $fallback = route('units.index');
        $previous = url()->previous();

        if (! is_string($previous) || $previous === '') {
            return $fallback;
        }

        $base = rtrim(url('/'), '/');

        return str_starts_with($previous, $base.'/') || $previous === $base
            ? $previous
            : $fallback;
    }
}
