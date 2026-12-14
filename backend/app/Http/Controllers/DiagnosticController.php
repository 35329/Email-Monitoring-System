<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Models\Diagnostic;
use App\Support\Access;
use App\Support\Listing;
use Illuminate\Http\Request;

class DiagnosticController
{
    private function query(Request $request)
    {
        $query = Diagnostic::query()->with(['project:id,name', 'emailAccount:id,email_address']);
        Access::of($request->user())->scope($query->getQuery(), 'diagnostics.project_id');

        return $query;
    }

    public function index(Request $request): array
    {
        $query = $this->query($request);
        foreach (['project_id', 'email_account_id', 'category', 'severity', 'monitoring_run_id', 'status'] as $filter) {
            if (($value = $request->query($filter)) !== null && $value !== '') {
                $query->where($filter, $value);
            }
        }

        return Listing::page($request, $query, ['created_at' => 'created_at', 'severity' => 'severity', 'category' => 'category'], '-created_at', Present::diagnostic(...));
    }

    public function show(Request $request, int $id): array
    {
        return Present::diagnostic($this->query($request)->findOrFail($id));
    }
}
