<?php
/**
 * Patami IPS Framework — addition for audio callbacks, 2026-12-27.
 * Copyright (C) 2026 Andreas Walder
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
namespace Patami\IPS\Services\Alexa\Skills\Custom;

class AudioVerificationException extends \RuntimeException {}

/** Verify the exact raw HTTP body, Alexa signing certificate and freshness. */
final class AudioRequestVerifier
{
    /** Strict subset of the Amazon certificate URL format, no redirects or encoded path segments. */
    public static function ValidCertificateUrl($url)
    {
        return is_string($url) && preg_match(
            '~\Ahttps://s3\.amazonaws\.com(?::443)?/echo\.api/[A-Za-z0-9._-]+\.pem\z~D', $url) === 1;
    }

    public static function FreshTimestamp($timestamp, $now)
    {
        if (!is_string($timestamp) ||
            !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z\z/D', $timestamp)) {
            return false;
        }
        $time = strtotime($timestamp);
        return $time !== false && abs($now - $time) <= 150;
    }

    public static function Verify($body, array $data, array $headers, $caFile = '')
    {
        if (!self::FreshTimestamp($data['request']['timestamp'] ?? null, time())) {
            throw new AudioVerificationException('timestamp_invalid');
        }
        $url = $headers['HTTP_SIGNATURECERTCHAINURL'] ?? null;
        $signature = $headers['HTTP_SIGNATURE_256'] ?? null;
        if (!self::ValidCertificateUrl($url)) {
            throw new AudioVerificationException('certificate_url_missing_or_invalid');
        }
        if (!is_string($signature) || strlen($signature) > 2048
            || ($decoded = base64_decode($signature, true)) === false || $decoded === '') {
            throw new AudioVerificationException('signature_missing_or_invalid');
        }
        if (!function_exists('curl_init') || !function_exists('openssl_x509_checkpurpose')) {
            throw new AudioVerificationException('curl_or_openssl_missing');
        }
        if ($caFile !== '' && !is_readable($caFile)) {
            throw new AudioVerificationException('configured_ca_file_unreadable');
        }

        // Do not download arbitrary URLs, follow redirects or accept untrusted TLS.
        // Bound time and response size to avoid exhausting the WebHook worker.
        $pem = '';
        $ch = curl_init($url);
        $options = array(
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use (&$pem) {
                if (strlen($pem) + strlen($chunk) > 64 * 1024) {
                    return 0;
                }
                $pem .= $chunk;
                return strlen($chunk);
            }
        );
        if ($caFile !== '') {
            $options[CURLOPT_CAINFO] = $caFile;
        }
        try {
            curl_setopt_array($ch, $options);
            $ok = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        } finally {
            curl_close($ch);
        }
        if ($ok === false || $code !== 200) {
            throw new AudioVerificationException('certificate_download_failed');
        }
        self::VerifyCertificateAndSignature($body, $decoded, $pem, $caFile);
    }

    /** Separate pure certificate/signature stage for offline testing with a local test CA. */
    public static function VerifyCertificateAndSignature($body, $signature, $pem, $caFile = '')
    {
        if (!preg_match_all('~-----BEGIN CERTIFICATE-----[\s\S]+?-----END CERTIFICATE-----~',
            $pem, $matches) || count($matches[0]) > 12) {
            throw new AudioVerificationException('certificate_chain_invalid');
        }
        $leaf = @openssl_x509_read($matches[0][0]);
        $info = $leaf ? @openssl_x509_parse($leaf) : false;
        if (!$info || ($info['validFrom_time_t'] ?? PHP_INT_MAX) > time()
            || ($info['validTo_time_t'] ?? 0) < time()) {
            throw new AudioVerificationException('certificate_expired_or_invalid');
        }
        $names = array_map('trim', explode(',', $info['extensions']['subjectAltName'] ?? ''));
        if (!in_array('DNS:echo-api.amazon.com', $names, true)) {
            throw new AudioVerificationException('certificate_san_invalid');
        }

        // The downloaded chain is untrusted input. Never trust a root supplied by Alexa's URL
        // merely because it was downloaded; check against the local CA trust store instead.
        $intermediates = null;
        $caInfo = $caFile !== '' ? array($caFile) : array();
        if (!$caInfo) {
            foreach (array(ini_get('openssl.cafile'), ini_get('curl.cainfo')) as $file) {
                if (is_string($file) && $file !== '' && is_readable($file)) {
                    $caInfo[] = $file;
                }
            }
        }
        try {
            if (count($matches[0]) > 1) {
                $intermediates = tempnam(sys_get_temp_dir(), 'patami-ca-');
                if ($intermediates === false || file_put_contents($intermediates,
                        implode("\n", array_slice($matches[0], 1))) === false) {
                    throw new AudioVerificationException('certificate_tempfile_failed');
                }
                $trusted = @openssl_x509_checkpurpose($leaf, X509_PURPOSE_ANY, $caInfo, $intermediates);
            } else {
                $trusted = @openssl_x509_checkpurpose($leaf, X509_PURPOSE_ANY, $caInfo);
            }
            if ($trusted !== true && $trusted !== 1) {
                throw new AudioVerificationException('certificate_untrusted_check_ca_file');
            }
            $key = @openssl_pkey_get_public($leaf);
            if (!$key || @openssl_verify($body, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
                throw new AudioVerificationException('signature_invalid');
            }
        } finally {
            if (is_string($intermediates)) {
                @unlink($intermediates);
            }
        }
    }
}
