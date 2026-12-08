<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateAvatarRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Layer 1 of the upload defence. These rules inspect the file CONTENT
     * (finfo magic bytes / getimagesize), not just the client's filename:
     *  - image + mimes : detected MIME must be a raster image we accept
     *  - extensions    : client extension must also be on the allow-list
     *  - dimensions    : caps pixel count (decompression-bomb protection)
     * A PHP script renamed to .jpg fails here with a 422.
     * Layer 2 (re-encoding) lives in App\Services\AvatarProcessor.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'avatar' => [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'extensions:jpg,jpeg,png,webp',
                'max:2048', // KB
                'dimensions:min_width=64,min_height=64,max_width=4000,max_height=4000',
            ],
        ];
    }
}
