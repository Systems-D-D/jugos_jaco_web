<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class PaymentsByDateRangeRequest extends FormRequest
{
    public const MAX_RANGE_DAYS = 31;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'date' => ['nullable', 'date_format:Y-m-d', 'prohibits:start_date,end_date'],
            'start_date' => ['nullable', 'required_with:end_date', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Validaciones sobre el rango ya resuelto (orden de fechas y tamaño máximo).
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                [$start, $end] = $this->dateRange();

                if ($end->lt($start)) {
                    $this->filled('end_date')
                        ? $validator->errors()->add('end_date', 'La fecha final debe ser igual o posterior a la fecha inicial.')
                        : $validator->errors()->add('start_date', 'La fecha inicial no puede ser posterior a hoy.');

                    return;
                }

                if ($start->diffInDays($end) >= self::MAX_RANGE_DAYS) {
                    $validator->errors()->add(
                        'end_date',
                        'El rango de fechas no puede superar ' . self::MAX_RANGE_DAYS . ' días.'
                    );
                }
            },
        ];
    }

    /**
     * Rango efectivo: start_date/end_date (end por defecto hoy), si no `date`, si no hoy.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function dateRange(): array
    {
        $today = CarbonImmutable::today();

        if ($this->filled('start_date')) {
            $start = CarbonImmutable::createFromFormat('!Y-m-d', $this->input('start_date'));
            $end = $this->filled('end_date')
                ? CarbonImmutable::createFromFormat('!Y-m-d', $this->input('end_date'))
                : $today;

            return [$start, $end];
        }

        $day = $this->filled('date')
            ? CarbonImmutable::createFromFormat('!Y-m-d', $this->input('date'))
            : $today;

        return [$day, $day];
    }
}
