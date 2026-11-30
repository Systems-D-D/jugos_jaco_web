<?php

namespace App\Filament\Resources;

use App\Enums\TypeInventoryManagementEnum;
use App\Filament\Resources\InventoryMovementBatchResource\Pages;
use App\Models\Branch;
use App\Models\InventoryMovementBatch;
use App\Models\InventoryMovementBatchDetail;
use Filament\Infolists\Components\Grid;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Historial de solo lectura de los lotes enviados desde "Registro de
 * movimientos". Sin crear ni editar: el lote ya modificó el inventario.
 * El borrado (lógico) lo decide InventoryMovementBatchPolicy::delete.
 */
class InventoryMovementBatchResource extends Resource
{
    protected static ?string $model = InventoryMovementBatch::class;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationGroup = 'Inventario';

    protected static ?string $navigationLabel = 'Movimientos por lotes';

    protected static ?string $modelLabel = 'lote de movimientos';

    protected static ?string $pluralModelLabel = 'Movimientos por lotes';

    protected static ?int $navigationSort = 3; // el lugar que tenía "Registro de movimientos"

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['branch', 'user'])
            ->withCount('details');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                Tables\Columns\TextColumn::make('type')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (InventoryMovementBatch $record) => $record->typeLabel())
                    ->color(fn (string $state) => TypeInventoryManagementEnum::getColor($state)),
                Tables\Columns\TextColumn::make('inventory_type')
                    ->label('Inventario')
                    ->formatStateUsing(fn (InventoryMovementBatch $record) => $record->inventoryTypeLabel()),
                Tables\Columns\TextColumn::make('branch.name')
                    ->label('Sucursal'),
                Tables\Columns\TextColumn::make('description')
                    ->label('Descripción')
                    ->limit(60)
                    ->searchable(),
                Tables\Columns\TextColumn::make('details_count')
                    ->label('Productos')
                    ->alignCenter(),
                Tables\Columns\TextColumn::make('user.name')
                    ->label('Registrado por')
                    ->placeholder('—'),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('type')
                    ->label('Tipo')
                    ->options(TypeInventoryManagementEnum::getOptions()),
                Tables\Filters\SelectFilter::make('inventory_type')
                    ->label('Inventario')
                    ->options(InventoryMovementBatch::inventoryTypeOptions()),
                Tables\Filters\SelectFilter::make('branch_id')
                    ->label('Sucursal')
                    ->options(fn () => Branch::orderBy('name')->pluck('name', 'id')),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\DeleteAction::make()
                    ->modalDescription('El lote dejará de verse en el historial. El inventario y sus movimientos no cambian.'),
            ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Section::make('Datos del lote')
                    ->columns(['default' => 1, 'sm' => 2, 'xl' => 3])
                    ->schema([
                        TextEntry::make('created_at')
                            ->label('Fecha')
                            ->dateTime('d/m/Y H:i'),
                        TextEntry::make('type')
                            ->label('Tipo de movimiento')
                            ->badge()
                            ->formatStateUsing(fn (InventoryMovementBatch $record) => $record->typeLabel())
                            ->color(fn (string $state) => TypeInventoryManagementEnum::getColor($state)),
                        TextEntry::make('inventory_type')
                            ->label('Inventario')
                            ->formatStateUsing(fn (InventoryMovementBatch $record) => $record->inventoryTypeLabel()),
                        TextEntry::make('branch.name')
                            ->label('Sucursal'),
                        TextEntry::make('user.name')
                            ->label('Registrado por')
                            ->placeholder('—'),
                        TextEntry::make('description')
                            ->label('Descripción')
                            ->columnSpanFull(),
                    ]),
                Section::make('Productos')
                    ->schema([
                        RepeatableEntry::make('details')
                            ->hiddenLabel()
                            ->schema([
                                Grid::make(['default' => 2, 'md' => 4])
                                    ->schema([
                                        TextEntry::make('item_name')
                                            ->label('Producto')
                                            ->state(fn (InventoryMovementBatchDetail $record) => $record->itemName()),
                                        TextEntry::make('stock')
                                            ->label('Existencia antes')
                                            ->state(fn (InventoryMovementBatchDetail $record) => number_format((float) $record->stock, 2)),
                                        TextEntry::make('quantity')
                                            ->label('Cantidad')
                                            ->state(fn (InventoryMovementBatchDetail $record) => number_format((float) $record->quantity, 2)),
                                        TextEntry::make('resulting_stock')
                                            ->label('Existencia resultante')
                                            ->state(fn (InventoryMovementBatchDetail $record) => number_format($record->resultingStock(), 2)),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInventoryMovementBatches::route('/'),
            'view' => Pages\ViewInventoryMovementBatch::route('/{record}'),
        ];
    }
}
