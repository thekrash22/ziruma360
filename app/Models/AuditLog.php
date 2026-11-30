<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\JsonEncodingException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Registro de auditoría (spec §1.6).
 *
 * RN-C04: todo cambio de políticas queda auditado (quién, cuándo, valor
 * anterior y nuevo) y no reescribe registros históricos.
 *
 * El conjunto del registro es el del modelo auditado, no el contexto de
 * sesión: la auditoría no puede depender de la superficie por la que entró la
 * escritura.
 *
 * La traza se escribe de forma directa (spec S107): es el camino caliente de
 * toda escritura auditada, así que no paga la hidratación de un modelo
 * Eloquent, ni el ciclo de eventos, ni el doble trabajo de los casts. El
 * actor y el request se resuelven una sola vez por traza.
 */
class AuditLog extends Model
{
    use HasFactory;

    /**
     * The format of the dates of the trail (the one the model uses).
     */
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    protected $fillable = [
        'residential_complex_id',
        'actor_user_id',
        'action',
        'entity_type',
        'entity_id',
        'before_data',
        'after_data',
        'occurred_at',
        'correlation_id',
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'before_data' => 'array',
        'after_data' => 'array',
        'occurred_at' => 'datetime',
    ];

    /**
     * Get the actor (user who performed the action).
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * Get the complex this log belongs to.
     */
    public function residentialComplex(): BelongsTo
    {
        return $this->belongsTo(ResidentialComplex::class);
    }

    /**
     * Log an entity creation.
     */
    public static function logCreated(
        string $entityType,
        mixed $entityId,
        array $data,
        ?int $actorId = null,
        ?int $complexId = null
    ): self {
        return self::createLog('created', $entityType, $entityId, null, $data, $actorId, $complexId);
    }

    /**
     * Log an entity update.
     */
    public static function logUpdated(
        string $entityType,
        mixed $entityId,
        array $before,
        array $after,
        ?int $actorId = null,
        ?int $complexId = null
    ): self {
        return self::createLog('updated', $entityType, $entityId, $before, $after, $actorId, $complexId);
    }

    /**
     * Log an entity deletion.
     */
    public static function logDeleted(
        string $entityType,
        mixed $entityId,
        array $data,
        ?int $actorId = null,
        ?int $complexId = null
    ): self {
        return self::createLog('deleted', $entityType, $entityId, $data, null, $actorId, $complexId);
    }

    /**
     * Internal method to create audit log entries.
     *
     * The row is written with a direct insert: the trail must not cost the
     * hydration of a model, the events of a model and the casts of a model
     * (spec S107). The snapshots arrive already structured (the audited
     * model decodes them once) and they are encoded here, once.
     *
     * The trail keeps every field of the spec §1.6: the actor, the instant,
     * the previous and the new value, the complex of the audited model and
     * the redaction of the sensitive values.
     */
    private static function createLog(
        string $action,
        string $entityType,
        mixed $entityId,
        ?array $before,
        ?array $after,
        ?int $actorId,
        ?int $complexId
    ): self {
        // The actor is resolved once per trail: the guard is asked a single
        // time who is acting.
        $actorId ??= self::resolveActorId();

        // Un registro sin conjunto no se puede auditar: se falla de forma
        // explicita en lugar de perder la traza en silencio (RN-C04). El
        // conjunto es siempre el del modelo auditado, nunca el de la sesion:
        // la auditoria no puede depender de la superficie por la que entro la
        // escritura.
        if ($complexId === null) {
            throw new LogicException('No se puede auditar un registro sin conjunto residencial.');
        }

        $now = now()->format(self::DATE_FORMAT);

        // The request is resolved once per trail: the trace reads three
        // values of it.
        $request = request();

        $attributes = [
            'residential_complex_id' => $complexId,
            'actor_user_id' => $actorId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => (string) $entityId,
            'before_data' => $before === null ? null : self::encodeSnapshot('before_data', $before),
            'after_data' => $after === null ? null : self::encodeSnapshot('after_data', $after),
            'occurred_at' => $now,
            'correlation_id' => $request->header('X-Correlation-Id'),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $id = DB::table('audit_logs')->insertGetId($attributes, 'id');

        // The model is returned without a round trip to the database: the
        // values written are the values of the row.
        $log = new self;
        $log->setRawAttributes(['id' => $id] + $attributes, true);
        $log->exists = true;
        $log->wasRecentlyCreated = true;

        return $log;
    }

    /**
     * The actor of the trail.
     *
     * The guard is asked once: resolving the actor twice paid the same
     * answer twice (spec S107).
     */
    private static function resolveActorId(): ?int
    {
        $actorId = auth()->id();

        return $actorId === null ? null : (int) $actorId;
    }

    /**
     * Encodes a snapshot for the database.
     *
     * The encoding is the one of the model cast (JSON without options), so
     * the row written is the row the model would have written.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private static function encodeSnapshot(string $key, array $snapshot): string
    {
        $encoded = Json::encode($snapshot);

        if ($encoded === false) {
            throw JsonEncodingException::forAttribute(
                new self,
                $key,
                json_last_error_msg()
            );
        }

        return $encoded;
    }
}
