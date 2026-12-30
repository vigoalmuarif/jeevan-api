<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Sales\Http\Requests\StoreTableWaitlistRequest;
use Modules\Sales\Http\Requests\UpdateTableWaitlistRequest;
use Modules\Sales\Services\TableWaitlistService;
use Modules\Sales\Transformers\TableWaitlistResource;

class TableWaitlistController extends Controller
{
    public function __construct(
        private readonly TableWaitlistService $waitlistService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $params = $request->all();
        $rows = $this->waitlistService->list($params);

        return response()->json([
            'data' => TableWaitlistResource::collection($rows)->resolve(),
            'summary' => $this->waitlistService->summary($params),
        ]);
    }

    public function store(StoreTableWaitlistRequest $request): JsonResponse
    {
        $entry = $this->waitlistService->create($request->validated());

        return response()->json([
            'data' => (new TableWaitlistResource($entry))->resolve(),
            'message' => 'Tamu berhasil ditambahkan ke daftar tunggu.',
        ], 201);
    }

    public function update(UpdateTableWaitlistRequest $request, int $waitlist): JsonResponse
    {
        $updated = $this->waitlistService->update($waitlist, $request->validated());

        return response()->json([
            'data' => (new TableWaitlistResource($updated))->resolve(),
            'message' => 'Data daftar tunggu berhasil diperbarui.',
        ]);
    }

    public function updateStatus(Request $request, int $waitlist): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:notified,cancelled,no_show'],
        ]);

        $updated = $this->waitlistService->updateStatus($waitlist, (string) $validated['status']);

        return response()->json([
            'data' => (new TableWaitlistResource($updated))->resolve(),
            'message' => 'Status daftar tunggu berhasil diperbarui.',
        ]);
    }

    public function seat(Request $request, int $waitlist): JsonResponse
    {
        $validated = $request->validate([
            'dining_table_id' => ['required', 'integer'],
        ]);

        $updated = $this->waitlistService->seat($waitlist, (int) $validated['dining_table_id']);

        return response()->json([
            'data' => (new TableWaitlistResource($updated))->resolve(),
            'message' => 'Tamu daftar tunggu berhasil didudukkan ke meja.',
        ]);
    }
}
