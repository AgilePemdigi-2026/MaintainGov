<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ApplicationIdentity
{
    public static function resolve(
        ?string $requested,
        array $metadata
    ): ?string {
        $declared = $metadata['app_id']
            ?? $metadata['package_name']
            ?? null;

        try {
            $requested = $requested === null
                ? null
                : BatchFingerprint::normalizeAppKey($requested);

            $declared = $declared === null
                ? null
                : BatchFingerprint::normalizeAppKey($declared);

        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'app_key' => $e->getMessage(),
            ]);
        }

        if (
            $requested !== null
            && $declared !== null
            && $requested !== $declared
        ) {
            throw ValidationException::withMessages([
                'app_key' =>
                    'Identitas aplikasi berbeda dari metadata CSV.',
            ]);
        }

        return $requested ?? $declared;
    }
}
