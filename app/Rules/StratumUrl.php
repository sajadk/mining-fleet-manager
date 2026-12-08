<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Accepts only stratum+tcp:// or stratum+ssl:// URLs of the form
 * scheme://host:port, e.g. stratum+ssl://btc.pool.example.com:443
 *
 * Parsed rather than matched with one big regex, so each requirement is
 * explicit and testable: scheme, host, port, and nothing else (no
 * credentials, path, query or fragment).
 */
class StratumUrl implements ValidationRule
{
    private const ALLOWED_SCHEMES = ['stratum+tcp', 'stratum+ssl'];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $message = 'The :attribute must be a stratum+tcp:// or stratum+ssl:// URL with a host and port.';

        if (! is_string($value) || $value === '' || strlen($value) > 255 || preg_match('/[\s\x00-\x1F\x7F]/', $value)) {
            $fail($message);

            return;
        }

        $parts = parse_url($value);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'], $parts['port'])) {
            $fail($message);

            return;
        }

        if (! in_array(strtolower($parts['scheme']), self::ALLOWED_SCHEMES, true)) {
            $fail($message);

            return;
        }

        // Reject anything beyond scheme://host:port (credentials, path, query, fragment).
        if (array_diff(array_keys($parts), ['scheme', 'host', 'port']) !== []) {
            $fail($message);

            return;
        }

        // parse_url() already returns false for ports above 65535, but it does
        // return 0 for ":0", so the lower bound must be checked here.
        $validPort = filter_var($parts['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);

        if ($validPort === false) {
            $fail($message);

            return;
        }

        $host = trim($parts['host'], '[]'); // IPv6 literals arrive as [::1]

        $validHost = filter_var($host, FILTER_VALIDATE_IP) !== false
            || (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false && str_contains($host, '.'));

        if (! $validHost) {
            $fail($message);
        }
    }
}
