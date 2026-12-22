<?php

namespace App\Console\Commands;

use App\Services\AutomaticCashboxClosing;
use Illuminate\Console\Command;

final class CloseCashboxAutomatically extends Command
{
    protected $signature = 'cashbox:close-due';

    protected $description = 'Close due eligible drawer days with zero carry-forward';

    public function handle(AutomaticCashboxClosing $closing): int
    {
        if (! config('cashbox.automatic_closing_enabled')) {
            $this->info('Automatic cash closing is disabled.');

            return self::SUCCESS;
        }
        try {
            $count = $closing->run();
            $this->info("Closed {$count} eligible cash days.");

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('Cash closing stopped. Owner review is required; see the sanitized application log.');

            return self::FAILURE;
        }
    }
}
