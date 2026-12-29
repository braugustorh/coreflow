<?php

namespace App\Filament\DrillFlow\Resources\Users\Schemas;

use App\Models\DrillFlow\Contractor;
use App\Models\Proyecto;
use App\Models\User;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Password;

class DrillFlowUserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Tipo de Organización e Identidad')
                    ->description('Define si el usuario pertenece a Torex o a una Empresa Contratista externa.')
                    ->icon('heroicon-o-user-circle')
                    ->columns(2)
                    ->schema([
                        Radio::make('user_type')
                            ->label('Tipo de Usuario')
                            ->options([
                                'contractor' => 'Externo Contratista',
                                'torex' => 'Interno Torex',
                            ])
                            ->inline()
                            ->default('contractor')
                            ->formatStateUsing(fn ($state, ?User $record): string => $record
                                ? ($record->isContractor() ? 'contractor' : 'torex')
                                : ($state ?? 'contractor'))
                            ->dehydrated(false)
                            ->live()
                            ->disabled(fn (string $operation): bool => $operation === 'edit')
                            ->afterStateUpdated(function ($state, Set $set): void {
                                $set('roles', []);

                                if ($state === 'torex') {
                                    $set('contractor_id', null);
                                } else {
                                    $set('code', null);
                                    $set('sede_id', null);
                                    $set('df_all_projects', false);
                                }
                            })
                            ->columnSpanFull(),

                        Select::make('contractor_id')
                            ->label('Empresa Contratista')
                            ->relationship(
                                name: 'contractor',
                                titleAttribute: 'name',
                                modifyQueryUsing: fn (Builder $query, ?User $record): Builder => $query
                                    ->where('is_active', true)
                                    ->when($record?->contractor_id, fn (Builder $sub, $id) => $sub->orWhere('id', $id))
                                    ->orderBy('name'),
                            )
                            ->searchable()
                            ->preload()
                            ->live()
                            ->visible(fn (Get $get, ?User $record): bool => $record
                                ? $record->isContractor()
                                : ($get('user_type') === 'contractor'))
                            ->required(fn (Get $get, ?User $record): bool => $record
                                ? $record->isContractor()
                                : ($get('user_type') === 'contractor'))
                            ->dehydrated(fn (Get $get, ?User $record): bool => $record
                                ? $record->isContractor()
                                : ($get('user_type') === 'contractor'))
                            ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                                if (! $state) {
                                    return;
                                }

                                $contractor = Contractor::find($state);
                                if (! $contractor) {
                                    return;
                                }

                                $currentUser = trim((string) ($get('user') ?? ''));
                                if ($currentUser === '' || preg_match('/^[A-Za-z0-9]{1,10}\.$/', $currentUser) === 1) {
                                    $set('user', "{$contractor->code}.");
                                }
                            })
                            ->columnSpanFull(),

                        TextInput::make('code')
                            ->label('CODE (Torex)')
                            ->maxLength(3)
                            ->nullable()
                            ->extraInputAttributes(['style' => 'text-transform:uppercase'])
                            ->dehydrateStateUsing(fn ($state): ?string => filled($state) ? strtoupper(trim((string) $state)) : null)
                            ->unique(table: 'users', column: 'code', ignoreRecord: true)
                            ->visible(fn (Get $get, ?User $record): bool => $record
                                ? $record->isInternalTorex()
                                : ($get('user_type') === 'torex'))
                            ->dehydrated(fn (Get $get, ?User $record): bool => $record
                                ? $record->isInternalTorex()
                                : ($get('user_type') === 'torex')),

                        Select::make('sede_id')
                            ->relationship('sede', 'name')
                            ->label('Distrito Base')
                            ->prefixIcon('heroicon-m-building-office')
                            ->searchable()
                            ->preload()
                            ->nullable()
                            ->visible(fn (Get $get, ?User $record): bool => $record
                                ? $record->isInternalTorex()
                                : ($get('user_type') === 'torex'))
                            ->dehydrated(fn (Get $get, ?User $record): bool => $record
                                ? $record->isInternalTorex()
                                : ($get('user_type') === 'torex')),

                        TextInput::make('user')
                            ->label('Usuario de Acceso')
                            ->prefixIcon('heroicon-m-at-symbol')
                            ->helperText(fn (Get $get, ?User $record): string => (
                                $record ? $record->isContractor() : ($get('user_type') === 'contractor')
                            )
                                ? 'Se recomienda prefijo de contratista, ej. MD.jperez'
                                : 'Identificador único para iniciar sesión.')
                            ->required()
                            ->maxLength(100)
                            ->unique(table: 'users', column: 'user', ignoreRecord: true),

                        TextInput::make('name')
                            ->label('Nombre Completo')
                            ->prefixIcon('heroicon-m-user')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('email')
                            ->label('Correo Electrónico')
                            ->prefixIcon('heroicon-m-envelope')
                            ->email()
                            ->nullable()
                            ->unique(table: 'users', column: 'email', ignoreRecord: true)
                            ->maxLength(255),

                        TextInput::make('password')
                            ->label('Contraseña')
                            ->prefixIcon('heroicon-m-lock-closed')
                            ->password()
                            ->revealable()
                            ->rule(Password::default())
                            ->helperText('Mínimo 8 caracteres, debe incluir letras y números.')
                            ->required(fn (string $operation): bool => $operation === 'create')
                            ->dehydrated(fn ($state): bool => filled($state))
                            ->maxLength(255),
                    ]),

                Section::make('Roles y Alcance de Proyectos en DrillFlow')
                    ->description('Asigna únicamente roles de DrillFlow y define los proyectos visibles.')
                    ->icon('heroicon-o-shield-check')
                    ->columns(2)
                    ->schema([
                        Select::make('roles')
                            ->relationship(
                                name: 'roles',
                                titleAttribute: 'name',
                                modifyQueryUsing: function (Builder $query, Get $get, ?User $record): Builder {
                                    $isContractor = $record
                                        ? $record->isContractor()
                                        : ($get('user_type') === 'contractor');

                                    return $query->where(
                                        $query->qualifyColumn('ambito'),
                                        $isContractor ? 'drillflow_contractor' : 'drillflow_torex',
                                    );
                                },
                            )
                            ->label('Roles en DrillFlow')
                            ->multiple()
                            ->preload()
                            ->searchable()
                            ->required()
                            ->columnSpanFull(),

                        Toggle::make('df_all_projects')
                            ->label('Acceso a todos los distritos y proyectos')
                            ->helperText('Exclusivo para personal interno Torex con visibilidad global en DrillFlow.')
                            ->default(false)
                            ->live()
                            ->visible(fn (Get $get, ?User $record): bool => $record
                                ? $record->isInternalTorex()
                                : ($get('user_type') === 'torex'))
                            ->dehydrated(fn (Get $get, ?User $record): bool => $record
                                ? $record->isInternalTorex()
                                : ($get('user_type') === 'torex'))
                            ->columnSpanFull(),

                        Select::make('drillFlowProyectos')
                            ->relationship(
                                name: 'drillFlowProyectos',
                                titleAttribute: 'nombre',
                                modifyQueryUsing: fn (Builder $query): Builder => $query->with('sede')->orderBy('nombre'),
                            )
                            ->getOptionLabelFromRecordUsing(fn (Proyecto $proyecto): string => $proyecto->sede
                                ? "{$proyecto->sede->name} — {$proyecto->nombre}"
                                : $proyecto->nombre)
                            ->label('Proyectos Asignados')
                            ->multiple()
                            ->preload()
                            ->searchable()
                            ->visible(fn (Get $get, ?User $record): bool => (
                                $record ? $record->isContractor() : ($get('user_type') === 'contractor')
                            ) || ! (bool) $get('df_all_projects'))
                            ->required(fn (Get $get, ?User $record): bool => (
                                $record ? $record->isContractor() : ($get('user_type') === 'contractor')
                            ) || ! (bool) $get('df_all_projects'))
                            ->columnSpanFull(),

                        Toggle::make('is_active')
                            ->label('Usuario Activo')
                            ->helperText(fn (?User $record): string => ($record?->isInternalTorex() && $record?->can_access_coreflow)
                                ? 'Usuario compartido con CoreFlow: para quitar solo DrillFlow sin afectar CoreFlow usa "Retirar acceso a DrillFlow".'
                                : 'Permite o bloquea el inicio de sesión del usuario.')
                            ->disabled(fn (?User $record): bool => (bool) ($record?->isInternalTorex() && $record?->can_access_coreflow)
                                && ! (auth()->user()?->hasRole(config('filament-shield.super_admin.name', 'super_admin')) ?? false))
                            ->default(true)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
