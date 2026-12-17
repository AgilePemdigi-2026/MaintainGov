<?php

namespace App\Http\Requests;

use App\Services\Maintenance\MaintenanceIssueService;
use Illuminate\Validation\Rule;

class ListMaintenanceIssueRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', Rule::in(MaintenanceIssueService::statuses())],
            'assigned_to_me' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:200'],
            'modul' => ['sometimes', 'nullable', 'string', 'max:100'],
            'severity' => ['sometimes', 'nullable', 'string', 'max:20'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
