<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Domains\Billing\Enums\ProjectStatus;
use App\Domains\Reception\Models\Acceptance;
use App\Domains\Referrer\Models\Referrer;
use App\Domains\User\Models\User;
use App\Traits\Searchable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Many acceptances of one referrer, billed together. The project owns its invoices, and each
 * invoice covers the acceptances finance picked for it.
 *
 * Screens that show an invoice read `owner.fullName` and `owner.billingInfo`, so a project offers
 * both: its own name, and the referrer's billing details (the referrer is who pays).
 *
 * @property int $id
 * @property string $name
 * @property int $referrer_id
 * @property ProjectStatus $status
 * @property string|null $reference_no
 * @property string|null $notes
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read string $fullName
 * @property-read array<array-key, mixed>|null $billingInfo
 * @property-read int|null $acceptances_count withCount alias
 * @property-read int|null $invoiced_count withCount alias
 * @property-read int|null $invoices_count withCount alias
 */
class Project extends Model
{
    use Searchable;

    protected $fillable = [
        'name',
        'referrer_id',
        'status',
        'reference_no',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'status' => ProjectStatus::class,
    ];

    /** The billing details come from the referrer wherever a project is shown as an owner. */
    protected $with = ['referrer'];

    protected $appends = ['fullName', 'billingInfo'];

    /** @var list<string> */
    protected $searchable = [
        'name',
        'reference_no',
        'referrer.fullName',
    ];

    public function getFullNameAttribute(): string
    {
        return $this->name;
    }

    /** @return array<array-key, mixed>|null */
    public function getBillingInfoAttribute(): ?array
    {
        return $this->referrer?->billingInfo;
    }

    /** @return BelongsTo<Referrer, $this> */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Referrer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<Acceptance, $this> */
    public function acceptances(): HasMany
    {
        return $this->hasMany(Acceptance::class);
    }

    /** @return MorphMany<Invoice, $this> */
    public function invoices(): MorphMany
    {
        return $this->morphMany(Invoice::class, 'owner');
    }

    public function isOpen(): bool
    {
        return $this->status === ProjectStatus::OPEN;
    }
}
