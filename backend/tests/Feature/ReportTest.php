<?php

namespace Tests\Feature;

use App\Models\Diagnostic;
use App\Models\MonitoringResult;
use App\Models\MonitoringRun;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class ReportTest extends TestCase
{
    private function addResult($account, string $overall, string $at, string $incoming = 'PASS'): void
    {
        $run = MonitoringRun::create(['project_id' => $account->project_id, 'run_type' => 'scheduled', 'status' => 'COMPLETED']);
        MonitoringResult::create(['run_id' => $run->id, 'project_id' => $account->project_id, 'email_account_id' => $account->id,
            'incoming_status' => $incoming, 'outgoing_status' => 'PASS', 'overall_status' => $overall, 'tested_at' => CarbonImmutable::parse($at)]);
    }

    public function test_daily_report_counts_the_day_in_the_projects_timezone(): void
    {
        // Asia/Karachi is UTC+5: 20:00Z on the 14th is already the 15th there.
        $project = $this->project($this->org(), ['timezone' => 'Asia/Karachi']);
        $a = $this->account($project);
        $b = $this->account($project);
        $this->addResult($a, 'FAILED', '2026-12-14T03:00:00Z', 'FAILED');
        $this->addResult($a, 'HEALTHY', '2026-12-14T10:00:00Z'); // later the same local day: wins
        $this->addResult($b, 'DEGRADED', '2026-12-14T20:00:00Z', 'FAILED');
        (new Diagnostic)->forceFill(['project_id' => $project->id, 'email_account_id' => $a->id, 'protocol' => 'SMTP', 'operation' => 'SMTP authentication',
            'error_stage' => 'AUTH', 'category' => 'AUTHENTICATION_FAILURE', 'status' => 'FAILED', 'certainty' => 'CONFIRMED', 'severity' => 'HIGH',
            'confidence' => 'HIGH', 'explanation' => 'x', 'recommended_action' => 'Update the password.',
            'created_at' => '2026-12-14 03:00:00', 'possible_causes' => [], 'technical' => []])->save();
        $super = $this->superAdmin();

        $day14 = $this->actingAs($super)->getJson('/api/v1/reports/daily?date=2026-12-14')->assertOk()->json('0');
        $this->assertSame(1, $day14['total_accounts']);
        $this->assertSame(1, $day14['health']['healthy']);
        $this->assertSame(0, $day14['incoming_failures']);
        $this->assertSame([['category' => 'AUTHENTICATION_FAILURE', 'count' => 1]], $day14['errors']);
        $this->assertSame(['Update the password.'], $day14['recommended_actions']);

        $day15 = $this->actingAs($super)->getJson('/api/v1/reports/daily?date=2026-12-15')->json('0');
        $this->assertSame(1, $day15['health']['degraded']);
        $this->assertSame(1, $day15['incoming_failures']);
        $this->assertSame([['provider' => 'hostinger', 'label' => 'Hostinger Email', 'accounts' => 1, 'failures' => 1]], $day15['providers']);
    }

    public function test_csv_export_neutralizes_formulas(): void
    {
        $this->project($this->org('=HYPERLINK("http://evil.example","x")'));
        $res = $this->actingAs($this->superAdmin())->get('/api/v1/reports/export?format=csv&date=2026-12-14');

        $res->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $csv = $res->streamedContent();
        $this->assertStringContainsString("\"'=HYPERLINK(", $csv);
        $this->assertStringStartsWith('date,organization,project', $csv);
    }

    public function test_provider_pass_rate_ignores_inconclusive_results(): void
    {
        $project = $this->project($this->org());
        $a = $this->account($project);
        $now = now()->subHour()->toIso8601String();
        $this->addResult($a, 'HEALTHY', $now);
        $this->addResult($a, 'FAILED', $now, 'FAILED');
        $this->addResult($a, 'INCONCLUSIVE', $now, 'INCONCLUSIVE');

        $this->actingAs($this->superAdmin())->getJson('/api/v1/dashboard/provider-health')
            ->assertOk()->assertJsonPath('0.provider', 'hostinger')->assertJsonPath('0.pass_rate', 0.5);
    }

    public function test_summary_trend_has_fourteen_days(): void
    {
        $project = $this->project($this->org());
        $this->addResult($this->account($project), 'HEALTHY', now()->toIso8601String());
        $trend = $this->actingAs($this->superAdmin())->getJson('/api/v1/dashboard/summary')->assertOk()->json('trend');
        $this->assertCount(14, $trend);
        $this->assertSame(1, end($trend)['healthy']);
    }
}
