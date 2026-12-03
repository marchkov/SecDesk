<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * HTTPS downloader that never forwards GitHub credentials to unrelated hosts.
 */
final class SecureDownloader
{
    public function __construct(
        private readonly int $timeoutSeconds = 60,
        private readonly int $maxBytes = PackageVerifier::MAX_PACKAGE_BYTES,
    ) {
    }

    /**
     * @param array<string, string> $headers
     */
    public function download(
        string $url,
        string $destination,
        array $headers = [],
        ?string $credentialHostSuffix = null,
    ): void {
        $url = trim($url);
        if (!str_starts_with(strtolower($url), 'https://')) {
            throw new RuntimeException('Only HTTPS download URLs are allowed.');
        }
        if (is_file($destination) || is_link($destination)) {
            throw new RuntimeException('Download destination already exists.');
        }
        $dir = dirname($destination);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create download directory.');
        }

        if (function_exists('curl_init')) {
            $this->downloadWithCurl($url, $destination, $headers, $credentialHostSuffix);
            return;
        }

        $this->downloadWithStreams($url, $destination, $headers, $credentialHostSuffix);
    }

    /**
     * @param array<string, string> $headers
     */
    private function downloadWithCurl(
        string $url,
        string $destination,
        array $headers,
        ?string $credentialHostSuffix,
    ): void {
        $fh = fopen($destination, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Unable to open download destination.');
        }
        $written = 0;
        $ch = curl_init($url);
        if ($ch === false) {
            fclose($fh);
            throw new RuntimeException('Unable to initialize cURL.');
        }
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fh,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => $this->timeoutSeconds,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_USERAGENT => 'SecDesk-Updater',
            CURLOPT_HEADERFUNCTION => function ($curl, string $headerLine) {
                return strlen($headerLine);
            },
        ]);
        // Manual redirect handling to strip credentials off-host.
        $currentUrl = $url;
        $redirects = 0;
        while (true) {
            if ($currentUrl === '') {
                curl_close($ch);
                fclose($fh);
                @unlink($destination);
                throw new RuntimeException('Empty download URL.');
            }
            curl_setopt($ch, CURLOPT_URL, $currentUrl);
            $host = parse_url($currentUrl, PHP_URL_HOST);
            $useCreds = is_string($host)
                && $credentialHostSuffix !== null
                && (str_ends_with($host, $credentialHostSuffix) || $host === ltrim($credentialHostSuffix, '.'));
            $activeHeaders = [];
            foreach ($headers as $name => $value) {
                if (!$useCreds && strcasecmp($name, 'Authorization') === 0) {
                    continue;
                }
                $activeHeaders[] = $name . ': ' . $value;
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $activeHeaders);
            $ok = curl_exec($ch);
            if ($ok === false) {
                $err = curl_error($ch);
                curl_close($ch);
                fclose($fh);
                @unlink($destination);
                throw new RuntimeException('Download failed: ' . $err);
            }
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $written = (int) curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
            if ($written > $this->maxBytes) {
                curl_close($ch);
                fclose($fh);
                @unlink($destination);
                throw new RuntimeException('Download exceeded size limit.');
            }
            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                $redirects++;
                if ($redirects > 5) {
                    curl_close($ch);
                    fclose($fh);
                    @unlink($destination);
                    throw new RuntimeException('Too many HTTPS redirects.');
                }
                $next = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
                if (!is_string($next) || $next === '' || !str_starts_with(strtolower($next), 'https://')) {
                    curl_close($ch);
                    fclose($fh);
                    @unlink($destination);
                    throw new RuntimeException('Invalid HTTPS redirect target.');
                }
                // Reset file for next attempt
                ftruncate($fh, 0);
                rewind($fh);
                $currentUrl = $next;
                continue;
            }
            if ($status < 200 || $status >= 300) {
                curl_close($ch);
                fclose($fh);
                @unlink($destination);
                throw new RuntimeException('Download HTTP status ' . $status);
            }
            break;
        }
        curl_close($ch);
        fclose($fh);
        if (!is_file($destination) || filesize($destination) === 0) {
            @unlink($destination);
            throw new RuntimeException('Download produced an empty file.');
        }
    }

    /**
     * @param array<string, string> $headers
     */
    private function downloadWithStreams(
        string $url,
        string $destination,
        array $headers,
        ?string $credentialHostSuffix,
    ): void {
        $host = parse_url($url, PHP_URL_HOST);
        $useCreds = is_string($host)
            && $credentialHostSuffix !== null
            && (str_ends_with($host, $credentialHostSuffix) || $host === ltrim($credentialHostSuffix, '.'));
        $headerBlob = "User-Agent: SecDesk-Updater\r\n";
        foreach ($headers as $name => $value) {
            if (!$useCreds && strcasecmp($name, 'Authorization') === 0) {
                continue;
            }
            $headerBlob .= $name . ': ' . $value . "\r\n";
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => $headerBlob,
                'timeout' => $this->timeoutSeconds,
                'follow_location' => 0,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $in = fopen($url, 'rb', false, $ctx);
        if ($in === false) {
            throw new RuntimeException('Unable to open HTTPS download stream.');
        }
        $out = fopen($destination, 'wb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException('Unable to open download destination.');
        }
        $written = 0;
        while (!feof($in)) {
            $chunk = fread($in, 8192);
            if ($chunk === false) {
                fclose($in);
                fclose($out);
                @unlink($destination);
                throw new RuntimeException('Download stream read failed.');
            }
            $written += strlen($chunk);
            if ($written > $this->maxBytes) {
                fclose($in);
                fclose($out);
                @unlink($destination);
                throw new RuntimeException('Download exceeded size limit.');
            }
            fwrite($out, $chunk);
        }
        fclose($in);
        fclose($out);
    }
}
