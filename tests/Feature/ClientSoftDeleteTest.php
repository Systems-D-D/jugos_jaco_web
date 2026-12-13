<?php

use App\Constants\PermissionConstants;
use App\Constants\PermissionGroups;
use App\Enums\AccountReceivableStatusEnum;
use App\Enums\UserRole;
use App\Filament\Resources\ClientResource\Pages\EditClient;
use App\Filament\Resources\ClientResource\Pages\ListClients;
use App\Models\AccountReceivable;
use App\Models\Client;
use App\Models\ClientVisitDay;
use App\Models\Employee;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Filament\Actions\DeleteAction;
use Filament\Tables\Actions\RestoreAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function csdUser(string $role): User
{
    $user = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $user->assignRole($role);

    return $user;
}

/** Cliente con departamento y municipio válidos: el formulario de Filament los castea a enum. */
function csdClient(array $attributes = []): Client
{
    return Client::factory()->create(array_merge([
        'department' => 'Atlántida',
        'township' => 'La Ceiba',
    ], $attributes));
}

function csdPendingReceivable(Client $client): AccountReceivable
{
    $sale = Sale::factory()->create(['client_id' => $client->id, 'payment_term' => 'credit']);

    return AccountReceivable::create([
        'sales_id' => $sale->id,
        'name' => 'Venta a crédito',
        'total_amount' => 100,
        'remaining_balance' => 100,
        'status' => AccountReceivableStatusEnum::PENDING,
        'due_date' => now()->addDays(15),
    ]);
}

beforeEach(function () {
    config(['app.env' => 'local']);
    $this->seed(RoleSeeder::class);
});

// ✅ The app's client list (API) hides deleted clients
it('hides deleted clients from the seller client list in the API', function () {
    $seller = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $kept = csdClient(['employee_id' => $seller->employee_id, 'first_name' => 'Activo']);
    $deleted = csdClient(['employee_id' => $seller->employee_id, 'first_name' => 'Borrado']);
    $deleted->delete();

    $ids = $this->actingAs($seller)->getJson('/api/clients')
        ->assertOk()
        ->json('data.*.id');

    expect($ids)->toBe([$kept->id]);
});

// ✅ Admin deletes logically: hidden from the web list, related data kept
it('soft deletes a client from the web and keeps its visit days', function () {
    $this->actingAs(csdUser(UserRole::ADMIN->value));
    $client = csdClient();
    ClientVisitDay::create(['client_id' => $client->id, 'visit_day' => 'Lunes', 'position' => 1]);

    Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
        ->callAction(DeleteAction::class);

    expect(Client::find($client->id))->toBeNull()
        ->and(Client::withTrashed()->find($client->id)->trashed())->toBeTrue()
        ->and(ClientVisitDay::where('client_id', $client->id)->count())->toBe(1);

    Livewire::test(ListClients::class)->assertCanNotSeeTableRecords([$client]);
});

// ❌ A client with a pending account receivable cannot be deleted
it('blocks deleting a client with a pending account receivable', function () {
    $this->actingAs(csdUser(UserRole::ADMIN->value));
    $client = csdClient();
    csdPendingReceivable($client);

    Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
        ->callAction(DeleteAction::class)
        ->assertNotified('No se puede eliminar el cliente');

    expect(Client::find($client->id))->not->toBeNull();
});

// ❌ The cashier keeps create/edit but loses delete
it('does not let the cashier delete clients', function () {
    $cashier = csdUser(UserRole::CASHEER->value);
    $client = csdClient();

    expect(PermissionGroups::getCashierPermissions())->not->toContain(PermissionConstants::CLIENT_DELETE)
        ->and($cashier->can('update', $client))->toBeTrue()
        ->and($cashier->can('delete', $client))->toBeFalse()
        ->and($cashier->can('restore', $client))->toBeFalse();

    $this->actingAs($cashier);

    Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
        ->assertActionHidden(DeleteAction::class);
});

// 🔁 Admin sees deleted clients with the filter and restores them
it('lets the admin restore a deleted client', function () {
    $admin = csdUser(UserRole::ADMIN->value);
    $this->actingAs($admin);
    $client = csdClient();
    $client->delete();

    expect($admin->can('forceDelete', $client))->toBeFalse();

    Livewire::test(ListClients::class)
        ->filterTable('trashed', false)
        ->assertCanSeeTableRecords([$client])
        ->callTableAction(RestoreAction::class, $client);

    expect(Client::find($client->id))->not->toBeNull();
});

// ✅ Sales history keeps showing the deleted client
it('keeps the client on the sales of a deleted client', function () {
    $client = csdClient(['first_name' => 'Histórico']);
    $sale = Sale::factory()->create(['client_id' => $client->id]);
    $client->delete();

    expect($sale->fresh()->client?->first_name)->toBe('Histórico');
});

// ❌ The app cannot sell to a deleted client
it('rejects a sale for a deleted client', function () {
    $seller = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $client = csdClient(['employee_id' => $seller->employee_id]);
    $client->delete();

    $this->actingAs($seller)->postJson('/api/sales', [
        'client_id' => $client->id,
        'payment_term' => 'cash',
        'payment_method' => 'cash',
        'products' => [],
    ])->assertJsonValidationErrors(['client_id']);
});
