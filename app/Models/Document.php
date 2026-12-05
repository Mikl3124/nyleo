<?php

namespace App\Models;

use App\Enums\DocumentCategory;
use App\Jobs\PreparePlanPreview;
use App\Services\PlanPreview;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Document extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'category' => DocumentCategory::class,
            'visible_to_client' => 'boolean',
            'requires_validation' => 'boolean',
            'validated_at' => 'datetime',
            'change_requested_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Document $doc) {
            if ($doc->category === DocumentCategory::Plan && ! $doc->version) {
                $doc->version = (int) static::where('dossier_id', $doc->dossier_id)
                    ->where('category', DocumentCategory::Plan->value)->max('version') + 1;
            }
            if ($doc->path && ! $doc->size && Storage::disk('local')->exists($doc->path)) {
                $doc->size = Storage::disk('local')->size($doc->path);
                $doc->mime_type ??= Storage::disk('local')->mimeType($doc->path);
            }
        });

        // Plans : pages avec filigrane préparées en tâche de fond dès l'ajout (affichage immédiat chez le client).
        static::saved(function (Document $doc) {
            if ($doc->category === DocumentCategory::Plan && $doc->uploaded_by !== 'client' && $doc->path
                && ($doc->wasRecentlyCreated || $doc->wasChanged('path'))) {
                PreparePlanPreview::dispatch($doc)->afterCommit();
            }
        });

        static::deleted(function (Document $doc) {
            Storage::disk('local')->delete($doc->path);
            PlanPreview::forget($doc);
        });
    }

    public function dossier(): BelongsTo
    {
        return $this->belongsTo(Dossier::class);
    }

    public function isAwaitingValidation(): bool
    {
        return $this->requires_validation && ! $this->validated_at && ! $this->change_requested_at;
    }

    /** Plans remplacés : une version plus récente a été transmise au client dans le même dossier. */
    public function isSuperseded(): bool
    {
        if ($this->category !== DocumentCategory::Plan || ! $this->version) {
            return false;
        }

        return $this->supersedingPlan() !== null;
    }

    /** La version la plus récente qui remplace ces plans, ou null. */
    public function supersedingPlan(): ?Document
    {
        if ($this->category !== DocumentCategory::Plan || ! $this->version) {
            return null;
        }
        $plans = $this->relationLoaded('dossier') && $this->dossier?->relationLoaded('documents')
            ? $this->dossier->documents
            : static::where('dossier_id', $this->dossier_id)->where('category', DocumentCategory::Plan->value)->get();

        return $plans
            ->filter(fn (Document $d) => $d->category === DocumentCategory::Plan && $d->visible_to_client
                && $d->uploaded_by !== 'client' && $d->version > $this->version)
            ->sortByDesc('version')->first();
    }

    /** Le client peut encore valider ces plans ou demander une modification (jamais une version remplacée). */
    public function isClientActionable(): bool
    {
        return $this->isAwaitingValidation() && ! $this->isSuperseded();
    }

    /** Une modification a été demandée et n'a pas été suivie d'une validation. */
    public function hasPendingChangeRequest(): bool
    {
        return $this->change_requested_at !== null
            && (! $this->validated_at || $this->change_requested_at->gte($this->validated_at));
    }

    public function displayName(): string
    {
        return $this->name.($this->version ? ' (V'.$this->version.')' : '');
    }
}
