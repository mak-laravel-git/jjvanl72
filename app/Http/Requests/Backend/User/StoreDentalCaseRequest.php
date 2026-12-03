<?php

namespace App\Http\Requests\Backend\User;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDentalCaseRequest extends FormRequest
{
    use ValidatesDentalCasePayload;

    public function authorize(): bool
    {
        return $this->user()?->can('cases.create') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->prepareCasePayload();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->caseRules(),
            // Optional: the create page reserves one so the PDF can print it.
            'case_number' => [
                'nullable',
                'string',
                'regex:/^ADX-\d{5}$/',
                Rule::unique('dental_cases', 'case_number'),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...$this->caseMessages(),
            'case_number.unique' => 'That Case ID was just taken. A new one was assigned — please save again.',
            'case_number.regex' => 'The Case ID format is invalid.',
        ];
    }

    /**
     * @return list<\Closure>
     */
    public function after(): array
    {
        return $this->caseAfterValidation();
    }
}
