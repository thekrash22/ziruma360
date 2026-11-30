<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The audit trail of a complex (specs S100, S101 and S102).
 *
 * The trail is filtered explicitly by `residential_complex_id`: the record
 * does not depend on a global scope, so the complex of a listing is always
 * the active one and a trail of another complex is never listed.
 *
 * The service is the single place that builds the query: the API and the web
 * screen filter the trail exactly the same way.
 */
final class AuditTrail
{
    /**
     * The actions the trail records.
     *
     * @var list<string>
     */
    public const ACTIONS = ['created', 'updated', 'deleted'];

    /**
     * The maximum number of rows an export can hold (spec S109).
     *
     * The export is bounded: a bigger set of records is not written to a
     * file, the answer explains that the filters have to be narrowed.
     */
    public const EXPORT_LIMIT = 10000;

    /**
     * The message of an export that exceeds the limit (spec S109).
     *
     * The export is never truncated in silence: the actor is told that the
     * filters have to be narrowed.
     */
    public const EXPORT_LIMIT_MESSAGE = 'El conjunto filtrado supera el tope de '.self::EXPORT_LIMIT.' registros del export. Acota los filtros (rango de fechas, entidad o actor) para exportar menos filas.';

    /**
     * The columns of the exported file (specs S109 and S121).
     *
     * They are the columns of the listing: the actor is exposed by id and
     * name, never by email (the trail does not publish contact data).
     *
     * The snapshot is not published: the file holds one column of summary
     * (`changes`) with the names of the attributes of the change, never
     * their values (spec S121).
     *
     * @var list<string>
     */
    public const EXPORT_COLUMNS = [
        'id',
        'occurred_at',
        'action',
        'entity_type',
        'entity_id',
        'correlation_id',
        'actor_id',
        'actor_name',
        'changes',
    ];

    /**
     * The characters that make a spreadsheet read a cell as a formula.
     *
     * A value of the trail can be written by an actor (a name, a note) and
     * the file leaves the system: a cell that starts with one of these
     * characters would be executed by the spreadsheet that opens it.
     */
    private const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * The trail of a complex, narrowed by the filters.
     *
     * @param  int|null  $complexId  the complex of the trail
     * @param  string|null  $action  `created`, `updated` or `deleted`
     * @param  string|null  $entityType  the class of the audited record
     * @param  string|null  $entityId  the id of the audited record
     * @param  int|null  $actorUserId  the id of the actor of the record
     */
    public static function query(
        int $complexId,
        ?string $action = null,
        ?string $entityType = null,
        ?string $entityId = null,
        ?Carbon $from = null,
        ?Carbon $to = null,
        ?int $actorUserId = null,
    ): Builder {
        $query = AuditLog::query()->where('residential_complex_id', $complexId);

        if ($action !== null && $action !== '') {
            $query->where('action', $action);
        }

        if ($entityType !== null && $entityType !== '') {
            $query->where('entity_type', $entityType);
        }

        if ($entityId !== null && $entityId !== '') {
            $query->where('entity_id', $entityId);
        }

        if ($from !== null) {
            $query->where('occurred_at', '>=', $from);
        }

        if ($to !== null) {
            $query->where('occurred_at', '<=', $to);
        }

        if ($actorUserId !== null) {
            $query->where('actor_user_id', $actorUserId);
        }

        return $query;
    }

    /**
     * The trail of a complex, in descending order by moment.
     *
     * The id breaks the tie of two records of the same instant, so the
     * order never changes between two pages.
     */
    public static function recent(
        int $complexId,
        ?string $action = null,
        ?string $entityType = null,
        ?string $entityId = null,
        ?Carbon $from = null,
        ?Carbon $to = null,
        ?int $actorUserId = null,
    ): Builder {
        return self::query($complexId, $action, $entityType, $entityId, $from, $to, $actorUserId)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');
    }

    /**
     * The entity types the trail of a complex holds.
     *
     * The list feeds the filter of the screen: it offers the types that
     * really exist in the trail instead of a hardcoded list.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function entityTypes(int $complexId): array
    {
        return AuditLog::query()
            ->where('residential_complex_id', $complexId)
            ->distinct()
            ->orderBy('entity_type')
            ->pluck('entity_type')
            ->map(fn (string $type): array => [
                'value' => $type,
                'label' => self::entityLabel($type),
            ])
            ->all();
    }

    /**
     * The actors the trail of a complex holds.
     *
     * The list feeds the filter of the screen: it offers the actors that
     * really appear in the trail of the complex instead of a hardcoded list
     * or every account of the system. An actor of another complex never
     * appears here: the list is read from the trail of the complex.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function actors(int $complexId): array
    {
        $ids = AuditLog::query()
            ->where('residential_complex_id', $complexId)
            ->whereNotNull('actor_user_id')
            ->distinct()
            ->orderBy('actor_user_id')
            ->pluck('actor_user_id');

        if ($ids->isEmpty()) {
            return [];
        }

        $names = User::query()
            ->whereIn('id', $ids->all())
            ->pluck('name', 'id');

        return $ids->map(fn (int|string $id): array => [
            'value' => (string) $id,
            'label' => $names[$id] ?? 'Actor #'.$id,
        ])->all();
    }

    /**
     * The trail of a complex as a CSV document (spec S109).
     *
     * The export applies the same filters as the listing, so the file holds
     * exactly what the screen shows. The document has a header row and one
     * row per record, with the columns of the listing.
     *
     * The export is bounded: a set of records bigger than the limit is not
     * written to a file (the answer explains that the filters have to be
     * narrowed), so a truncated file is never delivered in silence.
     */
    public static function export(
        int $complexId,
        ?string $action = null,
        ?string $entityType = null,
        ?string $entityId = null,
        ?Carbon $from = null,
        ?Carbon $to = null,
        ?int $actorUserId = null,
    ): string {
        // The limit check and the fetch are the same statement: a count and
        // a later fetch could see different sets, and a record written
        // between them would make the file silently truncated. The export
        // asks for one row more than the limit: if that row arrives, the
        // answer is the refusal, never a truncated file.
        $records = self::recent($complexId, $action, $entityType, $entityId, $from, $to, $actorUserId)
            ->with('actor')
            ->limit(self::EXPORT_LIMIT + 1)
            ->get();

        abort_if(
            $records->count() > self::EXPORT_LIMIT,
            422,
            self::EXPORT_LIMIT_MESSAGE
        );

        $handle = fopen('php://temp', 'r+');

        fputcsv($handle, self::EXPORT_COLUMNS);

        foreach ($records as $record) {
            $row = [
                (string) $record->id,
                $record->occurred_at?->toIso8601String() ?? '',
                $record->action,
                $record->entity_type,
                $record->entity_id ?? '',
                $record->correlation_id ?? '',
                $record->actor_user_id === null ? '' : (string) $record->actor_user_id,
                $record->actor?->name ?? '',
                self::encodeSummary($record->action, $record->before_data, $record->after_data),
            ];

            fputcsv($handle, array_map(self::cell(...), $row));
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * A cell of the file, safe to open in a spreadsheet.
     *
     * A value of the trail can be written by an actor (a name, a note, a
     * correlation id) and the file leaves the system: a cell that starts
     * with the sign of a formula would be executed by the spreadsheet that
     * opens it. The value is neutralized with a quote, which the
     * spreadsheet reads as text.
     */
    private static function cell(?string $value): string
    {
        $value ??= '';

        if ($value === '') {
            return '';
        }

        if (in_array($value[0], self::FORMULA_PREFIXES, true)) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * The summary of a change, as the text of a cell of the file.
     *
     * The file never publishes the values of the snapshot (spec S121): the
     * cell holds the names of the attributes of the change and nothing
     * else.
     *
     * The names depend on the action (spec S122): a creation and a deletion
     * name every attribute of the record (the trail keeps them in
     * `after_data` and in `before_data` respectively), and an update names
     * the attributes that changed (the trail keeps them in `after_data`).
     * When the side of the action is empty, the other one is used as a
     * fallback: the summary is always the names the trail holds.
     *
     * The cell is neutralized against the injection of formulas like every
     * other cell of the file (`cell()`).
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private static function encodeSummary(string $action, ?array $before, ?array $after): string
    {
        $attributes = match ($action) {
            'deleted' => $before ?? $after,
            default => $after ?? $before,
        };

        $names = array_keys($attributes ?? []);

        // The names are sorted: the order of the keys of the snapshot is
        // not the order of the database (a `jsonb` does not keep it), and
        // the summary of the file has to be the same for the same change.
        sort($names, SORT_STRING);

        $encoded = json_encode($names, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? '[]' : $encoded;
    }

    /**
     * The label of an entity type.
     *
     * The trail stores the class of the audited record; the label is the
     * short name of that class, translated for the domains the audit
     * covers.
     */
    public static function entityLabel(string $entityType): string
    {
        $short = class_basename($entityType);

        return match ($short) {
            'ResidentialComplex' => 'Conjunto',
            'ResidentialComplexMembership' => 'Membresía',
            'MembershipRole' => 'Asignación de rol',
            'Role' => 'Rol',
            'RolePermission' => 'Permiso de rol',
            'BuildingFloor' => 'Piso',
            'Building' => 'Edificio',
            'Person' => 'Persona',
            'PropertyUnit' => 'Unidad',
            'PropertyUnitOwnership' => 'Titularidad',
            'PropertyUnitAuthorization' => 'Autorización de unidad',
            'PropertyUnitRelation' => 'Relación de unidades',
            'UnitOccupancy' => 'Ocupación',
            'UnitLease' => 'Arrendamiento',
            'Employment' => 'Empleo',
            'CommonArea' => 'Área común',
            'CommonPropertyExclusiveUseAssignment' => 'Uso exclusivo',
            'Apartment' => 'Apartamento',
            'ResidentialComplexModule' => 'Modulo del conjunto',
            'ApartmentType' => 'Tipo de apartamento',
            'ParkingFacility' => 'Instalación de parqueo',
            'ParkingSpace' => 'Unidad de parqueo',
            default => $short,
        };
    }

    /**
     * The label of an action.
     */
    public static function actionLabel(string $action): string
    {
        return match ($action) {
            'created' => 'Creado',
            'updated' => 'Actualizado',
            'deleted' => 'Eliminado',
            default => $action,
        };
    }

    /**
     * The actions of the trail, with their label.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function actions(): array
    {
        return array_map(
            static fn (string $action): array => [
                'value' => $action,
                'label' => self::actionLabel($action),
            ],
            self::ACTIONS
        );
    }
}
