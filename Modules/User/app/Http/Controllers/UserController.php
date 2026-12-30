<?php

namespace Modules\User\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\User\Http\Requests\ResetPasswordRequest;
use Modules\User\Http\Requests\StoreUserRequest;
use Modules\User\Http\Requests\UpdateUserPosPinRequest;
use Modules\User\Http\Requests\UpdateUserRequest;
use Modules\User\Services\UserService;
use Modules\User\Transformers\UserResource;

class UserController extends BaseController
{
    public function __construct(
        private readonly UserService $userService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $nestedFilters = is_array($request->input('filter')) ? $request->input('filter') : [];
        $filters = array_merge(
            $request->only(['search', 'is_active', 'role', 'branch_id', 'sort', 'per_page']),
            array_intersect_key($nestedFilters, array_flip(['search', 'is_active', 'role', 'branch_id']))
        );

        $paginator = $this->userService->list($filters);

        return response()->json([
            'success' => true,
            'data' => UserResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'quota' => $this->userService->quotaSummary(),
            ],
        ]);
    }

    public function roleOptions(): JsonResponse
    {
        return $this->success($this->userService->roleOptions());
    }

    public function show(Request $request, int $user): JsonResponse
    {
        $model = $this->userService->findOrFail($user);

        return $this->success(
            UserResource::make($model)->resolve($request)
        );
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $model = $this->userService->create($request->validated());

        return $this->created(
            UserResource::make($model)->resolve($request),
            'Staf berhasil ditambahkan.'
        );
    }

    public function update(UpdateUserRequest $request, int $user): JsonResponse
    {
        $model = $this->userService->update($user, $request->validated());

        return $this->success(
            UserResource::make($model)->resolve($request),
            'Data staf berhasil diperbarui.'
        );
    }

    public function destroy(int $user): JsonResponse
    {
        $this->userService->delete($user);

        return $this->noContent();
    }

    public function resetPassword(ResetPasswordRequest $request, int $user): JsonResponse
    {
        $this->userService->resetPassword($user, (string) $request->validated('password'));

        return $this->success(null, 'Password staf berhasil direset.');
    }

    public function forceLogout(Request $request, int $user): JsonResponse
    {
        $model = $this->userService->forceLogout($user);

        return $this->success(
            UserResource::make($model)->resolve($request),
            'Sesi aktif staf berhasil diputus.'
        );
    }

    public function updatePosPin(UpdateUserPosPinRequest $request, int $user): JsonResponse
    {
        $model = $this->userService->updatePosPin($user, $request->validated());

        return $this->success(
            UserResource::make($model)->resolve($request),
            $model->pos_pin_enabled
                ? 'PIN POS staf berhasil diaktifkan.'
                : 'PIN POS staf berhasil dinonaktifkan.'
        );
    }
}
