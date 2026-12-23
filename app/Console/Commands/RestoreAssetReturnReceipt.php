<?php

namespace App\Console\Commands;

use App\Services\AssetReturnService;
use Illuminate\Console\Command;

class RestoreAssetReturnReceipt extends Command
{
    protected $signature = 'snipeit:restore-asset-return-receipt
                            {protocol : Receipt protocol}
                            {pdf : Path to the original PDF recovered from backup}';

    protected $description = 'Restore an asset return receipt PDF after verifying its original SHA-256';

    public function handle(AssetReturnService $receipts): int
    {
        $path = $this->argument('pdf');
        $pdf = is_file($path) ? @file_get_contents($path) : false;
        if ($pdf === false) {
            $this->error('Could not read the backup PDF.');

            return self::FAILURE;
        }

        $protocol = $this->argument('protocol');
        if (! $receipts->restoreOriginal($protocol, $pdf)) {
            $this->error('The PDF does not match an issued receipt for that protocol.');

            return self::FAILURE;
        }

        $this->info('The original receipt PDF is available.');

        return self::SUCCESS;
    }
}
