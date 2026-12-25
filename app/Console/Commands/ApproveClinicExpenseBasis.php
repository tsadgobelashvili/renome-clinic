<?php
namespace App\Console\Commands;
use App\Models\User;
use App\Services\{ClinicExpenseBasisApprovalService,CompensationAllocation};
use Illuminate\Console\Command;
class ApproveClinicExpenseBasis extends Command {
    protected $signature='clinic-compensation:approve-expense-basis {visit} {--owner=} {--expected-expense=} {--reason=} {--confirm}';
    protected $description='Record an audited Owner approval of missing historical expense evidence; never pay or restore expenses';
    public function handle(): int {
        if (!$this->option('confirm')) {$this->error('Explicit --confirm is required.');return self::FAILURE;}
        validator(['visit'=>$this->argument('visit'),'owner'=>$this->option('owner'),'amount'=>$this->option('expected-expense')],
            ['visit'=>'required|integer|min:1','owner'=>'required|integer|min:1','amount'=>'required|numeric|min:0.01'])->validate();
        $ids=app(ClinicExpenseBasisApprovalService::class)->approve((int)$this->argument('visit'),
            User::findOrFail((int)$this->option('owner')),CompensationAllocation::minor($this->option('expected-expense')),(string)$this->option('reason'));
        $this->info('Approval audit IDs: '.implode(',',$ids).'. No expense, payment or feature setting was changed.');
        return self::SUCCESS;
    }
}
