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
     * Listado de las tipologias del conjunto activo.
     *
     * El listado exige `building.view` en el conjunto activo: sin el
     * permiso la respuesta es 403, nunca un listado vacio (SEG-C02).
     */
    public function index(Request $request): InertiaResponse
    {
        $this->authorizeViewAny($request);

        $apartmentTypes = ApartmentType::query()
            ->when($request->search, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            })
            ->when($request->status, function ($query, $status) {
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

        $validated = $this->validatePayload($request);

        // Una tipologia **desactivada** se crea con la puerta de desactivar:
        // crear una desactivada no es crear, es materializar un estado que
        // exige `building.delete`.
        if (($validated['status'] ?? null) === 'inactive') {
            abort_unless(
                $this->policy()->deactivate($request->user(), $this->complexId()),
                403,
                'No tienes permiso para crear tipologías desactivadas.'
            );
        }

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

                $this->authorizeStatusChange($user, $current, $validated);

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
     * Cambiar el estado exige la puerta de desactivar.
     *
     * Sin ella, `building.edit` alcanza para desactivar la tipologia
     * escribiendo `status` en la edicion, y la puerta de desactivar no
     * seria una puerta: el permiso decide, y el permiso de desactivar es el
     * de desactivar.
     */
    protected function authorizeStatusChange(User $user, ApartmentType $apartmentType, array $validated): void
    {
        $status = $validated['status'] ?? null;

        if ($status === null || $status === $apartmentType->status) {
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
            return $value;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                return $decoded;
            }

            $lines = array_values(array_filter(
                array_map('trim', preg_split('/[\r\n,]+/', $value) ?: []),
                static fn (string $line): bool => $line !== ''
            ));

            if ($lines === []) {
                return null;
            }

            $map = [];

            foreach ($lines as $line) {
                if (! preg_match('/^([^:]+):\s*(.*)$/', $line, $matches)) {
                    // Una linea sin "clave: valor": la lista es una lista.
                    return $lines;
                }

                $map[trim($matches[1])] = $this->castFeatureValue(trim($matches[2]));
            }

            return $map;
        }

        return $value;
    }

    /**
     * El valor de una caracteristica escrita como texto.
     */
    protected function castFeatureValue(string $value): bool|int|float|string
    {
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
     * La pagina de error de la puerta (422).
     *
     * El mensaje es del dominio y la pagina ofrece el camino de vuelta: el
     * actor no ve ni el error crudo de la base ni una pantalla en blanco.
     */
    protected function errorPage(string $message): string
    {
        $back = htmlspecialchars(url()->previous(), ENT_QUOTES, 'UTF-8');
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
