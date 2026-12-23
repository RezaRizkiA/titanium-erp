<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class CompanyProfile extends Model
{
    use LogsActivity;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'tax_id',
        'email',
        'phone',
        'address',
        'currency_code',
        'logo_path',
    ];

    public static function current(): self
    {
        $profile = static::query()->find(1);

        if ($profile !== null) {
            return $profile;
        }

        return static::query()->forceCreate([
            'id' => 1,
            'name' => 'PT Titanium Jaya Distribusi',
            'currency_code' => 'IDR',
        ]);
    }

    public function logoUrl(): ?string
    {
        return $this->logo_path !== null
            ? Storage::disk('public')->url($this->logo_path)
            : null;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('CompanyProfile')
            ->logOnly(['name', 'tax_id', 'email', 'phone', 'address', 'currency_code', 'logo_path'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
