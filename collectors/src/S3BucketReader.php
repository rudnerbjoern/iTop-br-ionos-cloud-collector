<?php

/**
 * Read an owner's IONOS Object Storage bucket list and reported locations.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector;

use DOMDocument;
use DOMElement;
use DOMXPath;

require_once __DIR__ . '/IonosApi.php';

/**
 * Read bucket metadata for one authenticated owner using the IONOS S3 API.
 *
 * Responsibilities:
 *  - Use the regional endpoint for the requested ownership model and sign read-only requests.
 *  - Preserve evidence of listed buckets when their individual locations are unavailable.
 *
 * Notes:
 *  - A successful ListBuckets response covers the owner across regions.
 *  - Only a complete, explicitly present bucket list can establish absence.
 */
final class S3BucketReader
{
    /**
     * List buckets and query the location of each bucket that lacks it in the list.
     *
     * @param string $ownership IONOS bucket ownership model, contract or user.
     * @param string $accessKey Access key issued for the S3 principal.
     * @param string $secretKey Secret used by cURL to sign each request.
     * @param int $timeout Maximum duration of an individual request, in seconds.
     * @param callable(string,string):string|null $get Optional XML transport for synthetic observations.
     * @return array{owner_id:string,buckets:list<array{name:string,region:?string}>} Complete owner snapshot.
     * @throws InventoryError For missing credentials, failed lists, invalid identities or incomplete evidence.
     */
    public static function read(
        string $ownership,
        #[\SensitiveParameter] string $accessKey,
        #[\SensitiveParameter] string $secretKey,
        int $timeout = 20,
        ?callable $get = null,
    ): array {
        if (!in_array($ownership, ['contract', 'user'], true) || $timeout < 1) {
            throw new InventoryError('invalid_s3_configuration');
        }
        if ($accessKey === '' || $secretKey === '' || str_contains($accessKey, ':')
            || preg_match('/[^\x21-\x7e]/', $accessKey . $secretKey)) {
            throw new InventoryError('invalid_s3_credentials');
        }
        $plan = json_decode(file_get_contents(__DIR__ . '/../resources.json'), true, flags: JSON_THROW_ON_ERROR);
        $source = $plan['objectstoragemanagement']['s3Endpoints'][$ownership] ?? [];
        $endpoint = $source['base'] ?? '';
        $region = $source['region'] ?? '';
        if (!is_string($endpoint) || !str_starts_with($endpoint, 'https://')
            || !is_string($region) || !preg_match('/\A[a-z0-9-]+\z/', $region)) {
            throw new InventoryError('invalid_s3_endpoint');
        }
        $locations = [$region => $endpoint] + ($source['locationEndpoints'] ?? []);
        $get ??= static fn (string $url, string $signingRegion): string =>
            self::get($url, $signingRegion, $accessKey, $secretKey, $timeout);
        $root = self::xml($get($endpoint . '/', $region), 'ListAllMyBucketsResult');
        $xpath = new DOMXPath($root->ownerDocument);
        $prefix = '';
        if ($root->namespaceURI !== null) {
            $xpath->registerNamespace('s', $root->namespaceURI);
            $prefix = 's:';
        }
        $owner = $xpath->query("./{$prefix}Owner/{$prefix}ID", $root);
        $lists = $xpath->query("./{$prefix}Buckets", $root);
        $ownerId = trim($owner->item(0)?->textContent ?? '');
        if ($owner->length !== 1 || $lists->length !== 1 || !preg_match('/\A[\x21-\x7e]{1,255}\z/', $ownerId)
            || ($ownership === 'contract' && !ctype_digit($ownerId))) {
            throw new InventoryError('invalid_s3_owner_list');
        }
        foreach ($xpath->query('./*', $root) as $element) {
            if ($element->localName === 'ContinuationToken' && trim($element->textContent) !== ''
                || $element->localName === 'IsTruncated' && trim($element->textContent) !== 'false') {
                throw new InventoryError('incomplete_s3_bucket_list');
            }
        }
        $buckets = [];
        foreach ($xpath->query('./node()', $lists->item(0)) as $bucket) {
            if (!$bucket instanceof DOMElement) {
                if ($bucket->nodeType === XML_TEXT_NODE && trim($bucket->textContent) !== '') {
                    throw new InventoryError('invalid_s3_bucket_list');
                }
                continue;
            }
            $names = $xpath->query("./{$prefix}Name", $bucket);
            $name = $names->item(0)?->textContent ?? '';
            if ($bucket->localName !== 'Bucket' || $bucket->namespaceURI !== $root->namespaceURI
                || $names->length !== 1 || !preg_match('/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/', $name)
                || isset($buckets[$name])) {
                throw new InventoryError('invalid_s3_bucket_list');
            }
            $reported = trim($xpath->evaluate("string(./{$prefix}BucketRegion)", $bucket));
            $buckets[$name] = ['name' => $name, 'region' => $reported !== ''
                ? $reported : self::location($name, $locations, $get)];
        }
        return ['owner_id' => $ownerId, 'buckets' => array_values($buckets)];
    }

    /**
     * Resolve placement through published endpoints of this ownership type.
     *
     * @param string $name Bucket name observed in the complete list.
     * @param array<string,string> $locations Approved origins indexed by their signing region.
     * @param callable(string,string):string $get Signed XML transport receiving URL and region.
     * @return string|null Reported placement, or null when the operation is unavailable.
     */
    private static function location(string $name, array $locations, callable $get): ?string
    {
        foreach ($locations as $region => $base) {
            try {
                $body = $get($base . '/' . rawurlencode($name) . '?location=', $region);
                $reported = trim(self::xml($body, 'LocationConstraint')->textContent);
                return $reported !== '' ? $reported : null;
            } catch (InventoryError $error) {
                // A wrong regional endpoint may redirect or report NoSuchKey for a listed bucket.
                if (!in_array($error->status, [301, 302, 307, 308, 404], true)) {
                    break;
                }
            }
        }
        return null;
    }

    /**
     * Parse the expected S3 response without external entity resolution or XML diagnostics in logs.
     *
     * @param string $body XML response body.
     * @param string $expectedRoot Operation-specific document element.
     * @return DOMElement Validated document element.
     * @throws InventoryError If the operation returned malformed or unexpected XML.
     */
    private static function xml(string $body, string $expectedRoot): DOMElement
    {
        $xml = new DOMDocument();
        if ($body === '' || stripos($body, '<!DOCTYPE') !== false
            || !$xml->loadXML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            || $xml->doctype !== null || $xml->documentElement?->localName !== $expectedRoot
            || !in_array($xml->documentElement->namespaceURI, [null, 'http://s3.amazonaws.com/doc/2006-03-01/'], true)) {
            throw new InventoryError('invalid_s3_xml');
        }
        return $xml->documentElement;
    }

    /**
     * Perform a signed HTTPS GET on the selected IONOS origin.
     *
     * @param string $url URL constructed from an approved origin and operation.
     * @param string $region Region to use in the Signature Version 4 credential scope.
     * @param string $accessKey S3 access key.
     * @param string $secretKey S3 secret key.
     * @param int $timeout Maximum request duration in seconds.
     * @return string XML response body.
     * @throws InventoryError For unavailable signing support, transport errors or unsuccessful HTTP status.
     */
    private static function get(
        string $url,
        string $region,
        #[\SensitiveParameter] string $accessKey,
        #[\SensitiveParameter] string $secretKey,
        int $timeout,
    ): string {
        if (!defined('CURLOPT_AWS_SIGV4')) {
            throw new InventoryError('s3_curl_sigv4_required');
        }
        $body = '';
        $handle = curl_init($url);
        $options = [
            CURLOPT_AWS_SIGV4 => "aws:amz:$region:s3",
            CURLOPT_USERPWD => $accessKey . ':' . $secretKey,
            CURLOPT_HTTPHEADER => ['Accept: application/xml', 'x-amz-content-sha256: ' . hash('sha256', '')],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_WRITEFUNCTION =>
                /**
                 * Bound the response size before XML parsing.
                 *
                 * @param \CurlHandle $handle Active transfer.
                 * @param string $chunk Next response fragment.
                 * @return int Consumed bytes, or zero to stop an oversized response.
                 */
                static function (\CurlHandle $handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 32 * 1024 * 1024) {
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
        ];
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            $options[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        if (!curl_setopt_array($handle, $options) || curl_exec($handle) === false) {
            throw new InventoryError('s3_transport_error_' . curl_errno($handle));
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($status !== 200) {
            throw new InventoryError('s3_http_error_' . $status, $status);
        }
        return $body;
    }
}
