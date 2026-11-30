<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Core\IndexAuditLogRequest;
use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Services\AuditTrail;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Audit trail of the complex in the web UI (specs S102 and S103).
 *
 * The screen is `/auditoria` and it is read only: it lists the trail of the
 * active complex with the same filters the API exposes (action, entity,
 * actor and date range) and shows the diff of every record.
 *
 * The screen offers the export of the filtered trail as a CSV file
 * (`/auditoria/export`): the file holds what the screen shows, with the
 * same filters applied. The export is bounded to ten thousand rows: a bigger
 * set answers 422 and asks for narrower filters.
 *
 * The door is `complex.view_audit` inside the active complex: without it
 * the answer is 403, never an empty screen. The trail is filtered
 * explicitly by `residential_complex_id`, so a record of another complex is
 * never listed.
 */
class AuditLogController extends Controller
{
    /**
     * The trail of the active complex (S102).
     */
    public function index(IndexAuditLogRequest $request): Response
    {
        $complexId = (int) $request->attributes->get('complex_id');

        abort_unless(
            Gate::allows('viewAny', [AuditLog::class, $complexId]),
            403,
            'No tienes permiso para consultar la auditoría del conjunto.'
        );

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

        return Inertia::render('Auditoria/Index', [
            'logs' => [
                'data' => collect($logs->items())
                    ->map(fn (AuditLog $log): array => (new AuditLogResource($log))->toArray($request))
                    ->all(),
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'from' => $logs->firstItem(),
                'to' => $logs->lastItem(),
                'links' => $logs->linkCollection()->toArray(),
            ],
            'filters' => [
                'action' => $request->action(),
                'entity_type' => $request->entityType(),
                'entity_id' => $request->entityId(),
                'actor_user_id' => $request->actorUserId(),
                'from' => $request->validated('from'),
                'to' => $request->validated('to'),
            ],
            'actions' => AuditTrail::actions(),
            'entityTypes' => AuditTrail::entityTypes($complexId),
            'actors' => AuditTrail::actors($complexId),
        ]);
    }

    /**
     * The trail of the active complex as a CSV file (S109).
     *
     * The file holds the filtered trail: the same filters as the screen,
     * the actor included. It is bounded to ten thousand rows: a bigger set
     * answers 422 and asks for narrower filters, so a truncated file is
     * never delivered in silence.
     */
    public function export(IndexAuditLogRequest $request): HttpResponse
    {
        $complexId = (int) $request->attributes->get('complex_id');

        abort_unless(
            Gate::allows('viewAny', [AuditLog::class, $complexId]),
            403,
            'No tienes permiso para consultar la auditoría del conjunto.'
        );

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
            'Content-Disposition' => 'attachment; filename="auditoria-'.$complexId.'-'.now()->format('Ymd-His').'.csv"',
        ]);
    }
}
