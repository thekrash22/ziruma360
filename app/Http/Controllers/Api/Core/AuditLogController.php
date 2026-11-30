<?php

namespace App\Http\Controllers\Api\Core;

use App\Http\Requests\Core\IndexAuditLogRequest;
use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Services\AuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Audit trail of the complex (specs S100 and S101).
 *
 * The surface is `GET /api/v1/core/audit-logs` and `GET
 * /api/v1/core/audit-logs/export` and it is read only: there is no route
 * to change or delete a trail (RN-C04: the history is not rewritten).
 *
 * The export returns the filtered trail of the active complex as a CSV
 * file. It applies the same filters as the listing (the actor included) and
 * it is bounded: a set of records bigger than the limit is not written to a
 * file, the answer explains that the filters have to be narrowed.
 *
 * The trail is filtered explicitly by `residential_complex_id`: the record
 * does not depend on a global scope, so the complex of the listing is
 * always the active one and a trail of another complex is never listed.
 *
 * Reading it requires `complex.view_audit` inside the complex: without it
 * the answer is 403, never an empty list.
 */
class AuditLogController extends CoreController
{
    /**
     * The trail of the active complex (S100).
     */
    public function index(IndexAuditLogRequest $request): AnonymousResourceCollection
    {
        $complexId = $this->complexId($request);

        $this->authorizeReading($request, $complexId);

        $logs = AuditTrail::recent(
            $complexId,
            $request->action(),
            $request->entityType(),
            $request->entityId(),
            $request->fromDate(),
            $request->toDate(),
            $request->actorUserId(),
        )
            ->with('actor')
            ->paginate($request->perPage())
            ->withQueryString();

        return AuditLogResource::collection($logs);
    }

    /**
     * The trail of the active complex as a CSV file (S109).
     *
     * The file holds the filtered trail: the same filters as the listing,
     * the actor included. It is bounded to ten thousand rows: a bigger set
     * answers 422 and asks for narrower filters, so a truncated file is
     * never delivered in silence.
     */
    public function export(IndexAuditLogRequest $request): Response
    {
        $complexId = $this->complexId($request);

        $this->authorizeReading($request, $complexId);

        $csv = AuditTrail::export(
            $complexId,
            $request->action(),
            $request->entityType(),
            $request->entityId(),
            $request->fromDate(),
            $request->toDate(),
            $request->actorUserId(),
        );

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="audit-logs-'.$complexId.'-'.now()->format('Ymd-His').'.csv"',
        ]);
    }

    /**
     * One record of the trail of the active complex (S101).
     *
     * A record of another complex is not found (404): the surface does not
     * filter the existence of the trails of other complexes.
     */
    public function show(Request $request, int $auditLog): JsonResponse
    {
        $complexId = $this->complexId($request);

        $this->authorizeReading($request, $complexId);

        $log = AuditLog::query()
            ->where('residential_complex_id', $complexId)
            ->with('actor')
            ->find($auditLog);

        abort_if($log === null, 404, 'Registro de auditoría no encontrado.');

        return (new AuditLogResource($log))->response();
    }

    /**
     * The door of the surface: `complex.view_audit` in the active complex.
     */
    protected function authorizeReading(Request $request, int $complexId): void
    {
        abort_unless(
            Gate::allows('viewAny', [AuditLog::class, $complexId]),
            403,
            'No tienes permiso para consultar la auditoría del conjunto.'
        );
    }
}
