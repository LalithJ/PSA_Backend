<?php

namespace App\Services\Jvzoo;

/**
 * JVZIPN v1 cverify check (confirmed from JVZoo's reference implementations):
 *   - take every field except cverify
 *   - sort the field NAMES alphabetically
 *   - concatenate "<value>|" for each, then append the secret key
 *   - sha1(utf8), take the first 8 hex chars, uppercase
 *   - compare with cverify (constant time)
 *
 * JVZIPN v2 uses a different scheme (five fields + secret) — not implemented here.
 */
class JvzooVerifier
{
    public function verify(array $fields, ?string $secret = null): bool
    {
        $secret = $secret ?? (string) config('jvzoo.ipn_secret');
        $provided = (string) ($fields['cverify'] ?? '');

        if ($secret === '' || $provided === '') {
            return false;
        }

        $keys = array_values(array_filter(array_keys($fields), fn ($k) => $k !== 'cverify'));
        sort($keys);

        $pop = '';
        foreach ($keys as $key) {
            $value = $fields[$key];
            if (is_array($value)) {
                $value = implode('', array_map('strval', $value));
            }
            $pop .= (string) $value . '|';
        }
        $pop .= $secret;

        $calculated = strtoupper(substr(sha1($pop), 0, 8));

        return hash_equals($calculated, strtoupper($provided));
    }
}
