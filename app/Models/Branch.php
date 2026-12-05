<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'address',
        'active',
        'retired_at',
        'dicom_aet',
        'dicom_host',
        'dicom_port',
        'dicom_notes',
    ];

    protected function casts(): array
    {
        return [
            'dicom_port' => 'integer',
            'active' => 'boolean',
            'retired_at' => 'datetime',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function studies(): HasMany
    {
        return $this->hasMany(Study::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function incomeEntries(): HasMany
    {
        return $this->hasMany(IncomeEntry::class);
    }

    public function expenseEntries(): HasMany
    {
        return $this->hasMany(ExpenseEntry::class);
    }

    public function materialStocks(): HasMany
    {
        return $this->hasMany(MaterialStock::class);
    }

    public function materialEntries(): HasMany
    {
        return $this->hasMany(MaterialEntry::class);
    }

    /** Plantilla asignada a la unidad. La usa el kiosco público para no ofrecer sedes vacías. */
    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }
}
