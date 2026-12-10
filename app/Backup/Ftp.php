<?php
declare(strict_types=1);

/**
 * FTP, FTPS (FTP over TLS) or SFTP destination, for example another hosting account or a NAS.
 * Settings: protocol (ftp|ftps|sftp), host, port, user, password, folder (relative to the login folder).
 */
final class BackupFtp
{
    /** @var callable|null tests: fn(string $op, string $url, array $opts): array{0:bool,1:string} */
    public static $transport = null;

    /** SFTP server key seen on first contact (libssh2 builds), to be saved and checked next time. */
    public ?string $learnedKey = null;

    public function __construct(private array $cfg) {}

    private function proto(): string
    {
        $p = (string)($this->cfg['protocol'] ?? 'ftps');
        return in_array($p, ['ftp', 'ftps', 'sftp'], true) ? $p : 'ftps';
    }

    private function folder(): string
    {
        $f = trim((string)($this->cfg['folder'] ?? ''), '/ ');
        if ($f !== '' && !preg_match('~^[A-Za-z0-9 _.\-/]+$~', $f) || str_contains($f, '..')) throw new RuntimeException('Use letters, numbers, dashes and / in the folder name.');
        return $f;
    }

    private function url(string $name = ''): string
    {
        $host = trim((string)($this->cfg['host'] ?? ''));
        if (!preg_match('~^[A-Za-z0-9.\-]+$~', $host)) throw new RuntimeException('Enter the server name, without ftp:// (for example backup.example.com).');
        $port = (int)($this->cfg['port'] ?? 0);
        $scheme = $this->proto() === 'sftp' ? 'sftp' : 'ftp';
        $base = $scheme . '://' . $host . ($port ? ':' . $port : '') . ($scheme === 'sftp' ? '/~/' : '/');
        $f = $this->folder();
        return $base . ($f !== '' ? implode('/', array_map('rawurlencode', explode('/', $f))) . '/' : '') . rawurlencode($name);
    }

    private function run(string $op, string $url, array $opts): string
    {
        if (self::$transport) {
            [$ok, $out] = (self::$transport)($op, $url, $opts);
            if (!$ok) throw new RuntimeException($out);
            return $out;
        }
        if (!function_exists('curl_init')) throw new RuntimeException('The PHP curl extension is needed for cloud backups.');
        $ch = curl_init($url);
        $base = [
            CURLOPT_USERPWD => (string)($this->cfg['user'] ?? '') . ':' . (string)($this->cfg['password'] ?? ''),
            CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 1800,
            CURLOPT_PROTOCOLS => CURLPROTO_FTP | CURLPROTO_FTPS | CURLPROTO_SFTP,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY,
        ];
        if ($this->proto() === 'ftps') $base[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
        if (isset($opts[CURLOPT_FILE])) unset($base[CURLOPT_RETURNTRANSFER]);   // write to the file, not to memory
        if ($this->proto() === 'sftp') {
            // Web servers have no known_hosts file. The server's key is pinned when its MD5 fingerprint is given;
            // otherwise it is remembered on first contact where curl lets PHP see it, and checked from then on.
            $md5 = strtolower(str_replace(':', '', (string)($this->cfg['host_md5'] ?? '')));
            if (preg_match('~^[0-9a-f]{32}$~', $md5)) $base[CURLOPT_SSH_HOST_PUBLIC_KEY_MD5] = $md5;
            else $base[CURLOPT_SSL_VERIFYHOST] = 0;
            if (defined('CURLOPT_SSH_HOSTKEYFUNCTION')) {
                $known = (string)($this->cfg['host_key'] ?? '');
                $base[CURLOPT_SSH_HOSTKEYFUNCTION] = function ($c, $type, $key) use ($known) {
                    $fp = hash('sha256', (string)$key);
                    if ($known === '') { $this->learnedKey = $fp; return CURLKHMATCH_OK; }
                    return hash_equals($known, $fp) ? CURLKHMATCH_OK : CURLKHMATCH_MISMATCH;
                };
            }
        }
        curl_setopt_array($ch, array_filter($opts, 'is_int', ARRAY_FILTER_USE_KEY) + $base);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        $no = curl_errno($ch);
        if ($op === 'size' && !$no) $res = (string)max(0, (int)curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD));
        curl_close($ch);
        if ($res === false || $no) {
            $hint = match (true) {
                $no === 67 => ' Check the user name and password.',
                $no === 60 && $this->proto() === 'sftp' => ' The server\'s key is not the one saved before. If the server really changed, enter its key fingerprint again (or clear it).',
                in_array($no, [6, 7, 28], true) => ' Check the server name and port.',
                $no === 64 => ' This server does not offer FTPS: choose SFTP, or plain FTP if it is on your own network.',
                default => '',
            };
            throw new RuntimeException(strtoupper($this->proto()) . ': ' . rtrim($err !== '' ? $err : curl_strerror($no), '.') . '.' . $hint);
        }
        return is_string($res) ? $res : '';
    }

    public function test(): string
    {
        $n = count($this->list());
        return 'Connected to ' . $this->cfg['host'] . ' over ' . strtoupper($this->proto()) . ($n ? " ($n backup" . ($n > 1 ? 's' : '') . ' found).' : '.');
    }

    public function put(string $file, string $name): void
    {
        $in = self::$transport ? null : fopen($file, 'rb');
        try {
            $this->run('put', $this->url($name), [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $in, CURLOPT_INFILESIZE => filesize($file), 'file' => $file]);
        } finally {
            if ($in) fclose($in);
        }
    }

    public function list(): array
    {
        try {
            $raw = $this->run('list', $this->url(), [CURLOPT_DIRLISTONLY => true]);
        } catch (RuntimeException $e) {
            // An empty or missing folder is not an error before the first backup.
            if (preg_match('~(550|78|No such|not found|does not exist)~i', $e->getMessage())) return [];
            throw $e;
        }
        $out = [];
        foreach (preg_split('~\r?\n~', trim($raw)) as $line) {
            $name = basename(trim($line));
            if (!BackupArchive::isOurs($name)) continue;
            $size = 0;
            try { $size = (int)$this->run('size', $this->url($name), [CURLOPT_NOBODY => true]); } catch (Throwable) {}
            $out[] = ['name' => $name, 'size' => $size];
        }
        return $out;
    }

    public function get(string $name, string $to): void
    {
        $tmp = $to . '.part';
        $fh = self::$transport ? null : fopen($tmp, 'wb');
        try {
            $this->run('get', $this->url($name), [CURLOPT_FILE => $fh, 'to' => $tmp]);
        } catch (Throwable $e) {
            if ($fh) fclose($fh);
            @unlink($tmp);
            throw $e;
        }
        if ($fh) fclose($fh);
        rename($tmp, $to);
    }

    public function delete(string $name): void
    {
        $f = $this->folder();
        $path = ($f !== '' ? $f . '/' : '') . $name;
        // Both run in the login folder (curl sends quote commands before it changes folder).
        $cmd = $this->proto() === 'sftp' ? 'rm "' . $path . '"' : 'DELE ' . $path;
        $this->run('delete', $this->url(), [CURLOPT_NOBODY => true, CURLOPT_QUOTE => [$cmd], CURLOPT_DIRLISTONLY => true]);
    }
}
