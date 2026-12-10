<?php
declare(strict_types=1);

/**
 * Small HTTP client for backup destinations (Dropbox, S3-compatible). Streams files from and to disk,
 * so large backups never have to fit in memory. Tests replace $transport.
 */
final class BackupHttp
{
    /** @var callable|null fn(string $method, string $url, array $headers, ?string $body, ?string $upload, ?string $download): array{0:int,1:string} */
    public static $transport = null;

    /**
     * @param string[] $headers "Name: value" lines
     * @param ?string $upload   path of a file to send as the body (instead of $body)
     * @param ?string $download path to write the response body to (on success only)
     * @return array{0:int,1:string} status code and the body (empty when written to $download)
     */
    public static function send(string $method, string $url, array $headers = [], ?string $body = null, ?string $upload = null, ?string $download = null, int $timeout = 600): array
    {
        if (self::$transport) return (self::$transport)($method, $url, $headers, $body, $upload, $download);
        if (!function_exists('curl_init')) throw new RuntimeException('The PHP curl extension is needed for cloud backups.');
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ];
        $in = $out = null;
        if ($upload !== null) {
            $in = fopen($upload, 'rb');
            if (!$in) throw new RuntimeException('Cannot read ' . basename($upload));
            $opts += [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $in, CURLOPT_INFILESIZE => filesize($upload)];
            $opts[CURLOPT_CUSTOMREQUEST] = $method;   // UPLOAD defaults to PUT; keep the method asked for
        } elseif ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        } elseif ($method === 'HEAD') {
            $opts[CURLOPT_NOBODY] = true;
        }
        $tmp = null;
        if ($download !== null) {
            $tmp = $download . '.part';
            $out = fopen($tmp, 'wb');
            if (!$out) throw new RuntimeException('Cannot write ' . basename($download));
            $opts[CURLOPT_FILE] = $out;
        } else {
            $opts[CURLOPT_RETURNTRANSFER] = true;
        }
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($in) fclose($in);
        if ($out) fclose($out);
        if ($res === false && $code === 0) {
            if ($tmp) @unlink($tmp);
            throw new RuntimeException('Connection failed: ' . $err);
        }
        if ($download !== null) {
            if ($code >= 200 && $code < 300) { rename($tmp, $download); return [$code, '']; }
            $bodyOut = (string)@file_get_contents($tmp, false, null, 0, 4000);
            @unlink($tmp);
            return [$code, $bodyOut];
        }
        return [$code, is_string($res) ? $res : ''];
    }
}
