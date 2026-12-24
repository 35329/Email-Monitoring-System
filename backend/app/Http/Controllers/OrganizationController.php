<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Models\Organization;
use App\Support\Access;
use App\Support\ApiException;
use App\Support\Audit;
use App\Support\Listing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrganizationController
{
    private function query(Access $access): Builder
    {
        // Counts include only projects this user can see.
        $visible = fn ($q) => $access->scope($q->getQuery(), 'projects.id');
        $query = Organization::query()->withCount(['projects' => $visible, 'emailAccounts' => fn ($q) => $access->scope($q->getQuery(), 'email_accounts.project_id')]);
        $access->scopeOrganizations($query->getQuery(), 'organizations.id');

        return $query;
    }

    private function find(Access $access, int $id): Organization
    {
        return $this->query($access)->whereKey($id)->firstOrFail();
    }

    public function index(Request $request): array
    {
        $access = Access::of($request->user());
        $query = $this->query($access);
        if ($q = $request->query('q')) {
            $query->where('name', 'like', Listing::like((string) $q));
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        return Listing::page($request, $query, ['name' => 'name', 'created_at' => 'created_at', 'status' => 'status'], '-created_at', Present::organization(...));
    }

    public function show(Request $request, int $id): array
    {
        return Present::organization($this->find(Access::of($request->user()), $id));
    }

    private function validated(Request $request, ?int $id = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('organizations', 'name')->ignore($id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $access = Access::of($request->user());
        $access->requireSuper();
        $org = Organization::create($this->validated($request));
        Audit::log($request, 'organization.created', $org, ['name' => $org->name]);

        return response()->json(Present::organization($this->find($access, $org->id)), 201);
    }

    public function update(Request $request, int $id): array
    {
        $access = Access::of($request->user());
        $org = $this->find($access, $id);
        $access->requireSuper();
        $org->update($this->validated($request, $id));
        Audit::log($request, 'organization.updated', $org, ['changed' => array_keys($org->getChanges())]);

        return Present::organization($this->find($access, $id));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $access = Access::of($request->user());
        $org = $this->find($access, $id);
        $access->requireSuper();
        if ($org->projects()->exists()) {
            throw ApiException::conflict('has_projects', 'Delete or move its projects first, or set the organization to inactive.');
        }
        $org->delete();
        Audit::log($request, 'organization.deleted', $org, ['name' => $org->name]);

        return response()->json(null, 204);
    }
}
