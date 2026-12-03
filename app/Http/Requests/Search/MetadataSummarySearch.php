<?php

namespace App\Http\Requests\Search;

use App\Http\Requests\BaseFormRequest;
use App\Services\Search\MetadataSummarySearch as MetadataSummarySearchService;

class MetadataSummarySearch extends BaseFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array|string>
     */

    protected function prepareForValidation(): void
    {
        $terms = $this->input('terms');

        if (is_array($terms)) {
            $this->merge([
                'terms' => array_map(
                    fn ($term) => is_string($term) ? trim($term) : $term,
                    $terms
                ),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            // The comparison view may list datasets before any term is added.
            'terms' => ['required_without:dataset_ids', 'array', 'max:'.(int) config('typesense.summary_embedding_config.max_terms', 6)],
            'terms.*' => [
                'required',
                'string',
                'min:2',
                'max:100',
                'distinct:ignore_case',
                'regex:/^[^<>${}`\x00]*$/',
            ],
            'match' => ['nullable', 'in:'.MetadataSummarySearchService::MATCH_ALL.','.MetadataSummarySearchService::MATCH_ANY],
            'dataset_ids' => ['nullable', 'array', 'max:'.(int) config('typesense.summary_embedding_config.max_datasets', 50)],
            'dataset_ids.*' => ['integer', 'min:1'],
        ];
    }
}
