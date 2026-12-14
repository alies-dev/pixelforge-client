<?php

namespace App\Console\Commands;

use App\Credits\Credits;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('credits:open')]
#[Description('Grant opening credit to accounts that missed the balances migration')]
final class OpenCreditBalances extends Command
{
    public function handle(): int
    {
        $count = Credits::open();
        $this->info("Opened credit balances for {$count} account(s).");

        return self::SUCCESS;
    }
}
