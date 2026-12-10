<?php
declare(strict_types=1);

/**
 * Dropbox destination. Uses Dropbox's "App folder" access: Onsightor only ever sees Apps/<app name>/ in the
 * person's Dropbox, nothing else. Sign-in is OAuth with PKCE and no redirect: the person opens Dropbox,
 * clicks Allow and pastes the code shown. We keep the long-lived refresh token, never their password.
 */
final class BackupDropbox
{
    /** Onsightor's own Dropbox app key (public by design with PKCE). People can use their own app key instead. */
    public const APP_KEY = '';
    private const CHUNK = 8 * 1024 * 1024;
    private const SINGLE_MAX = 8 * 1024 * 1024;   // bigger files go in pieces, so memory use stays small

    private ?string $access = null;

    public function __construct(private array $cfg) {}

    public static function appKey(array $cfg = []): string
    {
        $k = trim((string)($cfg['app_key'] ?? ''));
        return $k !== '' ? $k : self::APP_KEY;
    }

    /** Step 1: the link to open, and the verifier to keep until the code comes back. */
    public static function authorizeUrl(string $appKey): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $url = 'https://www.dropbox.com/oauth2/authorize?' . http_build_query([
            'client_id' => $appKey, 'response_type' => 'code', 'token_access_type' => 'offline',
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ]);
        return [$url, $verifier];
    }

    /**
     * The "Get Dropbox auth code" link, kept in the session until the code comes back, so the link the person
     * opened and the code they paste always belong together.
     */
    public static function pendingLink(string $appKey): string
    {
        $p = $_SESSION['dbx'] ?? null;
        if (!is_array($p) || ($p['key'] ?? '') !== $appKey || ($p['at'] ?? 0) < time() - 3000) {
            [$url, $verifier] = self::authorizeUrl($appKey);
            $_SESSION['dbx'] = $p = ['key' => $appKey, 'url' => $url, 'verifier' => $verifier, 'at' => time()];
        }
        return (string)$p['url'];
    }

    /** Trade a pasted code for a refresh token, using the link kept by pendingLink(). */
    public static function finish(string $appKey, string $code): string
    {
        $p = $_SESSION['dbx'] ?? null;
        if (!is_array($p) || ($p['key'] ?? '') !== $appKey) throw new RuntimeException('Click “Get Dropbox auth code” again, then paste the new code.');
        $token = self::exchange($appKey, $code, (string)$p['verifier']);
        unset($_SESSION['dbx']);
        return $token;
    }

    /** Step 2: trade the pasted code for a refresh token. */
    public static function exchange(string $appKey, string $code, string $verifier): string
    {
        [$st, $body] = BackupHttp::send('POST', 'https://api.dropboxapi.com/oauth2/token', ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'grant_type' => 'authorization_code', 'code' => trim($code), 'client_id' => $appKey, 'code_verifier' => $verifier,
        ]), null, null, 30);
        $j = json_decode($body, true);
        if ($st !== 200 || empty($j['refresh_token'])) throw new RuntimeException('Dropbox did not accept this code (' . ($j['error_description'] ?? $j['error'] ?? 'HTTP ' . $st) . '). Codes work once and expire quickly: click “Get Dropbox auth code” again.');
        return (string)$j['refresh_token'];
    }

    private function token(): string
    {
        if ($this->access) return $this->access;
        if (empty($this->cfg['refresh_token'])) throw new RuntimeException('Dropbox is not connected.');
        [$st, $body] = BackupHttp::send('POST', 'https://api.dropboxapi.com/oauth2/token', ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'grant_type' => 'refresh_token', 'refresh_token' => $this->cfg['refresh_token'], 'client_id' => self::appKey($this->cfg),
        ]), null, null, 30);
        $j = json_decode($body, true);
        if ($st !== 200 || empty($j['access_token'])) throw new RuntimeException('Dropbox refused the connection (' . ($j['error_description'] ?? $j['error'] ?? 'HTTP ' . $st) . '). Connect Dropbox again.');
        return $this->access = (string)$j['access_token'];
    }

    private function folder(): string
    {
        $f = trim((string)($this->cfg['folder'] ?? ''), '/ ');
        return $f === '' ? '' : '/' . $f;
    }

    private function rpc(string $endpoint, array $args): array
    {
        [$st, $body] = BackupHttp::send('POST', 'https://api.dropboxapi.com/2/' . $endpoint, ['Authorization: Bearer ' . $this->token(), 'Content-Type: application/json'], json_encode($args, JSON_UNESCAPED_SLASHES), null, null, 60);
        $j = json_decode($body, true);
        if ($st !== 200) throw new RuntimeException('Dropbox: ' . (is_array($j) ? ($j['error_summary'] ?? 'HTTP ' . $st) : trim(substr($body, 0, 200))));
        return is_array($j) ? $j : [];
    }

    private function content(string $endpoint, array $arg, ?string $body = null, ?string $download = null): array
    {
        $h = ['Authorization: Bearer ' . $this->token(), 'Dropbox-API-Arg: ' . json_encode($arg, JSON_UNESCAPED_SLASHES)];
        if ($body !== null) $h[] = 'Content-Type: application/octet-stream';
        [$st, $out] = BackupHttp::send('POST', 'https://content.dropboxapi.com/2/' . $endpoint, $h, $body ?? '', null, $download);
        $j = json_decode($out, true);
        if ($st !== 200) throw new RuntimeException('Dropbox: ' . (is_array($j) ? ($j['error_summary'] ?? 'HTTP ' . $st) : 'HTTP ' . $st . ' ' . trim(substr($out, 0, 200))));
        return is_array($j) ? $j : [];
    }

    public function test(): string
    {
        $this->list();
        $acc = $this->rpc('users/get_current_account', []);
        return 'Connected to the Dropbox of ' . ($acc['email'] ?? 'this account') . '.';
    }

    public function put(string $file, string $name): void
    {
        $path = $this->folder() . '/' . $name;
        $size = filesize($file);
        if ($size <= self::SINGLE_MAX) {
            $this->content('files/upload', ['path' => $path, 'mode' => 'overwrite', 'mute' => true], (string)file_get_contents($file));
            return;
        }
        // Big files go in 8 MB pieces; the last piece is sent with "finish".
        $fh = fopen($file, 'rb');
        if (!$fh) throw new RuntimeException('Cannot read the backup file.');
        $sid = (string)($this->content('files/upload_session/start', ['close' => false], '')['session_id'] ?? '');
        $offset = 0;
        while (true) {
            $chunk = (string)fread($fh, self::CHUNK);
            if ($offset + strlen($chunk) >= $size) break;
            $this->content('files/upload_session/append_v2', ['cursor' => ['session_id' => $sid, 'offset' => $offset], 'close' => false], $chunk);
            $offset += strlen($chunk);
        }
        fclose($fh);
        $this->content('files/upload_session/finish', ['cursor' => ['session_id' => $sid, 'offset' => $offset], 'commit' => ['path' => $path, 'mode' => 'overwrite', 'mute' => true]], $chunk);
    }

    public function list(): array
    {
        $out = [];
        try {
            $r = $this->rpc('files/list_folder', ['path' => $this->folder(), 'limit' => 2000]);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'not_found')) return [];
            throw $e;
        }
        while (true) {
            foreach ($r['entries'] ?? [] as $e) {
                if (($e['.tag'] ?? '') === 'file' && BackupArchive::isOurs((string)$e['name'])) $out[] = ['name' => (string)$e['name'], 'size' => (int)($e['size'] ?? 0)];
            }
            if (empty($r['has_more'])) break;
            $r = $this->rpc('files/list_folder/continue', ['cursor' => $r['cursor']]);
        }
        return $out;
    }

    public function get(string $name, string $to): void
    {
        $this->content('files/download', ['path' => $this->folder() . '/' . $name], null, $to);
    }

    public function delete(string $name): void
    {
        $this->rpc('files/delete_v2', ['path' => $this->folder() . '/' . $name]);
    }
}
