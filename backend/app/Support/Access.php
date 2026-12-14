<?php

namespace App\Support;

use App\Models\Membership;
use App\Models\Project;
use App\Models\User;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * What a signed-in user may see and change. Every query for scoped data goes through
 * scope()/projectIds(), so visibility is decided in SQL, never by filtering after the fact.
 * Out-of-scope rows are reported as 404 (never "exists but forbidden").
 */
final class Access
{
    /** @var Collection<int, Membership> */
    private Collection $memberships;

    private ?array $projectIdsCache = null;

    public function __construct(public readonly User $user)
    {
        $this->memberships = $user->is_super_admin ? collect() : $user->memberships()->get();
    }

    public static function of(User $user): self
    {
        return new self($user);
    }

    public function isSuper(): bool
    {
        return $this->user->is_super_admin;
    }

    /** Visible project IDs, or null for "all" (super admin). */
    public function projectIds(): ?array
    {
        if ($this->isSuper()) {
            return null;
        }
        if ($this->projectIdsCache === null) {
            $orgIds = $this->memberships->whereNotNull('organization_id')->pluck('organization_id')->all();
            $direct = $this->memberships->whereNotNull('project_id')->pluck('project_id')->all();
            $viaOrg = $orgIds ? Project::whereIn('organization_id', $orgIds)->pluck('id')->all() : [];
            $this->projectIdsCache = array_values(array_unique(array_map('intval', array_merge($direct, $viaOrg))));
        }

        return $this->projectIdsCache;
    }

    /** Visible organization IDs, or null for "all". */
    public function organizationIds(): ?array
    {
        if ($this->isSuper()) {
            return null;
        }
        $ids = $this->projectIds();
        $viaProjects = $ids ? Project::whereIn('id', $ids)->distinct()->pluck('organization_id')->all() : [];
        $direct = $this->memberships->whereNotNull('organization_id')->pluck('organization_id')->all();

        return array_values(array_unique(array_merge($direct, $viaProjects)));
    }

    /** Restrict a query to visible projects through the given column. */
    public function scope(QueryBuilder $query, string $column = 'project_id'): QueryBuilder
    {
        $ids = $this->projectIds();

        return $ids === null ? $query : $query->whereIn($column, $ids ?: [0]);
    }

    public function scopeOrganizations(QueryBuilder $query, string $column = 'id'): QueryBuilder
    {
        $ids = $this->organizationIds();

        return $ids === null ? $query : $query->whereIn($column, $ids ?: [0]);
    }

    public function canSeeProject(int $projectId): bool
    {
        $ids = $this->projectIds();

        return $ids === null || in_array($projectId, $ids, true);
    }

    /** Highest role on a project: super_admin, org_admin, project_admin, viewer, or null. */
    public function roleFor(Project $project): ?string
    {
        if ($this->isSuper()) {
            return 'super_admin';
        }
        $best = null;
        foreach ($this->memberships as $m) {
            $applies = ($m->project_id !== null && (int) $m->project_id === (int) $project->id)
                || ($m->organization_id !== null && (int) $m->organization_id === (int) $project->organization_id);
            if ($applies && ($best === null || Membership::RANK[$m->role] > Membership::RANK[$best])) {
                $best = $m->role;
            }
        }

        return $best;
    }

    public function isOrgAdmin(int $organizationId): bool
    {
        return $this->isSuper() || $this->memberships->contains(
            fn (Membership $m) => $m->role === 'org_admin' && (int) $m->organization_id === $organizationId,
        );
    }

    /** Organizations this user administers (null = all). */
    public function adminOrganizationIds(): ?array
    {
        return $this->isSuper() ? null
            : $this->memberships->where('role', 'org_admin')->pluck('organization_id')->filter()->values()->all();
    }

    /**
     * Throws 404 when the project is not visible and 403 when it is visible but the role is
     * below $minRole (project_admin or org_admin).
     */
    public function require(Project $project, string $minRole): void
    {
        $role = $this->roleFor($project);
        if ($role === null) {
            throw ApiException::notFound();
        }
        if ($role !== 'super_admin' && Membership::RANK[$role] < Membership::RANK[$minRole]) {
            throw ApiException::forbidden();
        }
    }

    public function requireSuper(): void
    {
        if (! $this->isSuper()) {
            throw ApiException::forbidden('Only a super admin can do this.');
        }
    }
}
