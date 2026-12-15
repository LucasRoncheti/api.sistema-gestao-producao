<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Http\Controllers\Api\V1\VoucherController;
use Illuminate\Support\Facades\Log;

class ExpireVouchersCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:expire-vouchers-command';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Processa vouchers expirados via cron (sem precisar de rota HTTP)';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        /** @var VoucherController $controller */
        $controller = app(VoucherController::class);

        $result = $controller->processExpiredVouchers();

        $msg = sprintf(
            'Cron vouchers: processados=%d, atualizados=%d, já expirados=%d, sem movement=%d',
            $result['total_processados'],
            $result['total_atualizados'],
            $result['ja_expirados'],
            $result['sem_movement'],
        );

        // Log no arquivo de cron (além do log interno da processExpiredVouchers)
        Log::channel('cron')->info($msg);

        $this->info($msg);

        return Command::SUCCESS;
    }
}
