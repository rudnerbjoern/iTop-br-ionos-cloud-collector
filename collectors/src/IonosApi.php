<?php

/**
 * Read IONOS JSON APIs using verified TLS and destination-scoped bearer authentication.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use RuntimeException;

/**
 * Redacted failure details for an IONOS inventory request.
 *
 * Responsibilities:
 * - Carry a collection failure reason and its HTTP status when available.
 *
 * Notes:
 * - Only the reason is passed to the exception message so response bodies and credentials stay private.
 *
 * @since 0.1.0
 */
final class InventoryError extends RuntimeException
{
    /**
     * Keep provider response bodies and credentials out of exception messages.
     *
     * @param string $sReason Redacted failure reason suitable for the inventory report.
     * @param int $iStatus HTTP response status, or zero when no HTTP response is available.
     * @return void
     */
    public function __construct(public readonly string $sReason, public readonly int $iStatus = 0)
    {
        parent::__construct($sReason);
    }
}

/**
 * HTTPS GET client for the published IONOS origins selected in the resource plan.
 *
 * Responsibilities:
 * - Authenticate reads with the configured bearer token.
 * - Fetch JSON over HTTPS from the API bases allowed by the resource plan.
 *
 * Notes:
 * - Redirects are disabled to keep credentials on the selected origin.
 *
 * @since 0.1.0
 */
final class IonosApi
{
    /**
     * Bind the bearer credential and approved API destinations to the HTTPS client.
     *
     * @param string $sToken Bearer credential for requests to the configured origins.
     * @param list<string> $aAllowedBases Exact, trusted API origins including any version prefix.
     * @param int $iTimeout Maximum request duration in seconds.
     * @param string $sContract Optional explicit Cloud API v6 contract number.
     * @return void
     * @throws InventoryError If token, contract or runtime configuration is invalid.
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $sToken,
        private readonly array $aAllowedBases,
        private readonly int $iTimeout = 20,
        private readonly string $sContract = '',
    ) {
        if ($sToken === '' || preg_match('/[^\x21-\x7E]/', $sToken)) {
            throw new InventoryError('invalid_token_format');
        }
        if ($sContract !== '' && !ctype_digit($sContract)) {
            throw new InventoryError('invalid_contract');
        }
        if (!extension_loaded('curl')) {
            throw new InventoryError('php_curl_required');
        }
    }

    /**
     * Fetch one JSON response. Redirects are disabled so credentials stay on the specified origin.
     *
     * @param string $sBase Approved IONOS API base URL.
     * @param string $sPath Absolute API resource path relative to the selected base URL.
     * @param array<string, int|string> $aQuery Documented query parameters.
     * @return array<string,mixed> Provider response. Only projected fields are persisted by Inventory.
     * @throws InventoryError On malformed JSON, TLS, HTTP, permission, or transport failures.
     */
    public function Get(string $sBase, string $sPath, array $aQuery): array
    {
        if (
            !in_array($sBase, $this->aAllowedBases, true) || !str_starts_with($sBase, 'https://')
            || !str_starts_with($sPath, '/') || str_starts_with($sPath, '//') || str_contains($sPath, '?')
        ) {
            throw new InventoryError('invalid_destination');
        }
        $url = $sBase.$sPath.($aQuery ? '?'.http_build_query($aQuery, '', '&', PHP_QUERY_RFC3986) : '');
        $headers = ['Accept: application/json', 'Authorization: Bearer '.$this->sToken];
        if ($this->sContract !== '' && $sBase === 'https://api.ionos.com/cloudapi/v6') {
            $headers[] = 'X-Contract-Number: '.$this->sContract;
        }
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $curl = curl_init($url);
            $body = '';
            $retryAfter = null;
            curl_setopt_array($curl, [
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_USERAGENT => 'br-ionos-cloud-collector/0.1',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => min(8, $this->iTimeout),
                CURLOPT_TIMEOUT => $this->iTimeout,
                CURLOPT_HEADERFUNCTION =>
                    /**
                     * Read the server's Retry-After header for the next permitted retry.
                     *
                     * @param \CurlHandle $handle cURL transfer handle passed to the callback.
                     * @param string $line One HTTP response header line, including its line terminator.
                     * @return int Number of header bytes accepted by cURL.
                     */
                    static function ($handle, string $line) use (&$retryAfter): int {
                        if (stripos($line, 'Retry-After:') === 0) {
                            $value = trim(substr($line, 12));
                            $retryAfter = ctype_digit($value) ? (int) $value : max(0, (int) strtotime($value) - time());
                        }
                        return strlen($line);
                    },
                CURLOPT_WRITEFUNCTION =>
                    /**
                     * Append one response chunk while enforcing the body size limit.
                     *
                     * @param \CurlHandle $handle cURL transfer handle passed to the callback.
                     * @param string $chunk Next response body fragment from cURL.
                     * @return int Number of body bytes accepted, or zero to abort a response larger than 32 MiB.
                     */
                    static function ($handle, string $chunk) use (&$body): int {
                        if (strlen($body) + strlen($chunk) > 32 * 1024 * 1024) {
                            return 0;
                        }
                        $body .= $chunk;
                        return strlen($chunk);
                    },
            ]);
            if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
                curl_setopt($curl, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
            }
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $errno = curl_errno($curl);
            curl_close($curl);
            if ($ok === false) {
                throw new InventoryError('transport_error_'.$errno);
            }
            if (in_array($status, [429, 502, 503, 504], true) && $attempt < 2 && ($retryAfter ?? 0) <= 8) {
                sleep($retryAfter ?? (1 + $attempt));
                continue;
            }
            if ($status !== 200) {
                throw new InventoryError(match ($status) {
                    401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found',
                    429 => 'rate_limited', default => 'http_error',
                }, $status);
            }
            return self::DecodeResponse($body, $sPath);
        }
        throw new InventoryError('retry_limit');
    }

    /**
     * Decode the provider response and preserve evidence about collection shapes before projection.
     *
     * @param string $sBody JSON body returned by the provider.
     * @param string $sPath Resource path selecting any endpoint-specific shape checks.
     * @return array<string,mixed> Decoded fields with invalid optional lists marked as unknown.
     * @throws InventoryError For malformed JSON or invalid required response shapes.
     */
    public static function DecodeResponse(string $sBody, string $sPath): array
    {
        try {
            $envelope = json_decode($sBody, false, 256, JSON_THROW_ON_ERROR);
            if (
                !is_object($envelope) || (property_exists($envelope, 'items') && !is_array($envelope->items))
                || (property_exists($envelope, 'data') && !is_array($envelope->data))
            ) {
                throw new InventoryError('invalid_response_shape');
            }
            if (str_ends_with($sPath, '/networkloadbalancers')) {
                foreach ($envelope->items ?? [] as $item) {
                    $properties = $item->properties ?? null;
                    if (!is_object($properties)) {
                        throw new InventoryError('invalid_load_balancer_properties');
                    }
                    foreach (['ips', 'lbPrivateIps'] as $field) {
                        // Preserve the difference between a JSON object and an authoritative empty array.
                        if (property_exists($properties, $field) && !is_array($properties->$field)) {
                            throw new InventoryError('invalid_load_balancer_addresses');
                        }
                    }
                }
            }
            $json = json_decode($sBody, true, 256, JSON_THROW_ON_ERROR);
            if (str_ends_with($sPath, '/servers') || str_ends_with($sPath, '/nics')) {
                foreach ($envelope->items ?? [] as $index => $item) {
                    $groups = $item->entities->securitygroups ?? null;
                    if (is_object($groups) && property_exists($groups, 'items') && !is_array($groups->items)) {
                        // Only an actual JSON array can confirm withdrawal of all direct memberships.
                        $json['items'][$index]['entities']['securitygroups']['items'] = null;
                    }
                }
            }
            if (str_contains($sPath, '/networkloadbalancers/') && str_ends_with($sPath, '/forwardingrules')) {
                foreach ($envelope->items ?? [] as $index => $item) {
                    $targets = $item->properties->targets ?? null;
                    if ($targets !== null && !is_array($targets)) {
                        // In particular, JSON {} is an invalid list, not a confirmed withdrawal of all targets.
                        $json['items'][$index]['properties']['targets'] = null;
                    }
                }
            }
            if (str_ends_with($sPath, '/applicationloadbalancers')) {
                foreach ($envelope->items ?? [] as $index => $item) {
                    foreach (['ips', 'lbPrivateIps'] as $field) {
                        if (
                            is_object($item->properties ?? null) && property_exists($item->properties, $field)
                            && !is_array($item->properties->$field)
                        ) {
                            $json['items'][$index]['properties'][$field] = null;
                        }
                    }
                }
            }
            $albRules = str_contains($sPath, '/applicationloadbalancers/') && str_ends_with($sPath, '/forwardingrules');
            if ($albRules || $sPath === '/targetgroups') {
                $field = $albRules ? 'httpRules' : 'targets';
                foreach ($envelope->items ?? [] as $index => $item) {
                    $properties = $item->properties ?? null;
                    if (!is_object($properties)) {
                        throw new InventoryError('invalid_load_balancer_properties');
                    }
                    $list = $properties->$field ?? null;
                    if (property_exists($properties, $field) && !is_array($list)) {
                        $json['items'][$index]['properties'][$field] = null;
                    } elseif ($albRules && is_array($list)) {
                        foreach ($list as $position => $action) {
                            if (
                                is_object($action) && property_exists(
                                    $action,
                                    'conditions'
                                ) && !is_array($action->conditions)
                            ) {
                                $json['items'][$index]['properties'][$field][$position]['conditions'] = null;
                            }
                        }
                    }
                }
            }
            $ipBlock = $sPath === '/ipblocks';
            if ($ipBlock || str_ends_with($sPath, '/nics')) {
                $listFields = $ipBlock ? ['ips', 'ipConsumers'] : ['ips', 'ipv6Ips'];
                foreach ($envelope->items ?? [] as $index => $item) {
                    $properties = $item->properties ?? null;
                    if ($properties !== null && !is_object($properties)) {
                        throw new InventoryError($ipBlock ? 'invalid_ip_block_properties' : 'invalid_nic_properties');
                    }
                    foreach ($listFields as $field) {
                        if (
                            is_object($properties) && property_exists($properties, $field)
                            && !is_array($properties->$field)
                        ) {
                            // An object, null or scalar must never become an explicitly empty provider list.
                            $json['items'][$index]['properties'][$field] = null;
                        }
                    }
                }
            }
        } catch (\JsonException) {
            throw new InventoryError('invalid_json');
        }
        if (!is_array($json)) {
            throw new InventoryError('invalid_response');
        }
        return $json;
    }
}
