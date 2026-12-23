<?php

/**
 * Protect Collector Base diagnostics and the final source failure summary.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use Throwable;
use Utils;

/**
 * Diagnostic filtering for the IONOS collector.
 *
 * Responsibilities:
 * - Mask configured credentials in plain text and common encoded representations.
 * - Retain source, scope, phase and status while excluding raw server responses.
 *
 * Notes:
 * - Only diagnostic text is filtered. Base authentication and inventory data stay intact.
 *
 * @since 0.3.0
 */
final class Diagnostics
{
    /** @var array<string,string> Literal replacements for the active configuration. */
    private static array $aReplacements = [];

    /**
     * Protect the Base console before it prints configuration or dispatches collectors.
     *
     * @return void
     */
    public static function Start(): void
    {
        $values = [];
        foreach (['ionos_token', 'itop_token', 'itop_password'] as $key) {
            $values[] = Utils::GetConfigurationValue($key, '');
        }
        foreach ((array) Utils::GetConfigurationValue('ionos_s3_credentials', []) as $profile) {
            $values[] = $profile['access_key'] ?? '';
            $values[] = $profile['secret_key'] ?? '';
        }
        self::Configure($values);
        // Base emits each console message and the explicit configuration dump in one echo.
        ob_start(self::Filter(...), 1);
    }

    /**
     * Replace the private values for this run, including XML, JSON and form encodings.
     *
     * @param array<array-key, mixed> $aValues Credential values from the effective Base or preview settings.
     * @return void
     */
    public static function Configure(#[\SensitiveParameter] array $aValues): void
    {
        self::$aReplacements = [];
        foreach ($aValues as $value) {
            if (!is_string($value) || $value === '') {
                continue;
            }
            foreach (
                [$value, htmlspecialchars($value, ENT_XML1 | ENT_NOQUOTES, 'UTF-8'),
                rawurlencode($value), urlencode($value), substr((string) json_encode($value), 1, -1)] as $literal
            ) {
                if ($literal !== '') {
                    self::$aReplacements[$literal] = '[redacted]';
                }
            }
        }
    }

    /**
     * Retain actionable diagnostics without forwarding credentials, contact details or response bodies.
     *
     * @param string $sMessage One Base log entry, configuration dump or source diagnostic.
     * @return string Text suitable for the console or the accumulated failure report.
     */
    public static function Filter(#[\SensitiveParameter] string $sMessage): string
    {
        $sMessage = strtr($sMessage, self::$aReplacements);
        $sMessage = preg_replace([
            '~(<(ionos_token|itop_token|itop_password|itop_login|synchro_user|contact_to_notify|'
                .'ionos_contract_number|access_key|secret_key|CURLOPT_(?:PROXY)?USERPWD|'
                .'CURLOPT_HTTPHEADER)\b[^>]*(?<!/)>).*?</\2>~is',
            '~((?:login|email) = )\'[^\']*\'~i',
            '~((?:Synchro User|Contact to notify): )[^\r\n]+~i',
            '~(?:\h*rest\.php replied:|[\r\n]+\h*response:)[\s\S]*~i',
            '~(?:<!DOCTYPE html|<html\b|<body\b|\[(?:Error|Debug|Warning)\]\h*\K(?:\{\s*"|\[\s*\{))[\s\S]*~i',
            '~(https?://)[^/\s@]+@~i',
            '~(\b(?:Bearer|Authorization:\h*Basic)\h+)[^\s,;]+~i',
            '~(\b(?:auth_pwd|auth_user|auth_token|access_token|refresh_token|ionos_token|itop_token|'
                .'itop_password|password|secret_key|access_key|token|'
                .'X-Amz-Signature)\h*[:=]\h*)[^&\s]+~i',
        ], [
            '$1[redacted]</$2>',
            '$1[redacted]',
            '$1[redacted]',
            ' [response omitted]',
            '[response omitted]',
            '$1[redacted]@',
            '$1[redacted]', '$1[redacted]',
        ], $sMessage);
        return $sMessage ?? '[diagnostic withheld]';
    }

    /**
     * Filter a warning before Base dispatches it to any configured destination.
     *
     * @param string $sMessage Collector warning with the affected scope and impact.
     * @return void
     */
    public static function Warning(string $sMessage): void
    {
        Utils::Log(LOG_WARNING, self::Filter($sMessage));
    }

    /**
     * Describe failures at a source boundary without dumping external exception payloads.
     *
     * @param Throwable $error Failure caught during preparation or a native collector phase.
     * @return string Technical description for the affected phase.
     */
    public static function Failure(Throwable $error): string
    {
        if ($error instanceof InventoryError) {
            return self::Filter($error->sReason).($error->iStatus > 0 ? " (HTTP {$error->iStatus})" : '');
        }
        if (preg_match('/curl_init error code: (\d+)/', $error->getMessage(), $match)) {
            return "iTop transport failure (cURL {$match[1]}).";
        }
        if (
            str_starts_with(
                $error->getMessage(),
                'rest.php replied:'
            ) || preg_match('/^\s*(?:\{|\[)\s*"/', $error->getMessage())
        ) {
            return 'Invalid iTop REST response.';
        }
        if ($error instanceof \Exception && $error->getMessage() !== '') {
            return self::Filter($error->getMessage());
        }
        return $error::class.' (code '.$error->getCode().') in '.basename($error->getFile()).':'.$error->getLine();
    }
}
