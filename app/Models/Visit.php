<?php

namespace App\Models;

use App\Services\PatientDoctorAssignment;
use App\Support\Currency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class Visit extends Model
{
    public const TYPE_OPTIONS = ['treatment' => 'მკურნალობა', 'consultation' => 'კონსულტაცია', 'diagnostic' => 'დიაგნოსტიკა'];

    public function getTypeLabelAttribute(): string
    {
        return self::TYPE_OPTIONS[$this->visit_type] ?? $this->visit_type;
    }

    public const DISCOUNT_REASONS = [
        'employee' => 'თანამშრომელი',
        'employee_family' => 'თანამშრომლის ოჯახის წევრი',
        'management' => 'მენეჯმენტის გადაწყვეტილება',
        'gift' => 'საჩუქარი / უფასო მომსახურება',
        'promotion' => 'აქცია',
        'compensation' => 'კომპენსაცია / განმეორებითი მკურნალობა',
        'vip' => 'VIP / განსაკუთრებული შემთხვევა',
        'other' => 'სხვა',
    ];

    public const CONSULTATION_SOURCES = [
        'our_patient' => 'ჩვენი პაციენტი',
        'other_clinic' => 'სხვა კლინიკიდან',
        'israeli' => 'ისრაელი',
    ];

    protected $fillable = [
        'israeli_without_payment',
        'patient_id',
        'doctor_id',
        'visit_date',
        'visit_type',
        'consultation_source',
        'consultation_fee',
        'owner_split_override',
        'treatment_estimate_id',
        'treatment_estimate_option_id',
        'total_price',
        'currency',
        'discount_amount',
        'discount_type',
        'discount_value',
        'discount_reason',
        'discount_comment',
        'complaint',
        'diagnosis',
        'treatment_notes',
        'doctor_notes',
        'comment',
        'notes',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'israeli_without_payment' => 'boolean',
            'visit_date' => 'date',
            'consultation_fee' => 'decimal:2',
            'total_price' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'discount_value' => 'decimal:2',
            'cancelled_at' => 'datetime',
        ];
    }

    public function save(array $options = [])
    {
        if (! $this->israeli_without_payment && (! $this->exists || ! $this->isDirty('israeli_without_payment'))) {
            return parent::save($options);
        }

        return \App\Services\IsraeliFinanceBalanceLock::transaction(function () use ($options) {
            // Same order as salary finalization; mode changes cannot race a finalized snapshot.
            Doctor::whereKey(array_filter([$this->doctor_id, $this->getOriginal('doctor_id')]))->orderBy('id')->lockForUpdate()->get();
            $stored = $this->exists ? self::withCancelled()->whereKey($this->id)->lockForUpdate()->firstOrFail() : null;
            app(\App\Services\VisitWithoutPayment::class)->validateVisit($this, $stored);

            return parent::save($options);
        });
    }

    protected static function booted(): void
    {
        static::addGlobalScope('not_cancelled', function (Builder $query): void {
            // Migrations can query Visit before adding the cancellation column.
            // Cache only a positive result; an early negative must not disable filtering.
            if (app()->bound('visits.cancellation-column-ready') || Schema::hasColumn('visits', 'cancelled_at')) {
                app()->instance('visits.cancellation-column-ready', true);
                $query->whereNull('visits.cancelled_at');
            }
        });

        static::saving(function (Visit $visit): void {
            $visit->visit_type = $visit->visit_type ?: 'treatment';
            $visit->currency = $visit->currency ?: Currency::DEFAULT;

            if (! Currency::isSupported($visit->currency)) {
                throw ValidationException::withMessages(['currency' => 'არჩეული ვალუტა არასწორია.']);
            }

            if (! array_key_exists($visit->visit_type, self::TYPE_OPTIONS)) {
                throw ValidationException::withMessages([
                    'visit_type' => 'ვიზიტის ტიპი არასწორია.',
                ]);
            }

            if ($visit->owner_split_override !== null && ! in_array($visit->owner_split_override, ['on', 'off'], true)) {
                throw ValidationException::withMessages(['owner_split_override' => 'Owner Split რეჟიმი არასწორია.']);
            }

            if ($visit->visit_type === 'consultation') {
                $visit->treatment_estimate_id = null;
                $visit->treatment_estimate_option_id = null;
                $visit->consultation_source = $visit->consultation_source ?: 'our_patient';
                $visit->consultation_fee ??= 0;
            } else {
                $visit->consultation_source = $visit->visit_type === 'diagnostic' ? ($visit->consultation_source ?: 'our_patient') : null;
                $visit->consultation_fee = 0;
            }

            if ($visit->consultation_source !== null && ! array_key_exists($visit->consultation_source, self::CONSULTATION_SOURCES)) {
                throw ValidationException::withMessages([
                    'consultation_source' => 'აირჩიეთ კონსულტაციის სწორი წყარო.',
                ]);
            }

            if (self::toCents($visit->consultation_fee) < 0) {
                throw ValidationException::withMessages([
                    'consultation_fee' => 'კონსულტაციის ფასი უარყოფითი ვერ იქნება.',
                ]);
            }

            if ($visit->treatment_estimate_id !== null) {
                $estimateMatchesPatient = TreatmentEstimate::query()
                    ->whereKey($visit->treatment_estimate_id)
                    ->where('patient_id', $visit->patient_id)
                    ->exists();

                if (! $estimateMatchesPatient) {
                    throw ValidationException::withMessages([
                        'treatment_estimate_id' => 'გეგმა არჩეულ პაციენტს არ ეკუთვნის.',
                    ]);
                }
            }

            if ($visit->treatment_estimate_option_id !== null) {
                $optionMatchesEstimate = TreatmentEstimateOption::query()
                    ->whereKey($visit->treatment_estimate_option_id)
                    ->where('treatment_estimate_id', $visit->treatment_estimate_id)
                    ->exists();

                if (! $optionMatchesEstimate) {
                    throw ValidationException::withMessages([
                        'treatment_estimate_option_id' => 'არჩეული ვარიანტი გეგმას არ ეკუთვნის.',
                    ]);
                }
            }

            $visit->discount_type = $visit->discount_type ?: 'amount';

            if (! in_array($visit->discount_type, ['amount', 'percent'], true)) {
                throw ValidationException::withMessages([
                    'discount_type' => 'ფასდაკლების ტიპი არასწორია.',
                ]);
            }

            if ((! $visit->exists) && (! $visit->isDirty('discount_value')) && $visit->isDirty('discount_amount')) {
                $visit->discount_value = $visit->discount_amount;
            }

            $visit->discount_value ??= 0;

            if (self::toCents($visit->discount_value) < 0) {
                throw ValidationException::withMessages([
                    'discount_value' => 'ფასდაკლება უარყოფითი ვერ იქნება.',
                ]);
            }

            if (($visit->discount_type === 'percent') && ((float) $visit->discount_value > 100)) {
                throw ValidationException::withMessages([
                    'discount_value' => 'ფასდაკლების პროცენტი 100-ზე მეტი ვერ იქნება.',
                ]);
            }

            $visit->discount_amount = $visit->calculateDiscountAmount();
            $visit->discount_reason = filled($visit->discount_reason) ? $visit->discount_reason : null;
            $visit->discount_comment = filled($visit->discount_comment) ? trim($visit->discount_comment) : null;

            $isFullDiscount = $visit->discount_type === 'percent' && (float) $visit->discount_value === 100.0;
            if (! $isFullDiscount) {
                $visit->discount_reason = null;
                $visit->discount_comment = null;
            }

            if ($visit->discount_reason !== null && ! array_key_exists($visit->discount_reason, self::DISCOUNT_REASONS)) {
                throw ValidationException::withMessages(['discount_reason' => 'ფასდაკლების მიზეზი არასწორია.']);
            }
            if ($isFullDiscount && (! $visit->exists || $visit->isDirty(['discount_type', 'discount_value', 'discount_reason', 'discount_comment']))) {
                if ($visit->discount_reason === null) {
                    throw ValidationException::withMessages(['discount_reason' => '100%-იანი ფასდაკლებისთვის აირჩიეთ მიზეზი.']);
                }
                if ($visit->discount_reason === 'other' && blank($visit->discount_comment)) {
                    throw ValidationException::withMessages(['discount_comment' => 'მიუთითეთ ფასდაკლების მიზეზი.']);
                }
            }

            if (($visit->total_price !== null) && (self::toCents($visit->total_price) < 0)) {
                throw ValidationException::withMessages([
                    'total_price' => 'მომსახურების სრული ღირებულება უარყოფითი ვერ იქნება.',
                ]);
            }

            if (self::toCents($visit->discount_amount) < 0) {
                throw ValidationException::withMessages([
                    'discount_amount' => 'ფასდაკლება უარყოფითი ვერ იქნება.',
                ]);
            }

            if ($visit->total_price === null) {
                return;
            }

            if (self::toCents($visit->discount_amount) > self::toCents($visit->total_price)) {
                throw ValidationException::withMessages([
                    'discount_amount' => 'ფასდაკლება მომსახურების სრულ ღირებულებას ვერ გადააჭარბებს.',
                ]);
            }

            $paidAmount = $visit->exists
                ? $visit->payments()->where('currency', $visit->currency)->sum('amount')
                : 0;

            if (self::toCents($paidAmount) > self::toCents($visit->net_amount)) {
                throw ValidationException::withMessages([
                    'discount_amount' => 'ფასდაკლების შემდეგ გადასახდელი თანხა უკვე გადახდილ თანხაზე ნაკლები ვერ იქნება.',
                ]);
            }
        });

        static::saved(function (Visit $visit): void {
            if ($visit->visit_type === 'consultation' || $visit->treatmentCaseItems()->exists()) {
                app(PatientDoctorAssignment::class)->assignFromVisit($visit);
            }
        });
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function scopeWithCancelled(Builder $query): Builder
    {
        return $query->withoutGlobalScope('not_cancelled');
    }

    public function getIsCancelledAttribute(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function treatmentCaseItems(): HasMany
    {
        return $this->hasMany(VisitTreatmentCase::class);
    }

    public function usesOwnerSplit(): bool
    {
        if (! $this->doctor?->isOwnerSplitDoctor()) {
            return false;
        }

        if ($this->owner_split_override === 'on') {
            return true;
        }

        if ($this->owner_split_override === 'off') {
            return false;
        }

        $items = $this->relationLoaded('treatmentCaseItems')
            ? $this->treatmentCaseItems
            : $this->treatmentCaseItems()->with('treatmentCase')->get();

        return $items->contains(fn (VisitTreatmentCase $item): bool => (bool) $item->treatmentCase?->triggers_owner_split);
    }

    public function treatmentCases(): BelongsToMany
    {
        return $this->belongsToMany(TreatmentCase::class, 'visit_treatment_cases')
            ->withPivot(['quantity', 'unit_price', 'teeth', 'comment'])
            ->withTimestamps();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** Display historical linked Israeli receipts without changing settlement or debt rules. */
    public function israeliReceipts(): HasMany
    {
        return $this->hasMany(PartnerPatientPayment::class)->whereNull('cancelled_at');
    }

    /** Batch the existing CT settlement calculation for the Dashboard table. */
    public function scopeWithRoutedPaidAmount(Builder $query): Builder
    {
        return $query->addSelect(['routed_paid_amount' => DB::query()->selectRaw("
            COALESCE((SELECT SUM(p.amount) FROM payments p
                WHERE p.visit_id = visits.id AND p.currency = visits.currency AND p.deleted_at IS NULL), 0)
            + COALESCE((SELECT SUM(a.settled_amount) FROM visit_payment_allocations a
                JOIN partner_patient_payments pp ON pp.id = a.partner_patient_payment_id
                WHERE a.visit_id = visits.id AND a.currency = visits.currency AND pp.deleted_at IS NULL), 0)
        ")]);
    }

    public function productSales(): HasMany
    {
        return $this->hasMany(ProductSale::class);
    }

    /** @param array<int|string, array<string, mixed>> $items */
    public static function totalFromTreatmentItemState(array $items, mixed $legacyTotal = null, mixed $additionalAmount = 0, string $baseCurrency = Currency::DEFAULT): float
    {
        $total = round((float) $additionalAmount + collect($items)->sum(function (array $item) use ($baseCurrency): float {
            $hasService = filled($item['treatment_case_id'] ?? null) || filled($item['custom_service_name'] ?? null);
            $quantity = $hasService && blank($item['quantity'] ?? null)
                ? 1
                : (int) ($item['quantity'] ?? 0);

            $nativeTotal = $quantity * (float) ($item['unit_price'] ?? 0);
            $currency = $item['currency'] ?? $baseCurrency;

            return $nativeTotal * ($currency === $baseCurrency ? 1 : (float) ($item['exchange_rate'] ?? 0));
        }), 2);

        if ($total === 0.0 && $items !== [] && (float) $legacyTotal > 0) {
            return round((float) $legacyTotal, 2);
        }

        return $total;
    }

    public function syncTreatmentItemsTotal(): void
    {
        $items = $this->treatmentCaseItems()->get(['quantity', 'unit_price', 'currency', 'exchange_rate'])
            ->map->only(['quantity', 'unit_price', 'currency', 'exchange_rate'])->all();
        $total = self::totalFromTreatmentItemState(
            $items,
            $this->total_price,
            $this->visit_type === 'consultation' ? $this->consultation_fee : 0,
            $this->currency ?: Currency::DEFAULT,
        );

        if ((float) $this->total_price !== $total) {
            $this->forceFill(['total_price' => $total])->saveQuietly();
        }
    }

    public function treatmentEstimate(): BelongsTo
    {
        return $this->belongsTo(TreatmentEstimate::class);
    }

    public function treatmentEstimateOption(): BelongsTo
    {
        return $this->belongsTo(TreatmentEstimateOption::class);
    }

    public function treatmentEstimates(): HasMany
    {
        return $this->hasMany(TreatmentEstimate::class);
    }

    public function getPaidAmountAttribute(): float
    {
        if ($this->is_cancelled) {
            return 0.0;
        }

        if ($this->exists && $this->patient?->isIsraelPartner()
            && app(\App\Services\VisitPaymentRouting::class)->gross($this)['ct'] > 0) {
            return app(\App\Services\VisitPaymentRouting::class)->paid($this);
        }

        $sum = $this->relationLoaded('payments')
            ? $this->payments->where('currency', $this->currency)->sum('amount')
            : $this->payments()->where('currency', $this->currency)->sum('amount');

        return round((float) $sum, 2);
    }

    public function getGrossAmountAttribute(): ?float
    {
        if ($this->is_cancelled) {
            return 0.0;
        }

        return $this->total_price === null ? null : round((float) $this->total_price, 2);
    }

    public function getNetAmountAttribute(): ?float
    {
        if ($this->is_cancelled) {
            return 0.0;
        }

        if ($this->total_price === null) {
            return null;
        }

        return round((float) $this->total_price - (float) $this->discount_amount, 2);
    }

    public function getRemainingAmountAttribute(): ?float
    {
        if ($this->israeli_without_payment) { return 0.0; }
        if ($this->net_amount === null) {
            return null;
        }

        if ($this->patient?->isIsraelPartner()
            && app(\App\Services\VisitPaymentRouting::class)->gross($this)['ct'] <= 0) {
            return 0.0;
        }

        return round($this->net_amount - $this->paid_amount, 2);
    }

    public function getPaymentStatusAttribute(): string
    {
        if ($this->israeli_without_payment) { return 'without_payment'; }
        if ($this->net_amount === null) {
            return 'unpriced';
        }

        if (($this->gross_amount > 0) && ($this->net_amount === 0.0)) {
            return 'free';
        }

        return $this->remaining_amount <= 0 ? 'paid' : 'due';
    }

    public function getDiscountDisplayAttribute(): string
    {
        if ($this->discount_type === 'percent') {
            return number_format((float) $this->discount_value, 2).'% ('.Currency::format($this->discount_amount, $this->currency).')';
        }

        return Currency::format($this->discount_amount, $this->currency);
    }

    public function calculateDiscountAmount(): float
    {
        if ($this->discount_type === 'percent') {
            if ($this->total_price === null) {
                return 0.0;
            }

            return round((float) $this->total_price * (float) $this->discount_value / 100, 2);
        }

        return round((float) ($this->discount_value ?? $this->discount_amount ?? 0), 2);
    }

    private static function toCents(mixed $amount): int
    {
        return (int) round((float) ($amount ?? 0) * 100);
    }
}
