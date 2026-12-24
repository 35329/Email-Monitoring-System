<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Models\Membership;
use App\Models\Project;
use App\Models\User;
use App\Support\Access;
use App\Support\ApiException;
use App\Support\Audit;
use App\Support\Listing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Super admins manage everyone. Org admins manage project admins and viewers inside the
 * organizations they administer, and nothing else. Super admins are created with
 * `php artisan ehm:create-admin`, never through the API.
 */
class UserController
{
    /** [orgIds, projectIds] the actor administers, or null for everything. */
    private function adminScope(Access $access): ?array
    {
        if ($access->isSuper()) {
            return null;
        }
        $orgIds = $access->adminOrganizationIds();
        if (! $orgIds) {
            throw ApiException::forbidden('Only administrators can manage users.');
        }

        return [$orgIds, Project::whereIn('organization_id', $orgIds)->pluck('id')->all()];
    }

    private function inScope(Membership|array $m, ?array $scope): bool
    {
        if ($scope === null) {
            return true;
        }
        [$orgIds, $projectIds] = $scope;
        $org = $m['organization_id'] ?? null;
        $project = $m['project_id'] ?? null;

        return ($org !== null && in_array((int) $org, $orgIds, true)) || ($project !== null && in_array((int) $project, $projectIds, true));
    }

    private function query(?array $scope): Builder
    {
        $query = User::query()->with(['memberships.organization:id,name', 'memberships.project:id,name']);
        if ($scope !== null) {
            [$orgIds, $projectIds] = $scope;
            $query->where('is_super_admin', false)->whereHas('memberships', fn ($m) => $m
                ->whereIn('organization_id', $orgIds ?: [0])->orWhereIn('project_id', $projectIds ?: [0]));
        }

        return $query;
    }

    public function index(Request $request): array
    {
        $query = $this->query($this->adminScope(Access::of($request->user())));
        if ($q = $request->query('q')) {
            $like = Listing::like((string) $q);
            $query->where(fn ($w) => $w->where('full_name', 'like', $like)->orWhere('email', 'like', $like));
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        return Listing::page($request, $query, ['full_name' => 'full_name', 'email' => 'email', 'created_at' => 'created_at', 'last_login_at' => 'last_login_at'], '-created_at', Present::user(...));
    }

    public function show(Request $request, int $id): array
    {
        return Present::user($this->query($this->adminScope(Access::of($request->user())))->findOrFail($id));
    }

    /** @return array{0: array, 1: array<int, array{role: string, organization_id: ?int, project_id: ?int}>} */
    private function validated(Request $request, ?array $scope, ?User $user): array
    {
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email:rfc', 'max:191', Rule::unique('users', 'email')->ignore($user?->id)],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'memberships' => ['present', 'array', 'max:50'],
            'memberships.*.role' => ['required', Rule::in(['org_admin', 'project_admin', 'viewer'])],
            'memberships.*.organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'memberships.*.project_id' => ['nullable', 'integer', 'exists:projects,id'],
        ]);
        $errors = [];
        $clean = [];
        foreach ($data['memberships'] as $i => $m) {
            $org = $m['organization_id'] ?? null;
            $project = $m['project_id'] ?? null;
            $shapeOk = match ($m['role']) {
                'org_admin' => $org !== null && $project === null,
                'project_admin' => $project !== null && $org === null,
                'viewer' => ($org === null) !== ($project === null),
            };
            if (! $shapeOk) {
                $errors["memberships.{$i}.role"] = 'Organization admins need an organization, project admins a project, viewers one of the two.';
            } elseif ($scope !== null && ($m['role'] === 'org_admin' || ! $this->inScope($m, $scope))) {
                $errors["memberships.{$i}.role"] = 'You can only give project or viewer access inside organizations you administer.';
            }
            $clean["{$m['role']}:{$org}:{$project}"] = ['role' => $m['role'], 'organization_id' => $org, 'project_id' => $project];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $data['email'] = strtolower($data['email']);

        return [$data, array_values($clean)];
    }

    public function store(Request $request): JsonResponse
    {
        $scope = $this->adminScope(Access::of($request->user()));
        [$data, $memberships] = $this->validated($request, $scope, null);
        if (! $memberships) {
            throw ValidationException::withMessages(['memberships' => 'Give the user access to at least one organization or project.']);
        }
        $user = DB::transaction(function () use ($data, $memberships) {
            $user = User::create(['full_name' => $data['full_name'], 'email' => $data['email'], 'status' => $data['status']]);
            $user->memberships()->createMany($memberships);

            return $user;
        });
        $this->sendInvite($user);
        Audit::log($request, 'user.invited', $user, ['email' => $user->email, 'memberships' => $memberships]);

        return response()->json(Present::user($this->query(null)->findOrFail($user->id)), 201);
    }

    public function update(Request $request, int $id): array
    {
        $access = Access::of($request->user());
        $scope = $this->adminScope($access);
        $user = $this->query($scope)->findOrFail($id);
        if ($user->is_super_admin && ! $access->isSuper()) {
            throw ApiException::notFound();
        }
        [$data, $memberships] = $this->validated($request, $scope, $user);
        if ($user->id === $request->user()->id && $data['status'] !== 'active') {
            throw ApiException::conflict('cannot_change_self', 'You cannot deactivate your own account.');
        }

        DB::transaction(function () use ($user, $data, $memberships, $scope) {
            $user->update(['full_name' => $data['full_name'], 'email' => $data['email'], 'status' => $data['status']]);
            // An org admin only replaces access inside their organizations; the rest is kept.
            $user->memberships()->get()->filter(fn (Membership $m) => $this->inScope($m->only(['organization_id', 'project_id']), $scope))
                ->each->delete();
            $user->memberships()->createMany($memberships);
        });
        Audit::log($request, 'user.updated', $user, ['memberships' => $memberships, 'status' => $data['status']]);

        return Present::user($this->query(null)->findOrFail($id));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $access = Access::of($request->user());
        $scope = $this->adminScope($access);
        $user = $this->query($scope)->findOrFail($id);
        if ($user->id === $request->user()->id) {
            throw ApiException::conflict('cannot_change_self', 'You cannot delete your own account.');
        }
        if ($scope !== null && $user->memberships->contains(fn (Membership $m) => ! $this->inScope($m->only(['organization_id', 'project_id']), $scope))) {
            throw ApiException::forbidden('This user also has access elsewhere. Remove their access here instead of deleting them.');
        }
        $user->delete();
        Audit::log($request, 'user.deleted', $user, ['email' => $user->email]);

        return response()->json(null, 204);
    }

    /** Emails a one-time link to set a password. The token is stored only as a hash. */
    private function sendInvite(User $user): void
    {
        $token = Password::broker()->createToken($user);
        $link = config('ehm.frontend_url').'/set-password?'.http_build_query(['token' => $token, 'email' => $user->email]);
        $hours = config('ehm.invite_hours');
        Mail::raw(
            "Hello {$user->full_name},\n\nYou have been given access to Email Health Monitor.\n"
            ."Set your password here (valid for {$hours} hours):\n\n{$link}\n\n"
            ."If you did not expect this email, you can ignore it.\n",
            fn ($m) => $m->to($user->email)->subject('Set your Email Health Monitor password'),
        );
    }
}
