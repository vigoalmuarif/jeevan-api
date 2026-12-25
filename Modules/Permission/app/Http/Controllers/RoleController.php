<?php

namespace Modules\Permission\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Permission\Http\Requests\StoreRoleRequest;
use Modules\Permission\Http\Requests\UpdateRoleRequest;
use Modules\Permission\Services\RoleService;
use Modules\Permission\Transformers\RoleResource;

class RoleController extends BaseController
{
    public function __construct(
        private readonly RoleService $roleService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $nestedFilters = is_array($request->input('filter')) ? $request->input('filter') : [];
        $filters = array_merge(
            $request->only(['search', 'is_default', 'sort', 'per_page']),
            array_intersect_key($nestedFilters, array_flip(['search', 'is_default']))
        );

        $paginator = $this->roleService->paginate($filters);

        return response()->json([
            'success' => true,
            'data' => RoleResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, int $role): JsonResponse
    {
        $model = $this->roleService->findOrFail($role);

        return $this->success(
            RoleResource::make($model)->resolve($request)
        );
    }

    public function store(StoreRoleRequest $request): JsonResponse
    {
        $model = $this->roleService->create($request->validated());

        return $this->created(
            RoleResource::make($model)->resolve($request),
            'Role baru berhasil dibuat.'
        );
    }

    public function update(UpdateRoleRequest $request, int $role): JsonResponse
    {
        $model = $this->roleService->update($role, $request->validated());

        return $this->success(
            RoleResource::make($model)->resolve($request),
            'Role berhasil diperbarui.'
        );
    }

    public function duplicate(Request $request, int $role): JsonResponse
    {
        $model = $this->roleService->duplicate($role);

        return $this->created(
            RoleResource::make($model)->resolve($request),
            'Role berhasil diduplikasi.'
        );
    }

    public function destroy(int $role): JsonResponse
    {
        $this->roleService->delete($role);

        return $this->noContent();
    }
}
