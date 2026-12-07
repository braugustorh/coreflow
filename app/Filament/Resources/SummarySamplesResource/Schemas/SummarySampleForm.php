<?php

namespace App\Filament\Resources\SummarySamplesResource\Schemas;

use App\Models\WorkOrder;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class SummarySampleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Seguimiento de Recepción y Estatus de WO')
                    ->description('Captura de datos de recepción, muestras recibidas y estatus del laboratorio.')
                    ->icon('heroicon-o-clipboard-document-check')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('work_order_code')
                            ->label('Work Order')
                            ->disabled(),

                        TextInput::make('samples_quantity')
                            ->label('Total Muestras Despachadas')
                            ->disabled(),

                        DatePicker::make('dispatch_date')
                            ->label('Fecha de Envío')
                            ->native(false),

                        DatePicker::make('reception_date')
                            ->label('Fecha de Recepción')
                            ->native(false),

                        TextInput::make('received_samples_count')
                            ->label('Muestras Recibidas')
                            ->numeric()
                            ->placeholder('Ej. 50'),

                        Select::make('status')
                            ->label('Work Order Status')
                            ->options(WorkOrder::SUMMARY_STATUSES)
                            ->placeholder('Selecciona un estatus...'),

                        Textarea::make('comments')
                            ->label('Comentarios')
                            ->placeholder('Observaciones sobre el lote de muestras...')
                            ->columnSpanFull()
                            ->rows(3),
                    ]),
            ]);
    }
}
