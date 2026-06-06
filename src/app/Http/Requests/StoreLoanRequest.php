<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreLoanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // book_id is a string to support multiple ID formats:
            //   - Open Library IDs (e.g. "OL82563W")
            //   - ISBN-10/13 (e.g. "9780439708180")
            //   - Numeric IDs (legacy compatibility)
            'book_id' => ['required', 'string', 'min:1', 'max:64'],
        ];
    }
}
