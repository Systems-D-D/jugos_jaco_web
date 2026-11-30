<?php

namespace App\Filament\Pages;

use App\Enums\TypeInventoryManagementEnum;
use App\Filament\Resources\InventoryMovementBatchResource;
use App\Models\Branch;
use App\Models\FinishedProductInventory;
use App\Models\InventoryMovementBatch;
use App\Models\RawMaterialsInventory;
use App\Policies\InventoryMovementBatchPolicy;
use App\Services\ManagementInventoryService;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Actions\Action as NotificationAction;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Carga de varios movimientos de inventario en una sola pasada.
 *
 * El tipo y la descripción se eligen una vez para todo el lote; cada línea
 * aporta su producto y cantidad. Todo el trabajo real lo sigue haciendo
 * ManagementInventoryService::processMovement — esta página sólo arma el
 * lote y lo envuelve en una transacción.
 *
 * Las líneas viven fuera del formulario de Filament (en $lines, como estado
 * plano de Livewire) para poder pintarlas como tabla: el Repeater de
 * Filament 3 sólo sabe apilar tarjetas, y con quince productos eso es una
 * pantalla imposible de revisar de un vistazo.
 */
class RegisterInventoryMovements extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?string $navigationGroup = 'Inventario';

    protected static ?string $navigationLabel = 'Registro de movimientos';

    protected static ?string $title = 'Registro de movimientos';

    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.register-inventory-movements';

    /** Mismos valores que guarda el historial (InventoryMovementBatch). */
    public const TYPE_FINISHED = InventoryMovementBatch::INVENTORY_FINISHED;

    public const TYPE_RAW = InventoryMovementBatch::INVENTORY_RAW;

    /** Tope de las columnas decimal(10,2) de existencias y movimientos. */
    public const MAX_QUANTITY = 99999999.99;

    /** Cabecera del lote (formulario de Filament). */
    public ?array $data = [];

    /** @var array<int, array{inventory_id: int|string, quantity: string|null}> */
    public array $lines = [];

    public string $search = '';

    public function mount(): void
    {
        $this->form->fill([
            'inventory_type' => self::TYPE_FINISHED,
            'type' => TypeInventoryManagementEnum::ENTRADA->value,
        ]);
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        // *.create deja entrar al cajero, que registra entradas y salidas
        // pero no tiene *.update (eso le abriría la edición del inventario).
        return $user
            && $user->hasAnyPermission(InventoryMovementBatchPolicy::ACCESS_PERMISSIONS);
    }

    /**
     * Fuera del menú: se registra pocas veces al día y se entra desde
     * "Movimientos por lotes" (botón "Registrar movimientos").
     */
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('history')
                ->label('Ver historial')
                ->icon('heroicon-o-clipboard-document-list')
                ->color('gray')
                ->url(InventoryMovementBatchResource::getUrl('index')),
        ];
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Datos del lote')
                    ->description('Se aplican a todos los productos que agregue abajo.')
                    ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                    ->schema([
                        Forms\Components\Select::make('inventory_type')
                            ->label('Inventario')
                            ->options(InventoryMovementBatch::inventoryTypeOptions())
                            ->in(array_keys(InventoryMovementBatch::inventoryTypeOptions()))
                            ->required()
                            ->native(false)
                            ->live()
                            // Cambiar de inventario invalida las líneas ya
                            // cargadas: son ids de otra tabla.
                            ->afterStateUpdated(fn () => $this->resetLines()),

                        Forms\Components\Select::make('branch_id')
                            ->label('Sucursal')
                            ->options(fn () => Branch::orderBy('name')->pluck('name', 'id'))
                            ->exists('branches', 'id')
                            ->required()
                            ->native(false)
                            ->searchable()
                            ->live()
                            ->afterStateUpdated(fn () => $this->resetLines()),

                        Forms\Components\Select::make('type')
                            ->label('Tipo de movimiento')
                            ->options(TypeInventoryManagementEnum::getOptions())
                            ->in(array_keys(TypeInventoryManagementEnum::getOptions()))
                            ->required()
                            ->native(false)
                            ->live(),

                        Forms\Components\TextInput::make('description')
                            ->label('Descripción')
                            ->required()
                            ->maxLength(255)
                            ->placeholder('Motivo del movimiento'),
                    ]),
            ])
            ->statePath('data');
    }

    public function resetLines(): void
    {
        $this->lines = [];
        $this->search = '';
        $this->resetErrorBag();
    }

    /**
     * Productos que coinciden con la búsqueda y todavía no están en el lote.
     *
     * @return Collection<int, array{id: int, label: string, stock: string}>
     */
    public function suggestions(): Collection
    {
        $branchId = $this->data['branch_id'] ?? null;
        $term = trim($this->search);

        // Sin sucursal no hay de dónde sacar productos, y sin término de
        // búsqueda no se lista nada: con decenas de productos, volcar el
        // catálogo entero estorba más de lo que ayuda.
        if (! $branchId || $term === '') {
            return collect();
        }

        $alreadyAdded = collect($this->lines)->pluck('inventory_id')->all();

        return $this->availableInventories($branchId)
            ->reject(fn (array $item) => in_array($item['id'], $alreadyAdded))
            ->filter(fn (array $item) => str_contains(
                mb_strtolower($item['label']),
                mb_strtolower($term)
            ))
            ->take(8)
            ->values();
    }

    public function addLine(int $inventoryId): void
    {
        // El mismo producto dos veces se sumaría por separado y el usuario
        // no lo vería venir; se ignora en silencio porque el buscador ya
        // excluye los que están cargados.
        if (collect($this->lines)->contains('inventory_id', $inventoryId)) {
            return;
        }

        $this->lines[] = ['inventory_id' => $inventoryId, 'quantity' => null];
        $this->search = '';
    }

    /** Enter en el buscador agrega el primer resultado, sin tocar el mouse. */
    public function addFirstSuggestion(): void
    {
        $first = $this->suggestions()->first();

        if ($first) {
            $this->addLine($first['id']);
        }
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
        $this->resetErrorBag();
    }

    /**
     * Las líneas resueltas contra la base, con existencia actual y resultante.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function lineRows(): Collection
    {
        $inventoryType = $this->data['inventory_type'] ?? self::TYPE_FINISHED;
        $movementType = $this->data['type'] ?? null;

        return collect($this->lines)->map(function (array $line, int $index) use ($inventoryType, $movementType) {
            $record = static::resolveInventory($inventoryType, $line['inventory_id']);

            if (! $record) {
                return [
                    'index' => $index,
                    'name' => 'Producto no disponible',
                    'unit' => '',
                    'current' => null,
                    'resulting' => null,
                    'quantity' => $line['quantity'] ?? null,
                ];
            }

            $current = (float) $record->stock;
            $quantity = (float) ($line['quantity'] ?? 0);
            $resulting = null;

            if ($quantity > 0 && $movementType) {
                $resulting = static::reducesStock($movementType)
                    ? $current - $quantity
                    : $current + $quantity;
            }

            return [
                'index' => $index,
                'name' => static::describeRecord($record),
                'unit' => static::unitLabel($record),
                'current' => $current,
                'resulting' => $resulting,
                'quantity' => $line['quantity'] ?? null,
            ];
        });
    }

    /** @return array{products: int, units: float} */
    public function totals(): array
    {
        return [
            'products' => count($this->lines),
            'units' => (float) collect($this->lines)->sum(fn (array $line) => (float) ($line['quantity'] ?? 0)),
        ];
    }

    public function movementTypeLabel(): ?string
    {
        $type = $this->data['type'] ?? null;

        return $type ? TypeInventoryManagementEnum::tryFrom($type)?->getLabel() : null;
    }

    public function movementTypeColor(): string
    {
        $type = $this->data['type'] ?? null;

        return $type ? TypeInventoryManagementEnum::getColor($type) : 'gray';
    }

    public function register(): void
    {
        // canAccess() sólo se evalúa al montar; esta acción escribe en el
        // inventario y en el historial, así que se vuelve a comprobar.
        abort_unless(static::canAccess(), 403);

        $data = $this->form->getState();

        if (! $this->validateLines()) {
            return;
        }

        $inventoryType = $data['inventory_type'];
        $movementType = $data['type'];
        $description = $data['description'];
        $branchId = $data['branch_id'];
        $service = app(ManagementInventoryService::class);

        try {
            // Todo o nada: si una línea no tiene existencia suficiente se
            // cae el lote completo, en vez de dejar registrados los
            // anteriores y que nadie sepa cuáles pasaron.
            $batch = DB::transaction(function () use ($inventoryType, $movementType, $description, $branchId, $service) {
                // Cabecera del lote: el rastro de qué registró el usuario en
                // esta operación. Si una línea falla se revierte con todo.
                $batch = InventoryMovementBatch::create([
                    'inventory_type' => $inventoryType,
                    'branch_id' => $branchId,
                    'type' => $movementType,
                    'description' => $description,
                    'user_id' => Auth::id(),
                ]);

                // Se bloquea siempre en orden de id: dos lotes simultáneos con
                // los mismos productos en distinto orden no se interbloquean.
                $lines = collect($this->lines)->sortBy(fn (array $line) => (int) $line['inventory_id']);

                foreach ($lines as $line) {
                    $record = static::lockInventoryForBatch($inventoryType, $line['inventory_id'], $branchId);

                    if (! $record) {
                        throw new \RuntimeException(
                            'Uno de los productos ya no existe en esta sucursal. Quite la línea marcada como «Producto no disponible» e intente de nuevo.'
                        );
                    }

                    $batch->details()->create([
                        'inventoryable_type' => $record->getMorphClass(),
                        'inventoryable_id' => $record->id,
                        // Leído con lockForUpdate: la existencia exacta justo
                        // antes de aplicar este movimiento.
                        'stock' => $record->stock,
                        'quantity' => (float) $line['quantity'],
                    ]);

                    try {
                        $service->processMovement(
                            model: $record,
                            quantity: (float) $line['quantity'],
                            type: $movementType,
                            description: $description,
                            referenceId: $batch->id,
                            referenceType: InventoryMovementBatch::class,
                        );
                    } catch (\PDOException $e) {
                        // QueryException y DeadlockException: sus mensajes
                        // traen SQL; van al catch exterior sin renombrar.
                        throw $e;
                    } catch (\RuntimeException $e) {
                        // Se renombra el error para que diga QUÉ producto falló:
                        // el servicio sólo sabe de cantidades, no de nombres.
                        throw new \RuntimeException(
                            static::describeRecord($record).' — '.$e->getMessage(),
                            previous: $e,
                        );
                    }
                }

                return $batch;
            }, attempts: 3); // un interbloqueo de MySQL revierte todo el lote: reintentar es seguro
            // Sin espera entre intentos a propósito: es la práctica habitual
            // ante interbloqueos de InnoDB y el lote ya liberó sus bloqueos.
        } catch (\PDOException $e) {
            // El mensaje de una QueryException (o DeadlockException) trae el SQL y sus valores: se
            // registra para soporte y al usuario sólo se le dice qué hacer.
            report($e);

            Notification::make()
                ->title('No se registró ningún movimiento')
                ->body('Ocurrió un error al guardar el lote. Intente de nuevo; si persiste, avise al administrador.')
                ->danger()
                ->persistent()
                ->send();

            return;
        } catch (\RuntimeException $e) {
            Notification::make()
                ->title('No se registró ningún movimiento')
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $count = count($this->lines);

        Notification::make()
            ->title($count === 1 ? 'Movimiento registrado' : "{$count} movimientos registrados")
            ->body(TypeInventoryManagementEnum::from($movementType)->getLabel().' · '.$description)
            ->success()
            ->actions([
                NotificationAction::make('view')
                    ->label('Ver lote')
                    ->url(InventoryMovementBatchResource::getUrl('view', ['record' => $batch])),
            ])
            ->send();

        // Se conservan sucursal y tipo para encadenar otro lote, pero la
        // descripción se limpia: es el motivo puntual de ESTE lote y
        // arrastrarla al siguiente sólo lleva a describir mal el movimiento.
        $this->form->fill([
            'inventory_type' => $inventoryType,
            'branch_id' => $data['branch_id'] ?? null,
            'type' => $movementType,
            'description' => null,
        ]);

        $this->resetLines();
    }

    /** Valida las líneas, que viven fuera del formulario de Filament. */
    protected function validateLines(): bool
    {
        $this->resetErrorBag();

        if (empty($this->lines)) {
            Notification::make()
                ->title('Agregue al menos un producto')
                ->body('Busque el producto arriba y agréguelo al lote.')
                ->warning()
                ->send();

            return false;
        }

        $valid = true;

        $finished = ($this->data['inventory_type'] ?? self::TYPE_FINISHED) !== self::TYPE_RAW;

        foreach ($this->lines as $index => $line) {
            // Los ids llegan del navegador: uno que no sea un entero no
            // puede ser una línea agregada desde el buscador.
            if (filter_var($line['inventory_id'] ?? null, FILTER_VALIDATE_INT) === false) {
                $this->addError("lines.{$index}.quantity", 'Producto no válido. Quite la línea e intente de nuevo.');
                $valid = false;

                continue;
            }

            $error = static::quantityError($line['quantity'] ?? null, $finished);

            if ($error) {
                $this->addError("lines.{$index}.quantity", $error);
                $valid = false;
            }
        }

        return $valid;
    }

    /**
     * Las columnas son decimal(10,2), y la existencia de producto terminado
     * es un entero: MySQL redondearía 2.5 y el historial no diría la verdad.
     */
    protected static function quantityError(mixed $quantity, bool $finished): ?string
    {
        if ($quantity === null || $quantity === '' || ! is_numeric($quantity) || (float) $quantity <= 0) {
            return 'Ingrese una cantidad mayor a cero.';
        }

        $quantity = (float) $quantity;

        if (round($quantity, 2) < 0.01) {
            return 'La cantidad mínima es 0.01.';
        }

        if (round($quantity, 2) !== $quantity) {
            // decimal(10,2) redondearía distinto en el asiento y en la existencia.
            return 'Use como máximo dos decimales.';
        }

        if ($quantity > self::MAX_QUANTITY) {
            return 'La cantidad es demasiado grande.';
        }

        if ($finished && floor($quantity) !== $quantity) {
            return 'El producto terminado se mueve en unidades enteras.';
        }

        return null;
    }

    /**
     * @return Collection<int, array{id: int, label: string, stock: string}>
     */
    protected function availableInventories($branchId): Collection
    {
        $inventoryType = $this->data['inventory_type'] ?? self::TYPE_FINISHED;

        if ($inventoryType === self::TYPE_RAW) {
            return RawMaterialsInventory::where('branch_id', $branchId)
                ->orderBy('name')
                ->get()
                ->map(fn (RawMaterialsInventory $item) => [
                    'id' => $item->id,
                    'label' => $item->name,
                    'stock' => number_format((float) $item->stock, 2).' '.$item->unit_type,
                ])
                ->values();
        }

        return FinishedProductInventory::with('product')
            ->where('branch_id', $branchId)
            ->get()
            ->sortBy(fn (FinishedProductInventory $item) => $item->product?->name ?? '')
            ->map(fn (FinishedProductInventory $item) => [
                'id' => $item->id,
                'label' => $item->product?->name ?? "Producto #{$item->product_id}",
                'stock' => number_format((float) $item->stock, 2).' unidades',
            ])
            ->values();
    }

    protected static function resolveInventory(?string $inventoryType, $id): ?Model
    {
        if (filter_var($id, FILTER_VALIDATE_INT) === false) {
            return null;
        }

        return $inventoryType === self::TYPE_RAW
            ? RawMaterialsInventory::find($id)
            : FinishedProductInventory::with('product')->find($id);
    }

    /**
     * Línea del lote, bloqueada y acotada a la sucursal elegida: los ids
     * llegan del navegador, y la cabecera guarda la sucursal, así que una
     * línea de otra sucursal dejaría un historial que no dice la verdad.
     */
    protected static function lockInventoryForBatch(string $inventoryType, $id, $branchId): ?Model
    {
        if (filter_var($id, FILTER_VALIDATE_INT) === false || ! $branchId) {
            return null;
        }

        $query = $inventoryType === self::TYPE_RAW
            ? RawMaterialsInventory::query()
            : FinishedProductInventory::with('product');

        return $query->where('branch_id', $branchId)->lockForUpdate()->find($id);
    }

    protected static function reducesStock(?string $type): bool
    {
        return in_array($type, [
            TypeInventoryManagementEnum::SALIDA->value,
            TypeInventoryManagementEnum::DANADO->value,
        ], true);
    }

    protected static function unitLabel(Model $record): string
    {
        return $record instanceof RawMaterialsInventory
            ? (string) $record->unit_type
            : 'unidades';
    }

    protected static function describeRecord(Model $record): string
    {
        return $record instanceof RawMaterialsInventory
            ? $record->name
            : ($record->product?->name ?? "Producto #{$record->product_id}");
    }
}
