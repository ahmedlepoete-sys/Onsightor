<?php
declare(strict_types=1);

/** Notes on dates ("new design", "10 articles published"), shown as markers on every chart. */
final class Annotations
{
    /** Notes for a site (plus notes for all sites) between two days, inclusive. */
    public static function between(int $siteId, string $fromDay, string $toDay): array
    {
        $st = Db::get()->prepare('SELECT * FROM annotations WHERE (website_id = ? OR website_id IS NULL) AND day >= ? AND day <= ? ORDER BY day, id');
        $st->execute([$siteId, $fromDay, $toDay]);
        return $st->fetchAll();
    }

    /** @return string|null error */
    public static function add(?int $siteId, string $day, string $text): ?string
    {
        $text = trim(preg_replace('~\s+~u', ' ', $text));
        if (!preg_match('~^\d{4}-\d{2}-\d{2}$~', $day) || !checkdate((int)substr($day, 5, 2), (int)substr($day, 8, 2), (int)substr($day, 0, 4))) return 'Choose a valid date.';
        if ($text === '' || mb_strlen($text) > 140) return 'Write a short note (max 140 characters).';
        Db::get()->prepare('INSERT INTO annotations(website_id, day, text, created_at) VALUES(?,?,?,?)')->execute([$siteId, $day, $text, time()]);
        return null;
    }

    public static function delete(int $id): void
    {
        Db::get()->prepare('DELETE FROM annotations WHERE id = ?')->execute([$id]);
    }

    /**
     * Map notes onto chart buckets (from Range::buckets()).
     * @return array<int,array{i:int,text:string}>  bucket index → combined text
     */
    public static function forBuckets(array $notes, array $buckets, DateTimeZone $tz): array
    {
        $out = [];
        foreach ($notes as $n) {
            $ts = (new DateTimeImmutable($n['day'] . ' 12:00:00', $tz))->getTimestamp();
            $dayStart = (new DateTimeImmutable($n['day'] . ' 00:00:00', $tz))->getTimestamp();
            foreach ($buckets as $i => [, $a, $b]) {
                // daily/monthly buckets: noon inside; hourly buckets: mark the start of that day
                if (($ts >= $a && $ts < $b && ($b - $a) > 3600) || (($b - $a) <= 3600 && $dayStart >= $a && $dayStart < $b)) {
                    $prefix = $n['website_id'] === null ? '★ ' : '';
                    $out[$i] = isset($out[$i]) ? ['i' => $i, 'text' => $out[$i]['text'] . ' · ' . $prefix . $n['text']] : ['i' => $i, 'text' => $prefix . $n['text']];
                    break;
                }
            }
        }
        return array_values($out);
    }
}
