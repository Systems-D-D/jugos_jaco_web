<?php

use App\Enums\AccountReceivableStatusEnum;
use App\Models\AccountReceivable;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * GET /api/account-receivable/payments: pagos del vendedor autenticado por
 * rango de fechas (por defecto hoy), con compatibilidad para ?date=.
 * Ver docs/devflow/features/2026-11-29-ar-payments-date-range-feature-plan.md
 */
const AR_PAYMENTS_URL = '/api/account-receivable/payments';

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 11, 20)->setTime(10, 0));
});

function arPaymentsSeller(): User
{
    $employee = Employee::factory()->create();

    return User::factory()->create(['employee_id' => $employee->id]);
}

function arPaymentsAccount(User $seller, array $overrides = [], array $clientOverrides = []): AccountReceivable
{
    $client = Client::factory()->create($clientOverrides);
    $sale = Sale::factory()->create([
        'employee_id' => $seller->employee_id,
        'client_id' => $client->id,
    ]);

    return AccountReceivable::create(array_merge([
        'sales_id' => $sale->id,
        'name' => 'Cuenta de prueba',
        'total_amount' => 500,
        'remaining_balance' => 500,
        'status' => AccountReceivableStatusEnum::PENDING,
        'due_date' => now()->addDays(15),
    ], $overrides));
}

function arPayment(AccountReceivable $account, string $date, float $amount = 50): Payment
{
    return Payment::create([
        'model_type' => AccountReceivable::class,
        'model_id' => $account->id,
        'amount' => $amount,
        'balance_after_payment' => 100,
        'payment_date' => $date,
        'payment_method' => 'cash',
    ]);
}

function arPaymentIds($response): array
{
    return collect($response->json('data'))->pluck('id')->all();
}

it('returns only today payments of the authenticated seller by default', function () {
    $seller = arPaymentsSeller();
    $account = arPaymentsAccount($seller);
    $first = arPayment($account, '2026-11-20');
    $second = arPayment($account, '2026-11-20');
    arPayment($account, '2026-11-19');

    $otherSeller = arPaymentsSeller();
    arPayment(arPaymentsAccount($otherSeller), '2026-11-20');

    $cancelled = arPaymentsAccount($seller, ['status' => AccountReceivableStatusEnum::CANCELLED]);
    arPayment($cancelled, '2026-11-20');

    Sanctum::actingAs($seller);

    $response = $this->getJson(AR_PAYMENTS_URL)->assertOk();

    expect(arPaymentIds($response))->toBe([$second->id, $first->id]);
});

it('filters payments between start_date and end_date inclusive, newest first', function () {
    $seller = arPaymentsSeller();
    $account = arPaymentsAccount($seller);
    arPayment($account, '2026-11-01');
    $onStart = arPayment($account, '2026-11-05');
    $middle = arPayment($account, '2026-11-10');
    $onEnd = arPayment($account, '2026-11-15');
    arPayment($account, '2026-11-16');

    Sanctum::actingAs($seller);

    $response = $this->getJson(AR_PAYMENTS_URL.'?start_date=2026-11-05&end_date=2026-11-15')->assertOk();

    expect(arPaymentIds($response))->toBe([$onEnd->id, $middle->id, $onStart->id]);
});

it('uses today as end_date when only start_date is sent', function () {
    $seller = arPaymentsSeller();
    $account = arPaymentsAccount($seller);
    arPayment($account, '2026-11-17');
    $start = arPayment($account, '2026-11-18');
    $today = arPayment($account, '2026-11-20');

    Sanctum::actingAs($seller);

    $response = $this->getJson(AR_PAYMENTS_URL.'?start_date=2026-11-18')->assertOk();

    expect(arPaymentIds($response))->toBe([$today->id, $start->id]);
});

it('keeps supporting the legacy date parameter', function () {
    $seller = arPaymentsSeller();
    $account = arPaymentsAccount($seller);
    $match = arPayment($account, '2026-11-18');
    arPayment($account, '2026-11-20');

    Sanctum::actingAs($seller);

    $response = $this->getJson(AR_PAYMENTS_URL.'?date=2026-11-18')->assertOk();

    expect(arPaymentIds($response))->toBe([$match->id]);
});

it('accepts a range of exactly 31 days', function () {
    Sanctum::actingAs(arPaymentsSeller());

    $this->getJson(AR_PAYMENTS_URL.'?start_date=2026-10-21&end_date=2026-11-20')->assertOk();
});

it('rejects invalid date filters with 422', function (string $query, string $field) {
    Sanctum::actingAs(arPaymentsSeller());

    $this->getJson(AR_PAYMENTS_URL.'?'.$query)
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);
})->with([
    'end before start' => ['start_date=2026-11-10&end_date=2026-11-09', 'end_date'],
    'range over 31 days' => ['start_date=2026-10-20&end_date=2026-11-20', 'end_date'],
    'start in the future without end' => ['start_date=2026-11-21', 'start_date'],
    'end without start' => ['end_date=2026-11-20', 'start_date'],
    'date combined with range' => ['date=2026-11-20&start_date=2026-11-19', 'date'],
    'bad format' => ['start_date=20-11-2026', 'start_date'],
]);

it('requires authentication', function () {
    $this->getJson(AR_PAYMENTS_URL)->assertUnauthorized();
});

it('includes amount, business, client and account receivable reference for each payment', function () {
    $seller = arPaymentsSeller();
    $account = arPaymentsAccount(
        $seller,
        ['name' => 'Venta F-001 - Abarrotes Doña Mary'],
        ['first_name' => 'María', 'last_name' => 'López', 'business_name' => 'Abarrotes Doña Mary'],
    );
    arPayment($account, '2026-11-20', 75.5);

    Sanctum::actingAs($seller);

    $this->getJson(AR_PAYMENTS_URL)
        ->assertOk()
        ->assertJsonPath('data.0.amount', 75.5)
        ->assertJsonPath('data.0.payment_date', '2026-11-20')
        ->assertJsonPath('data.0.account_receivable_id', $account->id)
        ->assertJsonPath('data.0.account_receivable_name', 'Venta F-001 - Abarrotes Doña Mary')
        ->assertJsonPath('data.0.client_name', 'María López')
        ->assertJsonPath('data.0.business_name', 'Abarrotes Doña Mary');
});

it('keeps the account receivable detail payments without the new fields', function () {
    $seller = arPaymentsSeller();
    $account = arPaymentsAccount($seller);
    arPayment($account, '2026-11-20');

    Sanctum::actingAs($seller);

    $this->getJson('/api/account-receivable/'.$account->id)
        ->assertOk()
        ->assertJsonPath('data.payments.0.amount', 50)
        ->assertJsonMissingPath('data.payments.0.account_receivable_id')
        ->assertJsonMissingPath('data.payments.0.client_name');
});
