<?php

namespace App\Http\Requests\Report;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

class TopProductsReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Gate "view-reports" on the route
    }

    public function rules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /** Start of the "from" day (UTC). */
    public function from(): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $this->validated('from'))->startOfDay();
    }

    /** End of the "to" day (UTC) – the range is inclusive. */
    public function to(): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $this->validated('to'))->endOfDay();
    }
}
