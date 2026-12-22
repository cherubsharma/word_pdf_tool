<?php

namespace App\Http\Requests\Owner;

use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Validates the Owner Analytics date filter.
 *
 * Authorization is enforced by route middleware (auth + active + role:owner).
 * On invalid input the user is redirected to the default view with errors.
 */
class AnalyticsFilterRequest extends FormRequest
{
    public const DEFAULT_RANGE = 'last_30_days';
    public const MAX_DAYS = 366;

    public const PRESETS = [
        'last_7_days'  => 'Last 7 days',
        'last_30_days' => 'Last 30 days',
        'last_90_days' => 'Last 90 days',
        'this_year'    => 'This year',
        'custom'       => 'Custom range',
    ];

    protected $redirectRoute = 'owner.analytics';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'range'      => ['nullable', 'string', 'in:' . implode(',', array_keys(self::PRESETS))],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date'   => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty() || $this->input('range') !== 'custom') {
                return;
            }

            $startRaw = $this->input('start_date');
            $endRaw   = $this->input('end_date');

            if (! $startRaw || ! $endRaw) {
                $v->errors()->add('start_date', 'Choose both a start and an end date for a custom range.');
                return;
            }

            $start = Carbon::createFromFormat('Y-m-d', $startRaw)->startOfDay();
            $end   = Carbon::createFromFormat('Y-m-d', $endRaw)->endOfDay();

            if ($startRaw !== $start->format('Y-m-d') || $endRaw !== $end->format('Y-m-d')) {
                $v->errors()->add('start_date', 'Please enter valid calendar dates.');
                return;
            }
            if ($start->gt($end)) {
                $v->errors()->add('start_date', 'The start date must be on or before the end date.');
                return;
            }
            if ($end->gt(now()->endOfDay())) {
                $v->errors()->add('end_date', 'The end date cannot be in the future.');
                return;
            }
            if ($start->diffInDays($end->copy()->startOfDay()) + 1 > self::MAX_DAYS) {
                $v->errors()->add('end_date', 'The date range cannot exceed ' . self::MAX_DAYS . ' days.');
            }
        });
    }

    /**
     * Resolve the validated filter into an inclusive range (app timezone).
     *
     * @return array{key: string, label: string, start: Carbon, end: Carbon}
     */
    public function resolvedRange(): array
    {
        $key = (string) ($this->validated('range') ?? self::DEFAULT_RANGE);
        if ($key === '') {
            $key = self::DEFAULT_RANGE;
        }

        $end = now()->endOfDay();

        $start = match ($key) {
            'last_7_days'  => now()->subDays(6)->startOfDay(),
            'last_90_days' => now()->subDays(89)->startOfDay(),
            'this_year'    => now()->startOfYear(),
            'custom'       => Carbon::createFromFormat('Y-m-d', $this->validated('start_date'))->startOfDay(),
            default        => now()->subDays(29)->startOfDay(),
        };

        if ($key === 'custom') {
            $end = Carbon::createFromFormat('Y-m-d', $this->validated('end_date'))->endOfDay();
        }

        return [
            'key'   => $key,
            'label' => self::PRESETS[$key],
            'start' => $start,
            'end'   => $end,
        ];
    }
}
