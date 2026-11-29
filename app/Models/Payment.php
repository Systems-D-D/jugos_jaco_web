<?php

namespace App\Models;

use App\Enums\PaymentTypeEnum;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'model_type',
        'model_id',
        'amount',
        'balance_after_payment',
        'payment_date',
        'payment_method',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'balance_after_payment' => 'decimal:2',
        'payment_date' => 'date',
        'payment_method' => PaymentTypeEnum::class
    ];

    public function model(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Pagos de cuentas por cobrar no canceladas cuyas ventas pertenecen al vendedor.
     */
    public function scopeForSeller(Builder $query, ?int $employeeId): Builder
    {
        return $query->whereHasMorph(
            'model',
            [AccountReceivable::class],
            fn (Builder $q) => $q->byEmployee($employeeId)->notCancelled()
        );
    }

    /**
     * Pagos entre dos fechas (inclusive). Se compara contra el día siguiente
     * (< end + 1) en lugar de whereDate para que la condición pueda usar un
     * índice en MySQL y siga funcionando en SQLite, donde `payment_date` puede
     * quedar guardado con hora.
     */
    public function scopePaidBetween(Builder $query, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return $query
            ->where('payment_date', '>=', $start->toDateString())
            ->where('payment_date', '<', $end->copy()->addDay()->toDateString());
    }
}
