<?php

namespace App\Storage;

/**
 * Shape checks for Cloudflare R2 S3 credentials, so a wrong paste is caught when it is saved
 * instead of surfacing later as a failed upload ("Unauthorized" from R2, which the browser only
 * reports as a network error).
 *
 *   Account ID         32 hex characters (also part of the endpoint URL)
 *   Access key ID      32 hex characters
 *   Secret access key  64 hex characters (shown once, when the API token is created)
 *
 * The access key ID field shows a shortened "abc123…" of the saved value; that placeholder
 * means "keep the saved one" and is not validated.
 */
class R2Keys
{
    /** Validation rules for the four fields; `$accountRequired` for forms where R2 is optional. */
    public static function rules(string $accountRequired = 'nullable'): array
    {
        return [
            'account_id' => [$accountRequired, 'nullable', 'string', 'regex:/^[a-f0-9]{32}$/i'],
            'access_key_id' => ['nullable', 'string', 'max:128', function (string $attr, mixed $value, \Closure $fail) {
                if (is_string($value) && $value !== '' && ! str_ends_with($value, '…') && ! preg_match('/^[a-f0-9]{32}$/i', $value)) {
                    $fail('The access key ID is 32 letters and numbers (0–9, a–f). Copy it from the R2 API token.');
                }
            }],
            'secret_access_key' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/i'],
        ];
    }

    public static function messages(): array
    {
        return [
            'account_id.regex' => 'The account ID is 32 letters and numbers (0–9, a–f). It is in your R2 endpoint URL.',
            'secret_access_key.regex' => 'The secret access key is 64 letters and numbers (0–9, a–f), twice as long as the access key ID. Cloudflare shows it only once, when the API token is created; if you no longer have it, create a new token.',
        ];
    }

    /** Catches the same value pasted into two fields. Returns a message, or null when fine. */
    public static function duplicate(?string $accountId, ?string $accessKeyId, ?string $secret): ?string
    {
        $akid = ($accessKeyId !== null && ! str_ends_with($accessKeyId, '…')) ? strtolower($accessKeyId) : null;
        $acc = $accountId !== null ? strtolower($accountId) : null;
        if ($akid && $acc && $akid === $acc) {
            return 'The access key ID is the same as the account ID. Paste the access key ID from the R2 API token instead.';
        }
        if ($secret && $akid && str_starts_with(strtolower($secret), $akid)) {
            return 'The secret access key looks like the access key ID. Paste the secret from the R2 API token.';
        }

        return null;
    }
}
