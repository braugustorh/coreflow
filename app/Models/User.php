<?php

namespace App\Models;

use App\Models\DrillFlow\Contractor;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;
    use HasRoles, LogsActivity;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'user',
        'name',
        'email',
        'password',
        'sede_id',
        'contractor_id',
        'is_active',
        'can_access_coreflow',
        'can_access_drillflow',
        'df_all_projects',
    ];

    /**
     * Default attribute values in memory for newly instantiated models (including factories).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'can_access_coreflow' => true,
        'can_access_drillflow' => false,
        'df_all_projects' => false,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'can_access_coreflow' => 'boolean',
            'can_access_drillflow' => 'boolean',
            'df_all_projects' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            if ($user->contractor_id !== null) {
                $user->can_access_coreflow = false;
                $user->df_all_projects = false;
            }
        });
    }

    // Relación: Un usuario pertenece a una Sede
    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class);
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class, 'contractor_id');
    }

    public function drillFlowProyectos(): BelongsToMany
    {
        return $this->belongsToMany(Proyecto::class, 'df_proyecto_user', 'user_id', 'proyecto_id')
            ->withTimestamps();
    }

    public function isContractor(): bool
    {
        return $this->contractor_id !== null;
    }

    public function isInternalTorex(): bool
    {
        return $this->contractor_id === null;
    }

    public function canAccessCoreFlow(): bool
    {
        return (bool) ($this->is_active ?? true)
            && is_null($this->contractor_id)
            && (bool) ($this->can_access_coreflow ?? true);
    }

    public function canAccessDrillFlow(): bool
    {
        return (bool) config('drillflow.enabled')
            && (bool) ($this->is_active ?? true)
            && ((bool) $this->can_access_drillflow || $this->hasRole('super_admin'));
    }

    /**
     * @return Collection<int, int>
     */
    public function accessibleDrillFlowProyectoIds(): Collection
    {
        if ($this->isInternalTorex() && ((bool) $this->df_all_projects || $this->hasRole('super_admin'))) {
            return Proyecto::query()->pluck('proyectos.id');
        }

        return $this->drillFlowProyectos()->pluck('proyectos.id');
    }

    // Configuración obligatoria del Activitylog
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()          // Registra cualquier cambio en los campos definidos en $fillable
            ->logOnlyDirty()         // Solo crea un registro en la BD si los datos realmente cambiaron
            ->dontSubmitEmptyLogs(); // Evita guardar registros vacíos si se da clic en "Guardar" sin alterar nada
    }

    // Permiso para entrar al panel de Filament correspondiente
    public function canAccessPanel(Panel $panel): bool
    {
        return match ($panel->getId()) {
            'admin' => $this->canAccessCoreFlow(),
            'drillflow' => $this->canAccessDrillFlow(),
            default => false,
        };
    }
}
