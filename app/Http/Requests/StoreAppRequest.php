<?php

namespace App\Http\Requests;

use App\Support\Templates;
use AppForge\Schema\Contract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreAppRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'templateId' => ['required', 'string', Rule::in(Templates::ids())],

            'sourceUrl' => ['present', 'nullable', 'string', 'url:http,https', 'max:2048'],
            'category' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in(Contract::vocabulary('businessCategories')),
            ],

            'businessProfileId' => [
                'sometimes',
                'nullable',
                'string',
                Rule::exists('business_profiles', 'id')->where(
                    'organization_id',
                    $this->user()?->organization_id,
                ),
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $category = $this->input('category');
                $template = Templates::find((string) $this->input('templateId'));

                if (! is_string($category) || $template === null) {
                    return;
                }

                $industry = Contract::BUSINESS_CATEGORY_INDUSTRY[$category] ?? null;
                if ($industry !== null && $industry !== $template['industry']) {
                    $validator->errors()->add(
                        'templateId',
                        'That starting point is not made for this kind of business.',
                    );
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Give the app a name.',
            'name.min' => 'Give the app a name.',
            'templateId.required' => 'Pick a starting point.',
            'templateId.in' => 'That starting point is not available.',
            'category.in' => 'That business type is not available.',
            'businessProfileId.exists' => 'Those saved business details are not available.',
            'sourceUrl.url' => 'Enter a valid website address.',
        ];
    }
}
