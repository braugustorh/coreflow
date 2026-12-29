<?php

namespace App\Filament\DrillFlow\Resources\Users;

use App\Filament\DrillFlow\Resources\Users\Pages\CreateDrillFlowUser;
use App\Filament\DrillFlow\Resources\Users\Pages\EditDrillFlowUser;
use App\Filament\DrillFlow\Resources\Users\Pages\ListDrillFlowUsers;
use App\Filament\DrillFlow\Resources\Users\Schemas\DrillFlowUserForm;
use App\Filament\DrillFlow\Resources\Users\Tables\DrillFlowUsersTable;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class DrillFlowUserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $slug = 'users';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Administración y Seguridad';

    protected static ?string $navigationLabel = 'Usuarios';

    protected static ?string $modelLabel = 'Usuario DrillFlow';

    protected static ?string $pluralModelLabel = 'Usuarios DrillFlow';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 2;

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $user = auth()->user();

        if (! $user || ! $user->hasAnyRole([config('filament-shield.super_admin.name', 'super_admin'), 'DF Admin'])) {
            return Response::deny();
        }

        if (in_array($action, ['delete', 'deleteAny', 'forceDelete', 'forceDeleteAny'], true)) {
            return Response::deny();
        }

        $superAdminRole = config('filament-shield.super_admin.name', 'super_admin');

        if ($record instanceof User && $record->hasRole($superAdminRole) && ! $user->hasRole($superAdminRole)) {
            return Response::deny();
        }

        return Response::allow();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('can_access_drillflow', true)
            ->with(['contractor', 'roles', 'drillFlowProyectos']);
    }

    public static function form(Schema $schema): Schema
    {
        return DrillFlowUserForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return DrillFlowUsersTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDrillFlowUsers::route('/'),
            'create' => CreateDrillFlowUser::route('/create'),
            'edit' => EditDrillFlowUser::route('/{record}/edit'),
        ];
    }
}
