<?php
declare(strict_types=1);

/**
 * Minimal pure-PHP reader for MaxMind DB (.mmdb) files — GeoLite2, DB-IP Lite, etc.
 * Reads from disk on demand (no full file load), so large City databases are fine.
 */
final class Mmdb
{
    private $fh;
    private int $nodeCount;
    private int $recordSize;
    private int $ipVersion;
    private int $treeSize;
    private int $dataStart;
    private int $ipv4Start = 0;
    private array $meta = [];

    public function __construct(string $file)
    {
        $this->fh = fopen($file, 'rb');
        if (!$this->fh) throw new RuntimeException('Cannot open mmdb file');
        $size = filesize($file);
        $tailLen = min($size, 128 * 1024);
        $tail = $this->read($size - $tailLen, $tailLen);
        $pos = strrpos($tail, "\xAB\xCD\xEFMaxMind.com");
        if ($pos === false) throw new RuntimeException('Invalid mmdb file (no metadata)');
        $metaStart = $size - $tailLen + $pos + 14;
        [$meta] = $this->decode($metaStart, $metaStart);
        $this->meta = is_array($meta) ? $meta : [];
        $this->nodeCount  = (int)$meta['node_count'];
        $this->recordSize = (int)$meta['record_size'];
        $this->ipVersion  = (int)$meta['ip_version'];
        if (!in_array($this->recordSize, [24, 28, 32], true)) throw new RuntimeException('Unsupported record size');
        $this->treeSize  = intdiv($this->recordSize * 2, 8) * $this->nodeCount;
        $this->dataStart = $this->treeSize + 16;
        if ($this->ipVersion === 6) {
            $node = 0;
            for ($i = 0; $i < 96 && $node < $this->nodeCount; $i++) $node = $this->record($node, 0);
            $this->ipv4Start = $node;
        }
    }

    public function databaseType(): string { return (string)($this->meta['database_type'] ?? ''); }

    public function __destruct() { if (is_resource($this->fh)) fclose($this->fh); }

    /** @return array|null decoded record for the IP, or null when not found */
    public function lookup(string $ip): ?array
    {
        $packed = @inet_pton($ip);
        if ($packed === false) return null;
        $bits = strlen($packed) * 8;
        if ($bits === 128 && $this->ipVersion === 4) return null;
        $node = ($bits === 32 && $this->ipVersion === 6) ? $this->ipv4Start : 0;
        for ($i = 0; $i < $bits && $node < $this->nodeCount; $i++) {
            $bit = (ord($packed[$i >> 3]) >> (7 - ($i & 7))) & 1;
            $node = $this->record($node, $bit);
        }
        if ($node === $this->nodeCount) return null;
        if ($node < $this->nodeCount) return null;
        $offset = $this->dataStart + ($node - $this->nodeCount - 16);
        [$val] = $this->decode($offset, $this->dataStart);
        return is_array($val) ? $val : null;
    }

    private function read(int $offset, int $len): string
    {
        if ($len === 0) return '';
        fseek($this->fh, $offset);
        $s = fread($this->fh, $len);
        if ($s === false || strlen($s) !== $len) throw new RuntimeException('mmdb read error');
        return $s;
    }

    private function record(int $node, int $bit): int
    {
        switch ($this->recordSize) {
            case 24:
                $b = $this->read($node * 6 + $bit * 3, 3);
                return (ord($b[0]) << 16) | (ord($b[1]) << 8) | ord($b[2]);
            case 28:
                $b = $this->read($node * 7, 7);
                if ($bit === 0) return ((ord($b[3]) & 0xF0) << 20) | (ord($b[0]) << 16) | (ord($b[1]) << 8) | ord($b[2]);
                return ((ord($b[3]) & 0x0F) << 24) | (ord($b[4]) << 16) | (ord($b[5]) << 8) | ord($b[6]);
            default:
                $b = $this->read($node * 8 + $bit * 4, 4);
                return unpack('N', $b)[1];
        }
    }

    private function uint(string $b): int
    {
        $n = 0;
        for ($i = 0, $l = strlen($b); $i < $l; $i++) $n = ($n << 8) | ord($b[$i]);
        return $n;
    }

    /** @return array{0:mixed,1:int} value and next offset. $base = start of the section pointers refer to. */
    private function decode(int $offset, int $base): array
    {
        $ctrl = ord($this->read($offset++, 1));
        $type = $ctrl >> 5;
        if ($type === 1) { // pointer
            $ss = ($ctrl >> 3) & 3;
            $vvv = $ctrl & 7;
            $b = $this->read($offset, $ss + 1);
            $offset += $ss + 1;
            $p = match ($ss) {
                0 => ($vvv << 8) | ord($b[0]),
                1 => (($vvv << 16) | $this->uint($b)) + 2048,
                2 => (($vvv << 24) | $this->uint($b)) + 526336,
                default => $this->uint($b),
            };
            [$val] = $this->decode($base + $p, $base);
            return [$val, $offset];
        }
        if ($type === 0) $type = 7 + ord($this->read($offset++, 1));
        $size = $ctrl & 0x1f;
        if ($size >= 29) {
            $n = $size - 28;
            $v = $this->uint($this->read($offset, $n));
            $offset += $n;
            $size = match ($n) { 1 => 29 + $v, 2 => 285 + $v, default => 65821 + $v };
        }
        switch ($type) {
            case 2: case 4: // utf8 string, bytes
                return [$this->read($offset, $size), $offset + $size];
            case 3:
                return [unpack('E', $this->read($offset, 8))[1], $offset + 8];
            case 15:
                return [unpack('G', $this->read($offset, 4))[1], $offset + 4];
            case 5: case 6: case 9: case 10: case 8:
                $raw = $this->read($offset, $size);
                $v = $size > 8 ? bin2hex($raw) : $this->uint($raw);
                if ($type === 8 && $size === 4 && $v >= 0x80000000) $v -= 0x100000000;
                return [$v, $offset + $size];
            case 7:
                $map = [];
                for ($i = 0; $i < $size; $i++) {
                    [$k, $offset] = $this->decode($offset, $base);
                    [$v, $offset] = $this->decode($offset, $base);
                    $map[(string)$k] = $v;
                }
                return [$map, $offset];
            case 11:
                $arr = [];
                for ($i = 0; $i < $size; $i++) { [$v, $offset] = $this->decode($offset, $base); $arr[] = $v; }
                return [$arr, $offset];
            case 14:
                return [$size !== 0, $offset];
            default:
                return [null, $offset + $size];
        }
    }
}
