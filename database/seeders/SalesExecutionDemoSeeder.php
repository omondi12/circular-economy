<?php

namespace Database\Seeders;

use App\Models\JobOrder;
use App\Models\Opportunity;
use App\Models\SalesRequest;
use App\Models\StateCorporation;
use App\Models\User;
use App\Services\ApprovalService;
use App\Support\ExecutionPipeline;
use App\Support\SalesPipeline;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Demo data for the sales and execution split (2026-11-30, Prompt v2 phase G): a Head of Sales, a Head of
 * Operations, 2 supervisors, 5 RMs and 3 Execution Managers (all on the demo domain), and demo clients at every sales
 * stage of both lots, with a job order waiting for approval and job orders in execution. For local and staging only:
 *
 *   php artisan db:seed --class=Database\\Seeders\\SalesExecutionDemoSeeder
 *
 * Remove with the demo users (`%@demo.amac-circular.local`) and the clients named "Demo …".
 */
class SalesExecutionDemoSeeder extends Seeder
{
    public function run(ApprovalService $approvals): void
    {
        $phone = 254799000100;
        $user = function (string $role, string $name, array $extra = []) use (&$phone): User {
            return User::updateOrCreate(
                ['email' => strtolower(str_replace(' ', '.', $name)).'@demo.amac-circular.local'],
                ['name' => $name, 'role' => $role, 'password' => Hash::make('password'), 'phone_number' => (string) $phone++, 'is_active' => true, ...$extra],
            );
        };

        $user(User::ROLE_HEAD_OF_SALES, 'Demo Head of Sales');
        $headOfOps = $user(User::ROLE_HEAD_OF_OPERATIONS, 'Demo Head of Operations');
        $supervisors = [$user(User::ROLE_SUPERVISOR, 'Demo Supervisor One'), $user(User::ROLE_SUPERVISOR, 'Demo Supervisor Two')];
        $rms = collect(range(1, 5))->map(fn (int $i) => $user(User::ROLE_RM, 'Demo RM '.$i, ['supervisor_id' => $supervisors[$i % 2]->id]));
        $managers = collect(range(1, 3))->map(fn (int $i) => $user(User::ROLE_EXECUTION_MANAGER, 'Demo Execution Manager '.$i));

        $i = 0;
        foreach ([1, 2] as $lot) {
            foreach (SalesPipeline::STAGES as $stage => $label) {
                $rm = $rms[$i % $rms->count()];
                $client = StateCorporation::firstOrCreate(['name' => "Demo {$label} Lot {$lot}"], ['classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rm->id]);
                $opportunity = $client->opportunities()->first() ?? new Opportunity(['state_corporation_id' => $client->id]);
                $opportunity->fill(['lot' => $lot, 'last_activity_at' => now()->subDays($i), 'estimated_value_minor' => 500_000_00 * ($i + 1), 'go_no_go' => $stage === SalesPipeline::PROPOSAL ? 'pending' : null]);
                $opportunity->moveTo(['stage' => $stage, 'status' => $i % 3 === 0 ? SalesPipeline::WAITING_CLIENT : SalesPipeline::ACTIVE], 'system', 'Demo data');
                $opportunity->nextActions()->firstOrCreate(['status' => 'open'], ['type' => 'call', 'due_date' => today()->addDays($i - 3), 'owner_id' => $rm->id]);

                if ($stage === SalesPipeline::CLOSING && $opportunity->isOpen() && $lot === 1 && ! SalesRequest::where('opportunity_id', $opportunity->id)->exists()) {
                    $approvals->submit('job_order', $client, $opportunity, [
                        'lot' => 1, 'items' => 'Demo vehicles and furniture', 'location' => 'Nairobi', 'site_contact' => 'Demo contact 0700000000',
                        'value' => 0, 'reference' => 'DEMO/LSO/'.$opportunity->id, 'reference_date' => today()->toDateString(), 'rm_comments' => 'Demo job order', 'hazardous' => false,
                    ], $rm);
                }
                $i++;
            }
        }

        foreach ([1, 2] as $n => $lot) {
            $client = StateCorporation::firstOrCreate(['name' => "Demo Won Client Lot {$lot}"], ['classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rms[$n]->id]);
            $opportunity = $client->opportunities()->first();
            $opportunity->lot = $lot;
            $opportunity->moveTo(['stage' => SalesPipeline::CLOSING, 'outcome' => SalesPipeline::WON], 'system', 'Demo data');
            JobOrder::firstOrCreate(['number' => 'JO-DEMO-000'.($n + 1)], [
                'opportunity_id' => $opportunity->id, 'state_corporation_id' => $client->id, 'lot' => $lot, 'rm_id' => $rms[$n]->id,
                'execution_manager_id' => $managers[$n]->id, 'assigned_at' => now()->subDays(5), 'accepted_at' => now()->subDays(5), 'stage' => $lot === 1 ? 'assessment' : ExecutionPipeline::COLLECTION,
                'status' => 'in_progress', 'items' => 'Demo items', 'location' => 'Nairobi', 'site_contact' => 'Demo contact', 'reference' => 'DEMO-'.$lot,
                'reference_date' => today()->subDays(10), 'value_minor' => $lot === 2 ? 3_864_000_00 : 0, 'planned_collections' => $lot === 2 ? 6 : null,
                'stage_changed_at' => now()->subDays($lot === 1 ? 20 : 2),
            ]);
        }

        $this->command?->info('Demo sales and execution data ready. Sign in as any demo user with the password "password". Head of Operations: '.$headOfOps->email);
    }
}
