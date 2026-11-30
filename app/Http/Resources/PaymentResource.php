<?php

namespace App\Http\Resources;

use App\Models\AccountReceivable;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaymentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'amount' => (float) $this->amount,
            'balance_after_payment' => (float) $this->balance_after_payment,
            'payment_date' => Carbon::parse($this->payment_date)->format('Y-m-d'),
            'payment_method' => $this->payment_method->getLabel(),
            $this->mergeWhen(
                $this->relationLoaded('model') && $this->model instanceof AccountReceivable,
                fn () => [
                    'account_receivable_id' => $this->model->id,
                    'account_receivable_name' => $this->model->name,
                    'client_name' => $this->model->sale?->client?->full_name,
                    'business_name' => $this->model->sale?->client?->business_name,
                ]
            ),
        ];
    }
}
