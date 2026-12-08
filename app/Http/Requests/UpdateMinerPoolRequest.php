<?php

namespace App\Http\Requests;

use App\Rules\StratumUrl;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMinerPoolRequest extends FormRequest
{
    /**
     * Ownership check runs BEFORE validation, so a user probing someone
     * else's miner gets 403 regardless of what they send.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('miner')) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'pool_url' => ['required', 'string', new StratumUrl],
        ];
    }
}
