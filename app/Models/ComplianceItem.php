<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Requisito regulatorio (Alta Directiva COFEPRIS) con documento probatorio y vigencia. */
class ComplianceItem extends Model
{
    protected $fillable = ['category', 'name', 'doc_ref', 'expires_at', 'status', 'notes'];

    protected function casts(): array
    {
        return ['expires_at' => 'date'];
    }
}
