<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LegalDocument extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'code',
        'content',
        'version',
        'active',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Todo documento nace con su versión 1 congelada.
        static::created(fn (self $doc) => $doc->publishVersion());
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(LegalDocumentVersion::class)->orderBy('version');
    }

    /**
     * La versión inmutable que corresponde al texto vigente. Si falta (documento anterior a
     * M-010 que la migración no alcanzó), se congela en este momento.
     */
    public function currentVersion(): LegalDocumentVersion
    {
        return $this->versions()->where('version', $this->version)->first()
            ?? $this->publishVersion();
    }

    /** Congela el texto vigente como la versión `$this->version`. */
    public function publishVersion(?int $userId = null): LegalDocumentVersion
    {
        return LegalDocumentVersion::create([
            'legal_document_id' => $this->id,
            'version' => $this->version,
            'title' => $this->title,
            'content' => $this->content,
            'content_hash' => hash('sha256', $this->content),
            'created_by' => $userId,
        ]);
    }
}
