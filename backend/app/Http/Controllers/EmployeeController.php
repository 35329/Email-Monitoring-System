<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Models\Employee;
use App\Models\Project;
use App\Support\Access;
use App\Support\ApiException;
use App\Support\Audit;
use App\Support\Listing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeController
{
    private function query(Access $access): Builder
    {
        $query = Employee::query()->with('project:id,name,organization_id')->withCount('emailAccounts');
        $access->scope($query->getQuery(), 'employees.project_id');

        return $query;
    }

    private function find(Access $access, int $id): Employee
    {
        return $this->query($access)->whereKey($id)->firstOrFail();
    }

    public function index(Request $request): array
    {
        $query = $this->query(Access::of($request->user()));
        if ($q = $request->query('q')) {
            $like = Listing::like((string) $q);
            $query->where(fn ($w) => $w->where('full_name', 'like', $like)->orWhere('department', 'like', $like)->orWhere('designation', 'like', $like));
        }
        foreach (['project_id', 'status'] as $filter) {
            if (($value = $request->query($filter)) !== null && $value !== '') {
                $query->where("employees.{$filter}", $value);
            }
        }

        return Listing::page($request, $query, ['full_name' => 'full_name', 'department' => 'department', 'created_at' => 'created_at', 'status' => 'status'], '-created_at', Present::employee(...));
    }

    public function show(Request $request, int $id): array
    {
        return Present::employee($this->find(Access::of($request->user()), $id));
    }

    private function validated(Request $request, Access $access): array
    {
        $data = $request->validate([
            'project_id' => ['required', 'integer'],
            'full_name' => ['required', 'string', 'max:150'],
            'department' => ['nullable', 'string', 'max:100'],
            'designation' => ['nullable', 'string', 'max:100'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);
        $project = Project::find($data['project_id']);
        $role = $project ? $access->roleFor($project) : null;
        if ($role === null || $role === 'viewer') {
            throw ValidationException::withMessages(['project_id' => 'Choose a project you manage.']);
        }

        return $data;
    }

    public function store(Request $request): JsonResponse
    {
        $access = Access::of($request->user());
        $employee = Employee::create($this->validated($request, $access));
        Audit::log($request, 'employee.created', $employee);

        return response()->json(Present::employee($this->find($access, $employee->id)), 201);
    }

    public function update(Request $request, int $id): array
    {
        $access = Access::of($request->user());
        $employee = $this->find($access, $id);
        $access->require($employee->project, 'project_admin');
        $data = $this->validated($request, $access);
        if ((int) $data['project_id'] !== $employee->project_id && $employee->email_accounts_count > 0) {
            throw ApiException::conflict('has_accounts', 'An employee with email accounts cannot move to another project.');
        }
        Employee::whereKey($id)->first()->update($data);
        Audit::log($request, 'employee.updated', $employee);

        return Present::employee($this->find($access, $id));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $access = Access::of($request->user());
        $employee = $this->find($access, $id);
        $access->require($employee->project, 'project_admin');
        if ($employee->email_accounts_count > 0) {
            throw ApiException::conflict('has_accounts', 'Delete or move this employee\'s email accounts first, or set the employee to inactive.');
        }
        Employee::whereKey($id)->delete();
        Audit::log($request, 'employee.deleted', $employee, ['full_name' => $employee->full_name]);

        return response()->json(null, 204);
    }
}
