<?php

namespace App\Http\Controllers;

use App\Credits\Credits;
use App\Http\Requests\PurchaseCreditsRequest;
use App\Models\User;
use App\Pricing\Pricing;
use Brick\Math\RoundingMode;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

final class PurchaseCreditsController
{
    public function __invoke(PurchaseCreditsRequest $request, Credits $credits, #[CurrentUser] User $user): RedirectResponse
    {
        $amount = $request->integer('amount_n');
        $credits->purchase($user, $request->string('purchase_id')->toString(), $amount);

        $display = Pricing::usd($amount, RoundingMode::Unnecessary);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Added {$display} to your balance."]);

        return to_route('generations.index');
    }
}
