<?php

namespace App\Console\Commands;

use App\Credits\Credits;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('credits:check')]
#[Description('Alert when an account has negative available credit')]
final class CheckCreditBalances extends Command
{
    public function handle(Credits $credits): int
    {
        $negative = $credits->negativeAccounts();

        foreach ($negative as $account) {
            Log::alert('Negative available credit', ['user_id' => $account->user_id, 'available_n' => $account->available_n]);
        }

        return $negative === [] ? self::SUCCESS : self::FAILURE;
    }
}
