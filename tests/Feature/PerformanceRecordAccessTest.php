<?php

use App\Enums\DevelopmentPlanStatus;
use App\Enums\GoalStatus;
use App\Enums\TenantUserRole;
use App\Models\CompetencyEvaluation;
use App\Models\DevelopmentPlan;
use App\Models\Employee;
use App\Models\Goal;
use App\Models\GoalComment;
use App\Models\GoalKeyResult;
use App\Models\GoalMilestone;
use App\Models\KpiAssignment;
use App\Models\PerformanceCycleParticipant;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['app.main_domain' => 'kasamahr.test']);

    Artisan::call('migrate', [
        '--path' => 'database/migrations/tenant',
        '--realpath' => false,
    ]);

    $this->tenant = Tenant::factory()->create(['slug' => 'demo']);
    app()->instance('tenant', $this->tenant);

    $this->user = User::factory()->create();
    $this->user->tenants()->attach($this->tenant->id, [
        'role' => TenantUserRole::Employee->value,
        'invited_at' => now(),
        'invitation_accepted_at' => now(),
    ]);
    Employee::factory()->create(['user_id' => $this->user->id]);

    $this->goal = Goal::factory()->create();
    $this->participant = PerformanceCycleParticipant::factory()->create();
    $this->kpi = KpiAssignment::factory()->create();
    $this->competency = CompetencyEvaluation::factory()->create();
    $this->base = 'http://demo.kasamahr.test';
});

it('keeps another employee\'s goals, KPIs and evaluations away from an ordinary employee', function (string $method, string $path) {
    $path = str_replace(
        ['{goal}', '{participant}', '{kpi}', '{competency}'],
        [$this->goal->id, $this->participant->id, $this->kpi->id, $this->competency->id],
        $path,
    );

    $this->actingAs($this->user)
        ->json($method, $this->base.$path, $method === 'POST' ? ['value' => 1] : [])
        ->assertForbidden();
})->with([
    'goals page' => ['GET', '/performance/goals'],
    'goal page' => ['GET', '/performance/goals/{goal}'],
    'goal api' => ['GET', '/api/performance/goals/{goal}'],
    'goal approve' => ['POST', '/api/performance/goals/{goal}/approve'],
    'goal comments' => ['GET', '/api/performance/goals/{goal}/comments'],
    'goal as own' => ['GET', '/api/my/goals/{goal}'],
    'goal as manager' => ['POST', '/api/manager/team-goals/{goal}/approve'],
    'evaluations page' => ['GET', '/performance/evaluations'],
    'evaluation page' => ['GET', '/performance/evaluations/{participant}'],
    'evaluation summary' => ['GET', '/api/organization/participants/{participant}/summary'],
    'evaluation reviewers' => ['GET', '/api/organization/participants/{participant}/reviewers'],
    'own results page' => ['GET', '/my/evaluations/{participant}/results'],
    'kpis page' => ['GET', '/performance/kpis'],
    'kpi templates' => ['GET', '/api/performance/kpi-templates'],
    'kpi assignment' => ['GET', '/api/performance/kpi-assignments/{kpi}'],
    'kpi progress' => ['POST', '/api/performance/kpi-assignments/{kpi}/progress'],
    'kpi complete' => ['POST', '/api/performance/kpi-assignments/{kpi}/complete'],
    'participant kpis' => ['GET', '/api/performance/participants/{participant}/kpis'],
    'competency evaluations page' => ['GET', '/performance/competency-evaluations'],
    'competency evaluation page' => ['GET', '/performance/competency-evaluations/participants/{participant}'],
    'competency evaluation' => ['GET', '/api/performance/competency-evaluations/{competency}'],
    'development plans page' => ['GET', '/performance/development-plans'],
    'employee list' => ['GET', '/api/employees'],
    'competency self rating' => ['POST', '/api/performance/competency-evaluations/{competency}/self-rating'],
    'competency manager rating' => ['POST', '/api/performance/competency-evaluations/{competency}/manager-rating'],
    'participant competencies' => ['GET', '/api/performance/participants/{participant}/competency-evaluations'],
    'competencies page' => ['GET', '/organization/competencies'],
    'competency matrix page' => ['GET', '/organization/competency-matrix'],
]);

it('lets HR staff and HR consultants use the performance pages', function (TenantUserRole $role, string $path) {
    $this->user->tenants()->updateExistingPivot($this->tenant->id, ['role' => $role->value]);

    $path = str_replace(
        ['{goal}', '{participant}', '{kpi}', '{competency}'],
        [$this->goal->id, $this->participant->id, $this->kpi->id, $this->competency->id],
        $path,
    );

    $this->actingAs($this->user)
        ->getJson($this->base.$path)
        ->assertSuccessful();
})->with([TenantUserRole::HrStaff, TenantUserRole::HrConsultant])->with([
    '/performance/goals',
    '/performance/goals/{goal}',
    '/performance/kpis',
    '/performance/evaluations',
    '/performance/evaluations/{participant}',
    '/performance/competency-evaluations',
    '/performance/competency-evaluations/participants/{participant}',
    '/performance/development-plans',
    '/performance/analytics',
    '/organization/performance-cycles',
    '/organization/competencies',
    '/organization/competency-matrix',
    '/api/performance/goals/{goal}',
    '/api/performance/kpi-assignments/{kpi}',
    '/api/performance/competency-evaluations/{competency}',
    '/api/organization/participants/{participant}/summary',
    '/api/employees',
]);

it('still keeps HR staff out of organization-only settings', function () {
    $this->user->tenants()->updateExistingPivot($this->tenant->id, ['role' => TenantUserRole::HrStaff->value]);

    $this->actingAs($this->user)
        ->get("{$this->base}/organization/leave-balances")
        ->assertForbidden();
});

it('lets HR staff and HR consultants act on performance records', function (TenantUserRole $role) {
    $this->user->tenants()->updateExistingPivot($this->tenant->id, ['role' => $role->value]);
    $plan = DevelopmentPlan::factory()->pendingApproval()->create();

    $this->actingAs($this->user)
        ->get("{$this->base}/performance/development-plans/{$plan->id}")
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page->where('tenant.can_manage_performance', true)
            ->where('tenant.can_manage_organization', false));

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/performance/development-plans/{$plan->id}/approve")
        ->assertSuccessful();

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/performance/competency-evaluations/{$this->competency->id}/manager-rating", ['manager_rating' => 4])
        ->assertSuccessful();

    expect($plan->fresh()->status)->toBe(DevelopmentPlanStatus::Approved)
        ->and($this->competency->fresh()->manager_rating)->toBe(4);
})->with([TenantUserRole::HrStaff, TenantUserRole::HrConsultant]);

it('opens every page in a supervisor\'s performance menu even with nothing to review', function (string $path) {
    $this->user->tenants()->updateExistingPivot($this->tenant->id, ['role' => TenantUserRole::Supervisor->value]);

    $this->actingAs($this->user)->get($this->base.$path)->assertSuccessful();
})->with([
    '/performance/analytics',
    '/performance/competency-evaluations',
    '/performance/development-plans',
]);

it('keeps the employee list away from supervisors', function () {
    $this->user->tenants()->updateExistingPivot($this->tenant->id, ['role' => TenantUserRole::Supervisor->value]);

    $this->actingAs($this->user)->getJson("{$this->base}/api/employees")->assertForbidden();
});

it('lets HR staff recalculate a 360 summary at the address the page uses', function () {
    $this->user->tenants()->updateExistingPivot($this->tenant->id, ['role' => TenantUserRole::HrStaff->value]);

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/organization/participants/{$this->participant->id}/summary/recalculate")
        ->assertSuccessful();
});

it('lets HR staff add employees to a performance cycle', function () {
    $this->user->tenants()->updateExistingPivot($this->tenant->id, ['role' => TenantUserRole::HrStaff->value]);

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/organization/performance-cycle-instances/{$this->participant->performance_cycle_instance_id}/participants/assign")
        ->assertSuccessful();
});

it('lets an employee tick milestones on their own goal only', function () {
    $ownGoal = Goal::factory()->create(['employee_id' => Employee::where('user_id', $this->user->id)->value('id')]);
    $ownMilestone = GoalMilestone::factory()->for($ownGoal)->create(['is_completed' => false]);
    $otherMilestone = GoalMilestone::factory()->for($this->goal)->create(['is_completed' => false]);

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/performance/goals/{$ownGoal->id}/milestones/{$ownMilestone->id}/toggle")
        ->assertSuccessful();

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/performance/goals/{$this->goal->id}/milestones/{$otherMilestone->id}/toggle")
        ->assertForbidden();

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/performance/goals/{$ownGoal->id}/milestones/{$otherMilestone->id}/toggle")
        ->assertNotFound();

    expect($ownMilestone->fresh()->is_completed)->toBeTrue()
        ->and($otherMilestone->fresh()->is_completed)->toBeFalse();
});

it('lets an employee update key results on their own goal only', function () {
    $ownGoal = Goal::factory()->create(['employee_id' => Employee::where('user_id', $this->user->id)->value('id')]);
    $ownKeyResult = GoalKeyResult::factory()->for($ownGoal)->create(['current_value' => 0]);
    $otherKeyResult = GoalKeyResult::factory()->for($this->goal)->create(['current_value' => 0]);

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/performance/goals/{$ownGoal->id}/key-results/{$ownKeyResult->id}/progress", ['value' => 40])
        ->assertSuccessful();

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/performance/goals/{$this->goal->id}/key-results/{$otherKeyResult->id}/progress", ['value' => 40])
        ->assertForbidden();

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/performance/goals/{$ownGoal->id}/key-results/{$otherKeyResult->id}/progress", ['value' => 40])
        ->assertNotFound();

    expect((float) $ownKeyResult->fresh()->current_value)->toBe(40.0)
        ->and((float) $otherKeyResult->fresh()->current_value)->toBe(0.0);
});

it('lets an employee comment on their own goal only, never privately', function () {
    $ownGoal = Goal::factory()->create(['employee_id' => Employee::where('user_id', $this->user->id)->value('id')]);
    GoalComment::factory()->for($ownGoal)->create(['is_private' => true, 'comment' => 'Managers only']);

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/performance/goals/{$ownGoal->id}/comments", ['comment' => 'On track', 'is_private' => true])
        ->assertCreated();

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/performance/goals/{$this->goal->id}/comments", ['comment' => 'Not mine'])
        ->assertForbidden();

    expect($ownGoal->comments()->where('comment', 'On track')->value('is_private'))->toBeFalse()
        ->and($this->goal->comments()->count())->toBe(0);

    $this->actingAs($this->user)
        ->get("{$this->base}/my/goals/{$ownGoal->id}")
        ->assertSuccessful()
        ->assertSee('On track')
        ->assertDontSee('Managers only');
});

it('lets an employee submit their own goal for approval only', function () {
    $ownGoal = Goal::factory()->create(['employee_id' => Employee::where('user_id', $this->user->id)->value('id')]);

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/my/goals/{$ownGoal->id}/submit-approval")
        ->assertSuccessful();

    $this->actingAs($this->user)
        ->postJson("{$this->base}/api/my/goals/{$this->goal->id}/submit-approval")
        ->assertForbidden();

    expect($ownGoal->fresh()->status)->toBe(GoalStatus::PendingApproval)
        ->and($this->goal->fresh()->status)->not->toBe(GoalStatus::PendingApproval);
});
