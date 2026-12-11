<?php

declare(strict_types=1);

namespace App\Domain\Social\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\Uuid7;
use App\Domain\Social\Enums\ReportCategory;
use App\Domain\Social\Enums\ReportStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string|null $reporter_id
 * @property string $reported_id
 * @property string|null $evidence_message_id
 * @property ReportCategory $category
 * @property string|null $notes
 * @property ReportStatus $status
 * @property string|null $resolved_by
 */
class UserReport extends Model
{
    protected $table = 'user_reports';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'category' => ReportCategory::class,
            'status' => ReportStatus::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $m) {
            if (empty($m->id)) {
                $m->id = Uuid7::toString();
            }
        });
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function reported(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_id');
    }
}
