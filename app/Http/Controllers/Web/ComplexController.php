<?php

namespace App\Http\Controllers\Web;

use App\Actions\Complex\SelectActiveComplex;
use App\Enums\ComplexModule;
use App\Enums\ResidentialComplexStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreResidentialComplexRequest;
use App\Models\ResidentialComplex;
use App\Models\ResidentialComplexMembership;
use App\Models\ResidentialComplexModule;
use App\Models\Role;
use App\Services\ComplexCatalog;
use App\Services\ComplexContext;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * La UI del tenant root (spec S94): el conjunto tiene nombre propio en la
 * web (`/complexes`) y el actor elige de forma explicita con que conjunto
 * trabaja.
 *
 * El conjunto activo se resuelve en el servidor, contra las membresias
 * activas del actor; nunca se toma del cliente. Un conjunto ajeno no se
 * resuelve (404) y no se filtra su existencia (ACE-C01).
 *
 * La eleccion del conjunto activo no se reimplementa aqui: la hace la
 * accion `SelectActiveComplex`, la misma que usa la API.
 */
class ComplexController extends Controller
{
    public function __construct(private readonly SelectActiveComplex $selectActiveComplex) {}

    /**
     * Listado de los conjuntos del actor.
     *
     * Marca el conjunto activo y ofrece el selector cuando el actor tiene
     * mas de uno. Un actor sin conjuntos ve el estado "todavia no tenes
     * conjuntos" (y el alta, si tiene permiso), no una tabla vacia sin
     * explicacion.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        $complexes = ComplexCatalog::catalog($user);

        return Inertia::render('Complexes/Index', [
            'complexes' => $complexes,
            'activeComplexUuid' => ComplexContext::getCurrentComplex()?->uuid,
            'selectionRequired' => (bool) $request->session()->get('complex_selection_required', false),
            'canSelect' => count($complexes) > 1,
            'canCreate' => Gate::allows('create', ResidentialComplex::class),
        ]);
    }

    /**
     * Formulario de alta.
     *
     * El alta es un permiso de plataforma (`complex.create`): el resto de
     * los miembros recibe 403.
     */
    public function create(): Response
    {
        abort_unless(
            Gate::allows('create', ResidentialComplex::class),
            403,
            'No tienes permiso para crear conjuntos.'
        );

        return Inertia::render('Complexes/Create', [
            'defaults' => [
                'country_code' => 'CO',
                'timezone' => 'America/Bogota',
                'currency_code' => 'COP',
            ],
        ]);
    }

    /**
     * Alta de un conjunto: nace siempre en borrador.
     *
     * La puerta es la del permiso de plataforma (`complex.create`), la misma
     * que exige la API.
     */
    public function store(StoreResidentialComplexRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $validated['country_code'] = $validated['country_code'] ?? 'CO';
        $validated['timezone'] = $validated['timezone'] ?? 'America/Bogota';
        $validated['currency_code'] = $validated['currency_code'] ?? 'COP';
        $validated['status'] = ResidentialComplexStatus::DRAFT;

        $complex = ResidentialComplex::create($validated);

        return redirect()
            ->route('complexes.show', $complex->uuid)
            ->with('success', 'Conjunto creado exitosamente.');
    }

    /**
     * Ficha del conjunto: identidad, estado, modulos del catalogo con su
     * estado, roles del catalogo y miembros del conjunto.
     */
    public function show(Request $request, string $complex): Response
    {
        $model = $this->resolve($complex);

        // Un conjunto fuera del alcance del actor no se resuelve: 404, sin
        // filtrar su existencia.
        abort_unless(Gate::allows('view', $model), 404, 'Conjunto no encontrado.');

        return Inertia::render('Complexes/Show', [
            'complex' => $this->identity($model),
            // Todo el catalogo con su estado: el detalle muestra tambien los
            // modulos deshabilitados (spec S110).
            'modules' => $this->moduleCatalog($model),
            // La puerta de escritura del conjunto: sin ella no se habilita ni
            // se deshabilita ningun modulo.
            'canManageModules' => Gate::allows('updateSettings', $model),
            'roles' => $this->roles($model),
            'members' => $this->members($model),
        ]);
    }

    /**
     * Habilita o deshabilita un modulo opcional del conjunto (spec S110).
     *
     * La puerta es la de escritura del conjunto (`complex.manage_settings`,
     * la policy `updateSettings`): sin ella la respuesta es 403.
     *
     * El conjunto se resuelve como en las demas rutas de conjuntos: el
     * actor tiene que pertenecer a el o ser administrador de plataforma; un
     * conjunto ajeno (o un actor sin conjunto) responde 404, sin filtrar su
     * existencia.
     *
     * Un `module_key` que no esta en el catalogo no existe: responde 404.
     * Un modulo de nucleo esta siempre habilitado: su estado no se cambia.
     *
     * Si el conjunto no tiene fila para ese modulo, la accion la crea con
     * el estado pedido: un conjunto puede habilitar un modulo que todavia
     * no tiene.
     */
    public function toggleModule(Request $request, string $complex, string $module): RedirectResponse
    {
        $model = $this->resolve($complex);

        // Un conjunto fuera del alcance del actor no se resuelve: 404.
        abort_unless(Gate::allows('view', $model), 404, 'Conjunto no encontrado.');

        abort_unless(
            Gate::allows('updateSettings', $model),
            403,
            'No tienes permiso para gestionar la configuracion del conjunto.'
        );

        $catalog = ComplexModule::tryFrom($module);

        // No se inventa un modulo: una clave que no esta en el catalogo no
        // existe.
        abort_if($catalog === null, 404, 'Modulo no encontrado.');

        // Los modulos de nucleo estan siempre habilitados.
        abort_if($catalog->isCore(), 422, 'Los modulos de nucleo estan siempre habilitados.');

        $row = $model->modules()->where('module_key', $catalog->value)->first();

        // El estado pedido es explicito; si no viene, la accion alterna el
        // estado actual. Un valor que no es un booleano se rechaza (no se
        // coerciona): un `enabled=tru` deshabilitaria el modulo por error y
        // la accion responderia que todo fue bien.
        if ($request->has('enabled')) {
            $validated = $request->validate([
                'enabled' => [
                    'required',
                    function (string $attribute, mixed $value, Closure $fail): void {
                        if (self::booleanState($value) === null) {
                            $fail('El estado del modulo debe ser un booleano (1, 0, true, false, on, off).');
                        }
                    },
                ],
            ]);

            $enabled = self::booleanState($validated['enabled']);
        } else {
            $enabled = ! ($row?->enabled ?? false);
        }

        if ($row === null) {
            $model->modules()->create([
                'module_key' => $catalog->value,
                'enabled' => $enabled,
                'settings' => $enabled ? $catalog->defaultSettings() : null,
            ]);
        } else {
            // Un modulo que se habilita tiene su configuracion por defecto:
            // la fila que sembro el observer nace sin configuracion, y un
            // modulo habilitado sin configurar no es lo mismo que uno
            // recien creado.
            $row->update([
                'enabled' => $enabled,
                'settings' => $enabled
                    ? array_merge($catalog->defaultSettings(), $row->settings ?? [])
                    : $row->settings,
            ]);
        }

        return redirect()
            ->route('complexes.show', $model->uuid)
            ->with('success', $enabled ? 'Modulo habilitado.' : 'Modulo deshabilitado.');
    }

    /**
     * Elige el conjunto activo del actor (spec S93).
     *
     * La eleccion la hace `SelectActiveComplex`, la misma accion que usa la
     * API: solo se puede elegir un conjunto del que el actor es miembro
     * activo y un conjunto ajeno o sin membresia activa responde 404.
     *
     * Al terminar, el actor vuelve a la pantalla desde la que eligio.
     */
    public function select(Request $request, string $complex): RedirectResponse
    {
        $user = $request->user();

        $model = $this->selectActiveComplex->select($user, $complex);

        $target = $this->redirectTarget($request, $model);

        // La eleccion ya se hizo: el destino pendiente se consume.
        $request->session()->forget('url.intended');

        return redirect()
            ->to($target)
            ->with('success', 'Conjunto activo actualizado.');
    }

    /**
     * El estado de un modulo como booleano, o null si no lo es.
     *
     * Acepta el booleano de verdad (`true`/`false`), el `1`/`0` y las
     * formas de texto que usan los formularios (`true`, `false`, `on`,
     * `off`). Un valor que no es ninguno de esos es null: no se coerciona
     * a falso, porque eso deshabilitaria el modulo por error.
     */
    private static function booleanState(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));

            if (in_array($normalized, ['1', 'true', 'on'], true)) {
                return true;
            }

            if (in_array($normalized, ['0', 'false', 'off'], true)) {
                return false;
            }
        }

        return null;
    }

    /**
     * Conjunto resuelto por su uuid.
     *
     * Un identificador que no es un uuid no puede existir: se responde 404
     * en vez de dejar que PostgreSQL rechace la consulta con un error de
     * tipo (500).
     */
    private function resolve(string $uuid): ResidentialComplex
    {
        if (! Str::isUuid($uuid)) {
            abort(404, 'Conjunto no encontrado.');
        }

        $complex = ResidentialComplex::query()->where('uuid', $uuid)->first();

        abort_if(! $complex instanceof ResidentialComplex, 404, 'Conjunto no encontrado.');

        return $complex;
    }

    /**
     * Identidad del conjunto.
     *
     * Los datos de gobierno (`legal_identifier`) solo se exponen a quien
     * administra la configuracion del conjunto o a la plataforma.
     *
     * @return array<string, mixed>
     */
    private function identity(ResidentialComplex $complex): array
    {
        $identity = [
            'uuid' => $complex->uuid,
            'name' => $complex->name,
            'code' => $complex->code,
            'address' => $complex->address,
            'city' => $complex->city,
            'state' => $complex->state,
            'country_code' => $complex->country_code,
            'timezone' => $complex->timezone,
            'currency_code' => $complex->currency_code,
            'status' => $complex->status->value,
            'status_label' => $complex->status->label(),
            'created_at' => $complex->created_at?->toIso8601String(),
            'updated_at' => $complex->updated_at?->toIso8601String(),
        ];

        if (Gate::allows('viewGovernance', $complex)) {
            $identity['legal_identifier'] = $complex->legal_identifier;
        }

        return $identity;
    }

    /**
     * Catalogo completo de modulos con su estado (spec S110).
     *
     * El detalle muestra **todos** los modulos del catalogo, no solo los
     * habilitados: los de nucleo aparecen como siempre habilitados y los
     * opcionales con el estado que tiene el conjunto.
     *
     * @return list<array<string, mixed>>
     */
    private function moduleCatalog(ResidentialComplex $complex): array
    {
        $states = $complex->modules()
            ->get()
            ->keyBy(fn (ResidentialComplexModule $module): string => $module->module_key->value);

        return array_map(
            fn (ComplexModule $module): array => [
                'key' => $module->value,
                'label' => $module->label(),
                'description' => $module->description(),
                'enabled' => $module->isCore() || (bool) ($states[$module->value]?->enabled),
                'core' => $module->isCore(),
            ],
            ComplexModule::cases()
        );
    }

    /**
     * Roles del catalogo y roles propios del conjunto.
     *
     * @return list<array<string, mixed>>
     */
    private function roles(ResidentialComplex $complex): array
    {
        return Role::query()
            ->where(function ($query) use ($complex): void {
                $query->whereNull('residential_complex_id')
                    ->orWhere('residential_complex_id', $complex->id);
            })
            ->orderBy('id')
            ->get()
            ->map(fn (Role $role): array => [
                'key' => $role->key,
                'name' => $role->name,
                'is_system' => (bool) $role->is_system,
                'is_active' => (bool) $role->is_active,
                'scope' => $role->residential_complex_id === null ? 'system' : 'complex',
            ])
            ->values()
            ->all();
    }

    /**
     * Miembros del conjunto con sus roles vigentes.
     *
     * @return list<array<string, mixed>>
     */
    private function members(ResidentialComplex $complex): array
    {
        return $complex->memberships()
            ->with(['user', 'roles'])
            ->get()
            ->map(fn (ResidentialComplexMembership $membership): array => [
                'id' => $membership->id,
                'name' => $membership->user?->name,
                'email' => $membership->user?->email,
                'status' => $membership->status->value,
                'status_label' => $membership->status->label(),
                'roles' => $membership->roles
                    ->map(fn (Role $role): string => $role->name)
                    ->values()
                    ->all(),
                'joined_at' => $membership->joined_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * La pantalla a la que vuelve el actor tras elegir el conjunto.
     *
     * Prioridad: el destino explicito de la peticion (el selector de la
     * cabecera), la pantalla anterior y, en ultimo termino, la ficha del
     * conjunto. Nunca se vuelve a la propia peticion (eso seria un bucle).
     */
    private function redirectTarget(Request $request, ResidentialComplex $complex): string
    {
        $candidates = [];

        // El destino explicito de la peticion (lo manda el selector de la
        // cabecera). Vive en el cuerpo del POST: se lee de la entrada
        // completa, no solo de la query.
        $explicit = $request->input('redirect');
        if (is_string($explicit) && $explicit !== '' && ! $this->isSelectionScreen($explicit)) {
            $candidates[] = $explicit;
        }

        // La pantalla a la que el actor queria llegar: es la que el
        // middleware guardo cuando lo mando a elegir conjunto. Va **antes**
        // que la anterior, porque en el flujo real la pantalla anterior es
        // la de seleccion (el referer del POST), y volver ahi seria volver
        // al punto de partida.
        $intended = $request->session()->get('url.intended');
        if (is_string($intended) && $intended !== '') {
            $candidates[] = $intended;
        }

        $previous = url()->previous();
        if (is_string($previous) && $previous !== '' && ! $this->isSelectionScreen($previous)) {
            $candidates[] = $previous;
        }

        $current = $request->fullUrl();

        foreach ($candidates as $candidate) {
            if ($candidate === $current) {
                continue;
            }

            if ($this->isLocalUrl($candidate, $request)) {
                return $candidate;
            }
        }

        return route('complexes.show', $complex->uuid);
    }

    /**
     * La pantalla de seleccion no es un destino.
     *
     * Volver a ella seria volver al punto de partida: el actor eligio un
     * conjunto para **seguir trabajando**, no para quedarse en la pantalla
     * de eleccion.
     */
    private function isSelectionScreen(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) && rtrim($path, '/') === '/complexes';
    }

    /**
     * El destino es una URL de la propia aplicacion.
     *
     * Un destino externo (o un protocolo peligroso) no se sigue: se cae en
     * la ficha del conjunto.
     */
    private function isLocalUrl(string $url, Request $request): bool
    {
        if (str_starts_with($url, '//')) {
            return false;
        }

        if (str_starts_with($url, '/')) {
            return true;
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host)) {
            return false;
        }

        return $host === $request->getHost()
            || $host === parse_url((string) config('app.url'), PHP_URL_HOST);
    }
}
