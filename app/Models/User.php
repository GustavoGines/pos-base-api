<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Concerns\SchemaSafeSoftDeletes;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SchemaSafeSoftDeletes;

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('visible', function (Builder $builder) {
            $builder->where('is_system', false);
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'pin',
        'pin_lookup',
        'permissions',
        'session_token',
        'deleted_by_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'pin',
        'pin_lookup',
        'session_token',  // Nunca exponer el token en respuestas de listado de users
    ];

    public static function computePinLookup(string $plainPin): string
    {
        return hash_hmac('sha256', trim($plainPin), (string) config('app.key', 'caja4u-pos'));
    }

    /**
     * Calcula el `pin_lookup` vigente y sincroniza silenciosamente a todo usuario
     * (activo, de sistema o en Papelera) cuyo hash bcrypt coincida pero tenga `pin_lookup`
     * nulo o firmado con un `APP_KEY` anterior.
     */
    public static function syncPinLookupForMatchingUsers(string $plainPin): string
    {
        $cleanPin = trim($plainPin);
        $lookup = self::computePinLookup($cleanPin);

        if (! SchemaSafeSoftDeletes::usersHasPinLookup()) {
            return $lookup;
        }

        $candidates = self::withoutGlobalScope('visible')
            ->withTrashed()
            ->whereNotNull('pin')
            ->where(function (Builder $query) use ($lookup) {
                $query->whereNull('pin_lookup')
                    ->orWhere('pin_lookup', '!=', $lookup);
            })
            ->get();

        foreach ($candidates as $candidate) {
            if (Hash::check($cleanPin, (string) $candidate->pin)) {
                $candidate->forceFill(['pin_lookup' => $lookup])->saveQuietly();
            }
        }

        return $lookup;
    }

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
            'permissions' => 'array',
        ];
    }

    public function customerTransactions(): HasMany
    {
        return $this->hasMany(CustomerTransaction::class);
    }

    public function cashShifts(): HasMany
    {
        return $this->hasMany(CashShift::class);
    }

    public function mpTransactions(): HasMany
    {
        return $this->hasMany(MpTransaction::class);
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'deleted_by_id')->withoutGlobalScope('visible')->withTrashed();
    }

    /**
     * Determina si el usuario posee rol administrativo.
     */
    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /**
     * Determina si el usuario cuenta con un permiso específico o permiso maestro.
     */
    public function hasPermission(string $permission): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        $perms = $this->permissions;
        if (! is_array($perms)) {
            return false;
        }

        return in_array('all', $perms, true) || in_array($permission, $perms, true);
    }

    /**
     * Determina si el usuario cuenta con al menos uno de los permisos provistos.
     *
     * @param  array<int, string>  $permissions
     */
    public function hasAnyPermission(array $permissions): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        foreach ($permissions as $permission) {
            if ($this->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }
}
