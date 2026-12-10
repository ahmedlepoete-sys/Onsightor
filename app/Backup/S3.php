<?php
declare(strict_types=1);

/**
 * S3-compatible destination: Amazon S3, Cloudflare R2, Backblaze B2, Wasabi, DigitalOcean Spaces, Scaleway, MinIO…
 * Settings: endpoint (https://…), region, bucket, access key, secret key, folder, path-style addressing.
 * Requests are signed with AWS Signature Version 4.
 */
final class BackupS3
{
    public function __construct(private array $cfg) {}

    private function prefix(): string
    {
        $f = trim((string)($this->cfg['folder'] ?? ''), '/ ');
        return $f === '' ? '' : $f . '/';
    }

    /** Base URL and the canonical path for a key (path-style: /bucket/key, virtual-hosted: bucket.host/key). */
    private function target(string $key): array
    {
        $ep = rtrim(trim((string)($this->cfg['endpoint'] ?? '')), '/');
        if (!preg_match('~^https?://[A-Za-z0-9.\-]+(:\d+)?$~', $ep)) throw new RuntimeException('Enter the endpoint as https://host (for example https://s3.eu-central-1.amazonaws.com).');
        $bucket = (string)($this->cfg['bucket'] ?? '');
        if (!preg_match('~^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$~', $bucket)) throw new RuntimeException('Enter a valid bucket name.');
        $enc = $key === '' ? '' : implode('/', array_map('rawurlencode', explode('/', $key)));
        if (!empty($this->cfg['path_style'])) return [$ep, '/' . $bucket . '/' . $enc];
        $p = parse_url($ep);
        return [$p['scheme'] . '://' . $bucket . '.' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : ''), '/' . $enc];
    }

    /** Sign and send one request. $payloadHash must be the hex SHA-256 of the body. */
    private function request(string $method, string $key, array $query = [], ?string $body = null, ?string $upload = null, ?string $download = null): array
    {
        [$base, $path] = $this->target($key);
        $host = (string)parse_url($base, PHP_URL_HOST) . (parse_url($base, PHP_URL_PORT) ? ':' . parse_url($base, PHP_URL_PORT) : '');
        $hash = $upload !== null ? hash_file('sha256', $upload) : hash('sha256', $body ?? '');
        [$auth, $date] = self::sign($method, $host, $path, $query, $hash, (string)($this->cfg['region'] ?? '') ?: 'us-east-1', (string)($this->cfg['access_key'] ?? ''), (string)($this->cfg['secret_key'] ?? ''), time());
        ksort($query);
        $url = $base . $path . ($query ? '?' . self::qs($query) : '');
        $h = ['Authorization: ' . $auth, 'x-amz-date: ' . $date, 'x-amz-content-sha256: ' . $hash];
        if ($upload !== null) $h[] = 'Content-Type: application/zip';
        [$st, $out] = BackupHttp::send($method, $url, $h, $body, $upload, $download);
        if ($st < 200 || $st >= 300) {
            $msg = preg_match('~<Message>(.*?)</Message>~s', $out, $m) ? html_entity_decode($m[1]) : (preg_match('~<Code>(.*?)</Code>~', $out, $m) ? $m[1] : 'HTTP ' . $st);
            throw new RuntimeException('Storage: ' . $msg . ($st === 301 || $st === 307 ? ' (check the region and endpoint)' : ''));
        }
        return [$st, $out];
    }

    private static function qs(array $q): string
    {
        $parts = [];
        foreach ($q as $k => $v) $parts[] = rawurlencode((string)$k) . '=' . rawurlencode((string)$v);
        return implode('&', $parts);
    }

    /** AWS Signature Version 4. Public for tests. Returns [Authorization header, x-amz-date]. */
    public static function sign(string $method, string $host, string $path, array $query, string $payloadHash, string $region, string $ak, string $sk, int $now): array
    {
        $date = gmdate('Ymd\THis\Z', $now);
        $day = substr($date, 0, 8);
        ksort($query);
        $canonHeaders = "host:$host\nx-amz-content-sha256:$payloadHash\nx-amz-date:$date\n";
        $signed = 'host;x-amz-content-sha256;x-amz-date';
        $canon = "$method\n" . ($path === '' ? '/' : $path) . "\n" . self::qs($query) . "\n$canonHeaders\n$signed\n$payloadHash";
        $scope = "$day/$region/s3/aws4_request";
        $toSign = "AWS4-HMAC-SHA256\n$date\n$scope\n" . hash('sha256', $canon);
        $k = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac('sha256', $region, hash_hmac('sha256', $day, 'AWS4' . $sk, true), true), true), true);
        $sig = hash_hmac('sha256', $toSign, $k);
        return ["AWS4-HMAC-SHA256 Credential=$ak/$scope, SignedHeaders=$signed, Signature=$sig", $date];
    }

    public function test(): string
    {
        $n = count($this->list());
        return 'Connected to bucket ' . $this->cfg['bucket'] . ($n ? " ($n backup" . ($n > 1 ? 's' : '') . ' found).' : '.');
    }

    public function put(string $file, string $name): void
    {
        if (filesize($file) > 5 * 1024 ** 3) throw new RuntimeException('Backups over 5 GB cannot be sent to S3 storage. Leave recordings out.');
        $this->request('PUT', $this->prefix() . $name, [], null, $file);
    }

    public function list(): array
    {
        $out = [];
        $token = null;
        do {
            $q = ['list-type' => '2', 'prefix' => $this->prefix() . 'onsightor-backup-'];
            if ($token) $q['continuation-token'] = $token;
            [, $xml] = $this->request('GET', '', $q);
            $x = @simplexml_load_string($xml);
            if (!$x) throw new RuntimeException('Storage: unexpected reply when listing files.');
            foreach ($x->Contents as $c) {
                $name = substr((string)$c->Key, strlen($this->prefix()));
                if (BackupArchive::isOurs($name)) $out[] = ['name' => $name, 'size' => (int)$c->Size];
            }
            $token = ((string)$x->IsTruncated === 'true') ? (string)$x->NextContinuationToken : null;
        } while ($token);
        return $out;
    }

    public function get(string $name, string $to): void { $this->request('GET', $this->prefix() . $name, [], null, null, $to); }
    public function delete(string $name): void { $this->request('DELETE', $this->prefix() . $name); }
}
