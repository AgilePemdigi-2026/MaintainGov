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
        try {
            $requested = $requested === null
                ? null
                : BatchFingerprint::normalizeAppKey($requested);

            $appId = isset($metadata['app_id'])
                ? BatchFingerprint::normalizeAppKey($metadata['app_id'])
                : null;

            $packageName = isset($metadata['package_name'])
                ? BatchFingerprint::normalizeAppKey($metadata['package_name'])
                : null;

        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'app_key' => $e->getMessage(),
            ]);
        }

        // Both identifiers must agree when both are supplied.
        // app_name is display metadata, not an application identity.
        if ($appId !== null && $packageName !== null && $appId !== $packageName) {
            throw ValidationException::withMessages([
                'app_key' => 'Kolom app_id dan package_name pada CSV tidak konsisten.',
            ]);
        }

        $declared = $appId ?? $packageName;

        if (
            $requested !== null
            && $declared !== null
            && $requested !== $declared
        ) {
            throw ValidationException::withMessages([
                'app_key' => 'Identitas aplikasi berbeda dari metadata CSV.',
            ]);
        }

        return $requested ?? $declared;
    }
}
