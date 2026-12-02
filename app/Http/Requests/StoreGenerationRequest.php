<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The generation parameters, validated the same way for the live estimate and for submitting. */
final class StoreGenerationRequest extends FormRequest
{
    public const array SIZES = ['1024x1024', '1536x1024', '1024x1536'];

    public const array QUALITIES = ['low', 'medium', 'high'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Laravel counts code points, like Pixelforge does.
            'prompt' => ['required', 'string', 'max:4000'],
            'size' => ['required', Rule::in(self::SIZES)],
            'quality' => ['required', Rule::in(self::QUALITIES)],
            'reference_images' => ['array', 'max:4'],
            'reference_images.*' => ['string', 'url:http,https', 'max:2048'],
            // The maximum the user saw; only submitting needs it.
            'quoted_max_n' => [Rule::requiredIf($this->routeIs('generations.store')), 'integer', 'min:0'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'reference_images.max' => 'Use at most 4 reference images.',
            'reference_images.*.url' => 'Enter a full http(s) image URL.',
        ];
    }

    /** @return array{prompt: string, size: string, quality: string, reference_images: list<string>} */
    public function generation(): array
    {
        return [
            'prompt' => $this->string('prompt')->value(),
            'size' => $this->string('size')->value(),
            'quality' => $this->string('quality')->value(),
            'reference_images' => array_values(array_filter($this->array('reference_images'), is_string(...))),
        ];
    }

    protected function prepareForValidation(): void
    {
        // Blank reference rows are ignored. Keys are kept, so an error still points at the input it belongs to.
        if (is_array($references = $this->input('reference_images'))) {
            $this->merge(['reference_images' => array_filter($references, fn (mixed $url): bool => $url !== null && $url !== '')]);
        }
    }
}
