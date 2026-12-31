<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ExportComplaintsExcelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Periode ekspor:
     * - daily: `date` (Y-m-d)
     * - monthly: `month` (1-12) + `year`
     * - quarterly: `quarter` (1-4) + `year`
     * - yearly: `year`
     *
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'period' => 'required|in:daily,monthly,quarterly,yearly',
            'date' => 'required_if:period,daily|nullable|date_format:Y-m-d',
            'year' => 'required_if:period,monthly,quarterly,yearly|nullable|integer|between:1900,2200',
            'month' => 'required_if:period,monthly|nullable|integer|between:1,12',
            'quarter' => 'required_if:period,quarterly|nullable|integer|between:1,4',
        ];
    }
}
