<?php

namespace App\Services;

use App\Models\CashboxClosingAudit;
use App\Models\CashboxDay;
use App\Support\CashboxManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class AutomaticCashboxClosing
{
    public const START = '2026-12-22';

    public function run(?\DateTimeInterface $at = null): int
    {
        if (! config('cashbox.automatic_closing_enabled')) {
            return 0;
        }
        $now = $at ? Carbon::instance($at)->timezone('Asia/Tbilisi') : Carbon::now('Asia/Tbilisi');
        $due = $now->copy()->startOfDay();
        if ($now->format('H:i') < '23:59') {
            $due->subDay();
        }
        $closed = 0;
        $alreadyClosed = CashboxDay::where('status', 'closed')->whereBetween('date', [self::START, $due->toDateString()])
            ->get(['date'])->mapWithKeys(fn ($day) => [$day->date->toDateString() => true]);
        for ($date = Carbon::parse(self::START, 'Asia/Tbilisi'); $date->lte($due); $date->addDay()) {
            $businessDate = $date->toDateString();
            if ($alreadyClosed->has($businessDate)) {
                continue;
            }
            try {
                $changed = DB::transaction(function () use ($businessDate): bool {
                    CashboxWorkflow::lock();
                    $manager = app(CashboxManager::class);
                    $day = $manager->dayFor($businessDate);
                    $day = CashboxDay::lockForUpdate()->findOrFail($day->id);
                    if ($day->status === 'closed') {
                        return false;
                    }
                    $summary = $manager->summary($day);
                    foreach (['GEL', 'USD'] as $currency) {
                        if ($summary['expectedByCurrency'][$currency] < 0) {
                            throw new \RuntimeException('negative_balance');
                        }
                    }
                    $before = $day->getAttributes();
                    // No withdrawal transaction: the existing retained-cash pool derives actual minus carry.
                    $manager->close($day, $summary['expectedByCurrency']['GEL'], 0, null, $summary['expectedByCurrency']['USD'], 0, automatic: true);
                    $day->update(['automatically_closed' => true, 'closed_by' => null]);
                    app(CashboxCorrection::class)->validateBalances($businessDate);
                    CashboxClosingAudit::create(['cashbox_day_id' => $day->id, 'user_id' => null, 'action' => 'automatic_close',
                        'reason' => 'Scheduled system-balance closing; zero carry-forward', 'before_values' => $before,
                        'after_values' => $day->fresh()->getAttributes(), 'created_at' => now()]);

                    return true;
                }, 3);
                if ($changed) {
                    $closed++;
                    Log::info('Cashbox automatically closed', ['business_date' => $businessDate]);
                }
            } catch (\Throwable $exception) {
                // Never log exception text, SQL, amounts or transaction descriptions.
                Log::error('Cashbox automatic closing requires Owner review', ['business_date' => $businessDate, 'exception_class' => $exception::class]);
                throw $exception; // Chronology cannot safely continue after a failed day.
            }
        }

        return $closed;
    }
}
