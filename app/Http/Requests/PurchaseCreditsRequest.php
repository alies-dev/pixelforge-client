<?php

namespace App\Http\Requests;

use App\Credits\Credits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class PurchaseCreditsRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'amount_n' => ['required', 'integer', Rule::in(Credits::PACKS)],
            'purchase_id' => ['required', 'uuid'],
        ];
    }
}
