<?php

namespace App\Http\Controllers;

use App\Credits\Credits;
use App\Http\Requests\PurchaseCreditsRequest;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;

final class PurchaseCreditsController
{
    /** The checkout dialog confirms the purchase itself, with the new available balance from the redirect's props. */
    public function __invoke(PurchaseCreditsRequest $request, Credits $credits, #[CurrentUser] User $user): RedirectResponse
    {
        $credits->purchase($user, $request->string('purchase_id')->toString(), $request->integer('amount_n'));

        return to_route('generations.index');
    }
}
