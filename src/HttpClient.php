<?php
declare(strict_types=1);

namespace App;

/**
 * Minimal delivery client: ext-curl when available, PHP streams otherwise.
 * Redirects are never followed (SSRF-safe); 2xx = delivered, anything else retries.
 */
final class HttpClient
{
    /** @return array{status:?int, latency_ms:int, error:?string, body:string} */
    public function post(string $url, string $body, array $headers, int $timeoutSec): array
    {
        $start = hrtime(true);
        $result = extension_loaded('curl') ? $this->postCurl($url, $body, $headers, $timeoutSec) : $this->postStream($url, $body, $headers, $timeoutSec);
        $result['latency_ms'] = (int)round((hrtime(true) - $start) / 1e6);
        return $result;
    }

    private function postCurl(string $url, string $body, array $headers, int $timeoutSec): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSec),
            CURLOPT_TIMEOUT => $timeoutSec,
        ]);
        $resp = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($resp === false) {
            return ['status' => null, 'error' => 'curl: ' . $error, 'body' => ''];
        }
        return ['status' => $status > 0 ? $status : null, 'error' => null, 'body' => substr((string)$resp, 0, 2048)];
    }

    private function postStream(string $url, string $body, array $headers, int $timeoutSec): array
    {
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= $name . ': ' . $value . "\r\n";
        }
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => $lines,
            'content' => $body,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => $timeoutSec,
        ]]);
        $resp = @file_get_contents($url, false, $context);
        $status = null;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
                $status = (int)$m[1];
            }
        }
        if ($resp === false) {
            $err = error_get_last();
            return ['status' => $status, 'error' => 'http: ' . ($err['message'] ?? 'request failed'), 'body' => ''];
        }
        return ['status' => $status, 'error' => null, 'body' => substr($resp, 0, 2048)];
    }
}
