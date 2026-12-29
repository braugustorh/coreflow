<?php

namespace App\Filament\DrillFlow\Resources\Contractors\Schemas;

use App\Models\DrillFlow\Contractor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ContractorForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Datos de la Empresa Contratista')
                    ->description('Catálogo de empresas externas autorizadas para operar en DrillFlow.')
                    ->icon('heroicon-o-building-office-2')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Nombre de la Empresa')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('code')
                            ->label('Código / Siglas')
                            ->helperText('Prefijo único sugerido para cuentas de usuario (ej. MD, BL).')
                            ->required()
                            ->maxLength(10)
                            ->extraInputAttributes(['style' => 'text-transform:uppercase'])
                            ->dehydrateStateUsing(fn ($state): string => strtoupper(trim((string) $state)))
                            ->unique(table: 'df_contractors', column: 'code', ignoreRecord: true),

                        TextInput::make('contact_name')
                            ->label('Contacto Principal')
                            ->nullable()
                            ->maxLength(255),

                        TextInput::make('contact_email')
                            ->label('Correo de Contacto')
                            ->email()
                            ->nullable()
                            ->maxLength(255),

                        Select::make('shift_hours_scheme')
                            ->label('Esquema de Horas por Turno')
                            ->options(Contractor::SHIFT_HOURS_SCHEME_LABELS)
                            ->default(Contractor::SHIFT_HOURS_FLEXIBLE)
                            ->helperText('Define cuántas horas totales debe cuadrar la boleta de este contratista al enviarla (las horas operativas internas nunca exceden 12 h).')
                            ->required()
                            ->columnSpanFull(),

                        Toggle::make('is_active')
                            ->label('Contratista Activo')
                            ->default(true)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
