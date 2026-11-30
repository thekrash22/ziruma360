<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\ApartmentType;
use App\Models\User;
use App\Policies\ApartmentTypePolicy;
use App\Services\ComplexContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * La superficie de las tipologias de apartamentos (specs S133-S135).
 *
 * Las tipologias son **valores de referencia** de la estructura fisica
 * (spec §3.4, RN-S03): codigo, nombre, area, coeficiente, caracteristicas y
 * estado. Tienen la misma puerta que los edificios (spec S128): `building.view`
 * para leer, `building.create` para el alta, `building.edit` para editar y
 * `building.delete` para desactivar.
 *
 * Tres reglas gobiernan el controller:
 *
 * 1. **La puerta va antes de la validacion** (spec S129): un actor sin
 *    permiso recibe 403 aunque mande un payload invalido, y el dato
 *    rechazado queda sin cambios.
 * 2. **El aislamiento no se mueve** (spec S134): el ambito global de
 *    `BelongsToComplex` deja el listado en el conjunto activo y una
 *    tipologia de otro conjunto es 404 (no 403) en edicion y desactivacion.
 * 3. **Nada se borra** (spec S130, S135): la baja es una desactivacion
 *    (`status = inactive`). No hay superficie de borrado duro, y el error de
 *    la base se traduce a 422 con un mensaje propio, sin exponer el error
 *    crudo de Postgres.
 */
class ApartmentTypeController extends Controller
{
    /**
     * Los estados de una tipologia.
     *
     * El dominio guarda el estado como texto (`status`), asi que las
     * etiquetas viven aqui, al lado de la puerta que las publica.
     *
     * @var array<string, string>
     */
    private const STATUS_LABELS = [
        'active' => 'Activa',
        'inactive' => 'Inactiva',
    ];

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
     * Listado de las tipologias del conjunto activo.
     *
     * El listado exige `building.view` en el conjunto activo: sin el
     * permiso la respuesta es 403, nunca un listado vacio (SEG-C02).
     */
    public function index(Request $request): InertiaResponse
    {
        $this->authorizeViewAny($request);

        // El filtro se aplica con una comparacion explicita (`!== null`), no
        // con la verdadiness de `when()`: el texto "0" es **falsy** en PHP, y
        // un codigo valido puede ser "0".
        $search = $this->filterText($request->query('search'));
        $status = $this->filterText($request->query('status'));

        $apartmentTypes = ApartmentType::query()
            ->when($search !== null, function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            })
            ->when($status !== null, function ($query) use ($status) {
                $query->where('status', $status);
            })
            ->orderBy('code')
            ->paginate(12)
            ->withQueryString();

        $apartmentTypes->getCollection()->transform(function (ApartmentType $apartmentType) {
            return [
                'id' => $apartmentType->id,
                'uuid' => $apartmentType->uuid,
                'code' => $apartmentType->code,
                'name' => $apartmentType->name,
                'area_m2' => $apartmentType->area_m2,
                'coefficient' => $apartmentType->coefficient,
                'features' => $apartmentType->features,
                'status' => $apartmentType->status,
                'status_label' => $this->statusLabel($apartmentType->status),
                'created_at' => $apartmentType->created_at?->toISOString(),
            ];
        });

        return Inertia::render('ApartmentTypes/Index', [
            'apartmentTypes' => $apartmentTypes,
            'filters' => $request->only(['search', 'status']),
            'statuses' => $this->statuses(),
            // La pantalla muestra lo que el actor puede hacer, pero la
            // puerta la vuelve a exigir el servidor: el menu no es la
            // seguridad, es la cortesia.
            'canCreate' => $this->policy()->create($request->user(), $this->complexId()),
            'canEdit' => $this->policy()->edit($request->user(), $this->complexId()),
            'canDelete' => $this->policy()->deactivate($request->user(), $this->complexId()),
        ]);
    }

    /**
     * Formulario de alta.
     *
     * El formulario exige `building.create` (spec S128).
     */
    public function create(Request $request): InertiaResponse
    {
        $this->authorizeCreate($request);

        return Inertia::render('ApartmentTypes/Create');
    }

    /**
     * Alta de una tipologia.
     *
     * La puerta va **antes** de la validacion (spec S129) y el error de la
     * base (por ejemplo el `UNIQUE(residential_complex_id, code)`) se
     * traduce a 422 con un mensaje propio (spec S135).
     */
    public function store(Request $request): SymfonyResponse
    {
        $this->authorizeCreate($request);

        // La puerta de **desactivar** va tambien antes de la validacion
        // (spec S129): crear una tipologia desactivada exige
        // `building.delete`, y un actor sin ese permiso recibe 403 aunque
        // el payload sea invalido.
        if ($request->input('status') === 'inactive') {
            abort_unless(
                $this->policy()->deactivate($request->user(), $this->complexId()),
                403,
                'No tienes permiso para crear tipologías desactivadas.'
            );
        }

        $validated = $this->validatePayload($request);

        try {
            // La escritura va en una transaccion: si la base rechaza el
            // `UNIQUE(residential_complex_id, code)` (o cualquier otra
            // restriccion), la transaccion se revierte sola y la conexion
            // queda utilizable para responder.
            DB::transaction(function () use ($validated): void {
                ApartmentType::create($validated);
            });
        } catch (QueryException $exception) {
            return $this->databaseErrorResponse($request, $exception);
        }

        return redirect()->route('apartment-types.index')
            ->with('success', 'Tipología creada exitosamente.');
    }

    /**
     * Formulario de edicion.
     *
     * El formulario exige `building.edit` (spec S128).
     */
    public function edit(Request $request, ApartmentType $apartmentType): InertiaResponse
    {
        $this->authorizeUpdate($request, $apartmentType);

        return Inertia::render('ApartmentTypes/Edit', [
            'apartmentType' => [
                'id' => $apartmentType->id,
                'uuid' => $apartmentType->uuid,
                'code' => $apartmentType->code,
                'name' => $apartmentType->name,
                'area_m2' => $apartmentType->area_m2,
                'coefficient' => $apartmentType->coefficient,
                'features' => $apartmentType->features,
                'status' => $apartmentType->status,
                'status_label' => $this->statusLabel($apartmentType->status),
            ],
            'statuses' => $this->statuses(),
            'canDeactivate' => $this->policy()->deactivate($request->user(), $this->complexId()),
        ]);
    }

    /**
     * Edicion de una tipologia.
     *
     * La puerta va **antes** de la validacion (spec S129): sin el permiso
     * la tipologia queda como estaba.
     *
     * Cambiar el **estado** es una desactivacion (o una reactivacion) y por
     * eso exige su propia puerta, `building.delete`: de lo contrario la
     * puerta de desactivar se esquivaria escribiendo `status` en la edicion.
     */
    public function update(Request $request, ApartmentType $apartmentType): SymfonyResponse
    {
        $user = $request->user();

        $this->authorizeUpdate($request, $apartmentType);

        // La puerta de **desactivar** va tambien antes de la validacion
        // (spec S129): cambiar el estado exige `building.delete`, y un actor
        // sin ese permiso recibe 403 aunque el payload sea invalido.
        $this->authorizeStatusChange($request->user(), $apartmentType, $request->input('status'));

        $validated = $this->validatePayload($request, $apartmentType);

        try {
            // La escritura y la comprobacion de puerta van en la misma
            // transaccion, con la fila bloqueada: si el estado o los
            // permisos cambian entre el chequeo y la escritura, la
            // comparacion se hace contra el estado **vigente** y el permiso
            // se resuelve en el mismo instante de la escritura.
            DB::transaction(function () use ($user, $apartmentType, $validated): void {
                $current = ApartmentType::query()
                    ->whereKey($apartmentType->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $this->policy()->update($user, $current),
                    403,
                    'No tienes permiso para editar esta tipología.'
                );

                $this->authorizeStatusChange($user, $current, $validated['status'] ?? null);

                $current->update($validated);
            });
        } catch (QueryException $exception) {
            return $this->databaseErrorResponse($request, $exception);
        }

        return redirect()->route('apartment-types.index')
            ->with('success', 'Tipología actualizada exitosamente.');
    }

    /**
     * Desactivacion de una tipologia.
     *
     * La baja es una **desactivacion** (`status = inactive`) y nunca un
     * borrado (spec S130, S135): lo que tiene historial no se borra. La
     * puerta es `building.delete` (spec S128).
     */
    public function deactivate(Request $request, ApartmentType $apartmentType): RedirectResponse
    {
        $user = $request->user();

        $this->authorizeDisable($request, $apartmentType);

        DB::transaction(function () use ($user, $apartmentType): void {
            $current = ApartmentType::query()
                ->whereKey($apartmentType->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $this->policy()->disable($user, $current),
                403,
                'No tienes permiso para desactivar esta tipología.'
            );

            $current->update(['status' => 'inactive']);
        });

        return redirect()->route('apartment-types.index')
            ->with('success', 'Tipología desactivada exitosamente.');
    }

    // ==================== Helpers ====================

    /**
     * La politica de las tipologias.
     */
    protected function policy(): ApartmentTypePolicy
    {
        return app(ApartmentTypePolicy::class);
    }

    /**
     * El conjunto activo.
     *
     * Es el mismo contexto que manda en el ambito global de
     * `BelongsToComplex`: la puerta y los datos que se ven hablan del mismo
     * conjunto.
     */
    protected function complexId(): ?int
    {
        $complexId = ComplexContext::getCurrentComplexId();

        return $complexId === null ? null : (int) $complexId;
    }

    /**
     * El listado exige `building.view` en el conjunto activo.
     */
    protected function authorizeViewAny(Request $request): void
    {
        abort_unless(
            $this->policy()->viewAny($request->user(), $this->complexId()),
            403,
            'No tienes permiso para consultar las tipologías del conjunto.'
        );
    }

    /**
     * El alta exige `building.create` en el conjunto activo.
     */
    protected function authorizeCreate(Request $request): void
    {
        abort_unless(
            $this->policy()->create($request->user(), $this->complexId()),
            403,
            'No tienes permiso para crear tipologías en este conjunto.'
        );
    }

    /**
     * La edicion exige `building.edit` sobre la tipologia.
     */
    protected function authorizeUpdate(Request $request, ApartmentType $apartmentType): void
    {
        abort_unless(
            $this->policy()->update($request->user(), $apartmentType),
            403,
            'No tienes permiso para editar esta tipología.'
        );
    }

    /**
     * La desactivacion exige `building.delete` sobre la tipologia.
     */
    protected function authorizeDisable(Request $request, ApartmentType $apartmentType): void
    {
        abort_unless(
            $this->policy()->disable($request->user(), $apartmentType),
            403,
            'No tienes permiso para desactivar esta tipología.'
        );
    }

    /**
     * La puerta de desactivar, antes de validar (spec S129).
     *
     * Sin ella, `building.edit` alcanza para desactivar la tipologia
     * escribiendo `status` en la edicion, y la puerta de desactivar no
     * seria una puerta: el permiso decide, y el permiso de desactivar es el
     * de desactivar.
     *
     * El estado que llega en el payload se compara con el vigente: si no
     * cambia, la edicion no es una desactivacion y no pide la puerta. La
     * comprobacion fina (contra la fila bloqueada) se hace en la
     * transaccion: esta es la que responde 403 **antes** de la validacion.
     */
    protected function authorizeStatusChange(User $user, ApartmentType $apartmentType, mixed $status): void
    {
        if (! is_string($status) || $status === $apartmentType->status) {
            return;
        }

        abort_unless(
            $this->policy()->disable($user, $apartmentType),
            403,
            'No tienes permiso para cambiar el estado de esta tipología.'
        );
    }

    /**
     * La validacion **inline** del payload (sin FormRequest).
     *
     * - `code`: obligatorio. La unicidad por conjunto la exige la base
     *   (`UNIQUE(residential_complex_id, code)`): su error se traduce a 422
     *   con un mensaje propio, sin exponer el error crudo de Postgres.
     * - `name`: obligatorio.
     * - `area_m2` y `coefficient`: no negativos.
     * - `features`: lista opcional.
     * - `status`: el estado es una desactivacion y tiene su propia puerta,
     *   asi que solo se acepta si quien edita puede desactivar.
     *
     * @return array<string, mixed>
     */
    protected function validatePayload(Request $request, ?ApartmentType $apartmentType = null): array
    {
        // Las caracteristicas llegan como texto (las escriben los humanos en
        // el formulario) y se guardan como lista: el texto se normaliza
        // antes de validar, y lo que no es una lista se rechaza con la
        // regla de abajo.
        $request->merge(['features' => $this->normalizeFeatures($request->input('features'))]);

        $validated = $request->validate([
            'code' => 'required|string|max:50',
            'name' => 'required|string|max:255',
            'area_m2' => 'nullable|numeric|min:0',
            'coefficient' => 'nullable|numeric|min:0',
            'features' => 'nullable|array',
            'status' => 'nullable|string|in:active,inactive',
        ]);

        // El estado viaja en el payload, pero solo se escribe cuando la
        // puerta de desactivar lo permite: la comprobacion fina (comparar
        // con el estado vigente) la hace `authorizeStatusChange` sobre la
        // fila bloqueada.
        return $validated;
    }

    /**
     * Las caracteristicas de la tipologia como lista.
     *
     * Acepta la lista que llega del formulario (un texto con una
     * caracteristica por linea) y la que llega de una integracion (un
     * arreglo ya hecho). Si todas las lineas son "clave: valor" se guarda
     * como mapa, con lo que una tipologia que ya tiene sus caracteristicas
     * como mapa conserva su forma al editarse. Lo que no se puede entender
     * queda como estaba: la regla `array` lo rechaza con su mensaje.
     */
    protected function normalizeFeatures(mixed $value): mixed
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        if (is_array($value)) {
            if (count($value) > self::FEATURES_MAX_ITEMS) {
                throw ValidationException::withMessages([
                    'features' => 'Las caracteristicas admiten hasta '.self::FEATURES_MAX_ITEMS.' elementos.',
                ]);
            }

            // El tope de caracteres tambien cuenta para las listas: sin el,
            // un actor con permiso de escritura podria mandar un valor
            // enorme dentro de un solo elemento.
            $encoded = json_encode($value);

            if ($encoded === false || mb_strlen($encoded) > self::FEATURES_MAX_LENGTH) {
                throw ValidationException::withMessages([
                    'features' => 'Las caracteristicas admiten hasta '.self::FEATURES_MAX_LENGTH.' caracteres.',
                ]);
            }

            return $value;
        }

        if (is_string($value)) {
            // El texto de las caracteristicas tiene un tope: sin el, un actor
            // con permiso de escritura podria meter un bloque enorme en una
            // sola fila.
            if (mb_strlen($value) > self::FEATURES_MAX_LENGTH) {
                throw ValidationException::withMessages([
                    'features' => 'Las caracteristicas admiten hasta '.self::FEATURES_MAX_LENGTH.' caracteres.',
                ]);
            }

            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                return $this->normalizeFeatures($decoded);
            }

            $lines = $this->featureLines($value);

            if ($lines === []) {
                return null;
            }

            if (count($lines) > self::FEATURES_MAX_ITEMS) {
                throw ValidationException::withMessages([
                    'features' => 'Las caracteristicas admiten hasta '.self::FEATURES_MAX_ITEMS.' elementos.',
                ]);
            }

            $map = [];

            foreach ($lines as $line) {
                if (! $line['map']) {
                    // Una linea sin "clave: valor": la lista es una lista.
                    return array_column($lines, 'value');
                }

                $map[$line['key']] = $this->castFeatureValue($line['value']);
            }

            return $map;
        }

        return $value;
    }

    /**
     * Las lineas de las caracteristicas, con su forma.
     *
     * Una linea con "clave: valor" es una entrada del mapa; una linea suelta
     * es un elemento de la lista. El texto se parte por lineas (y por comas
     * dentro de una linea suelta), **nunca dentro de un JSON**: un valor
     * como `{"largo":10,"ancho":5` se parte por la coma y se deforma.
     *
     * @return array<int, array{map: bool, key: string, value: string}>
     */
    protected function featureLines(string $value): array
    {
        $lines = [];

        foreach (preg_split('/[\r\n]+/', $value) ?: [] as $raw) {
            $raw = trim($raw);

            if ($raw === '') {
                continue;
            }

            if (preg_match('/^([^:]+):\s*(.*)$/', $raw, $matches)) {
                $lines[] = [
                    'map' => true,
                    'key' => trim($matches[1]),
                    'value' => trim($matches[2]),
                ];

                continue;
            }

            foreach (explode(',', $raw) as $item) {
                $item = trim($item);

                if ($item !== '') {
                    $lines[] = ['map' => false, 'key' => '', 'value' => $item];
                }
            }
        }

        return $lines;
    }

    /**
     * El valor de una caracteristica escrita como texto.
     *
     * Un valor que es JSON (un objeto o una lista anidada) conserva su
     * estructura: la pantalla lo escribe con `JSON.stringify` y aqui se
     * vuelve a leer, de modo que editar una tipologia no deforma sus
     * caracteristicas.
     */
    protected function castFeatureValue(string $value): mixed
    {
        // Un valor que es JSON (un objeto, una lista o un texto con
        // comillas) conserva su estructura: la pantalla lo escribe con
        // `JSON.stringify` y aqui se vuelve a leer, de modo que editar una
        // tipologia no deforma sus caracteristicas.
        if (str_starts_with($value, '{') || str_starts_with($value, '[') || str_starts_with($value, '"')) {
            $decoded = json_decode($value, true);

            if (is_array($decoded) || is_string($decoded)) {
                return $decoded;
            }
        }

        return match (strtolower($value)) {
            'true' => true,
            'false' => false,
            default => is_numeric($value) ? $value + 0 : $value,
        };
    }

    /**
     * El error de la base traducido a 422 con un mensaje propio.
     *
     * El error crudo de Postgres (SQLSTATE, nombre del indice, ...) no sale
     * de aqui: el actor ve un mensaje del dominio.
     */
    protected function databaseErrorResponse(Request $request, QueryException $exception): SymfonyResponse
    {
        report($exception);

        $message = match ((string) $exception->getCode()) {
            '23505' => 'El código de la tipología ya existe en este conjunto.',
            '22003' => 'El área o el coeficiente están fuera del rango permitido.',
            default => 'No se pudo guardar la tipología: los datos no son válidos.',
        };

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'errors' => ['code' => [$message]],
            ], 422);
        }

        return response($this->errorPage($message), 422);
    }

    /**
     * A donde vuelve el boton "Volver" de la pagina de error.
     *
     * La pagina anterior la decide el cliente (la cabecera `Referer`), asi
     * que **no se refleja tal cual**: un enlace a un host ajeno (o a un
     * esquema que no sea http) en una pagina de la aplicacion es un
     * redirect abierto. Solo se vuelve si es del mismo origen; si no, al
     * listado.
     */
    protected function safeBackUrl(): string
    {
        $fallback = route('apartment-types.index');
        $previous = url()->previous();

        if (! is_string($previous) || $previous === '') {
            return $fallback;
        }

        $base = rtrim(url('/'), '/');

        return str_starts_with($previous, $base.'/') || $previous === $base
            ? $previous
            : $fallback;
    }

    /**
     * Un filtro del listado, limpio.
     *
     * Un parametro de consulta puede llegar como lista (una URL mal formada
     * o manipulada): un filtro se aplica como texto, y lo que no es texto no
     * es un filtro. Ademas el texto tiene un tope: no es una consulta de
     * busqueda que deba llevar el limite de la base.
     */
    protected function filterText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, 100);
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
            <title>No se pudo guardar la tipología</title>
        </head>
        <body style="font-family: system-ui, sans-serif; margin: 0; padding: 2rem; background: #f9fafb; color: #1d2939;">
            <main style="max-width: 32rem; margin: 0 auto; background: #ffffff; border: 1px solid #e4e7ec; border-radius: 0.75rem; padding: 1.5rem;">
                <h1 style="margin: 0 0 0.5rem; font-size: 1.25rem;">No se pudo guardar la tipología</h1>
                <p style="margin: 0 0 1.5rem; color: #475467;">{$safe}</p>
                <a href="{$back}" style="display: inline-block; background: #465fff; color: #ffffff; border-radius: 0.5rem; padding: 0.625rem 1.25rem; font-size: 0.875rem; text-decoration: none;">Volver</a>
            </main>
        </body>
        </html>
        HTML;
    }

    /**
     * Los estados publicados por la pantalla.
     *
     * @return array<int, array{value: string, label: string}>
     */
    protected function statuses(): array
    {
        $statuses = [];

        foreach (self::STATUS_LABELS as $value => $label) {
            $statuses[] = ['value' => $value, 'label' => $label];
        }

        return $statuses;
    }

    /**
     * La etiqueta de un estado.
     */
    protected function statusLabel(?string $status): string
    {
        return self::STATUS_LABELS[(string) $status] ?? (string) $status;
    }
}
