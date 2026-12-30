<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Sales\Http\Requests\StoreTableReservationRequest;
use Modules\Sales\Http\Requests\UpdateTableReservationRequest;
use Modules\Sales\Services\TableReservationService;
use Modules\Sales\Transformers\TableReservationResource;

class TableReservationController extends Controller
{
    public function __construct(
        private readonly TableReservationService $reservationService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $params = $request->all();
        $paginator = $this->reservationService->list($params);

        return response()->json([
            'data' => TableReservationResource::collection($paginator->getCollection())->resolve(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'summary' => $this->reservationService->summary($params),
        ]);
    }

    public function store(StoreTableReservationRequest $request): JsonResponse
    {
        $reservation = $this->reservationService->create($request->validated());

        return response()->json([
            'data' => (new TableReservationResource($reservation))->resolve(),
            'message' => 'Reservasi meja berhasil dibuat.',
        ], 201);
    }

    public function update(UpdateTableReservationRequest $request, int $reservation): JsonResponse
    {
        $updated = $this->reservationService->update($reservation, $request->validated());

        return response()->json([
            'data' => (new TableReservationResource($updated))->resolve(),
            'message' => 'Reservasi meja berhasil diperbarui.',
        ]);
    }

    public function updateStatus(Request $request, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:confirmed,completed,cancelled,no_show'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $this->reservationService->updateStatus(
            id: $reservation,
            newStatus: (string) $validated['status'],
            reason: isset($validated['reason']) ? (string) $validated['reason'] : null,
        );

        return response()->json([
            'data' => (new TableReservationResource($updated))->resolve(),
            'message' => 'Status reservasi berhasil diperbarui.',
        ]);
    }

    public function checkIn(Request $request, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'dining_table_id' => ['nullable', 'integer'],
        ]);

        $updated = $this->reservationService->checkIn(
            id: $reservation,
            diningTableId: isset($validated['dining_table_id']) ? (int) $validated['dining_table_id'] : null,
        );

        return response()->json([
            'data' => (new TableReservationResource($updated))->resolve(),
            'message' => 'Tamu berhasil check-in ke meja.',
        ]);
    }
}
