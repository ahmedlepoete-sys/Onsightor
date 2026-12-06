<?php
declare(strict_types=1);

/** A reporting period in a site's timezone, converted to UTC timestamps [from, to). */
final class Range
{
    public const PRESETS = [
        'today' => 'Today', 'yesterday' => 'Yesterday', '7d' => 'Last 7 days', '30d' => 'Last 30 days',
        'month' => 'This month', 'lastmonth' => 'Last month', '90d' => 'Last 90 days', '12m' => 'Last 12 months',
        'custom' => 'Custom',
    ];

    public function __construct(
        public string $key,
        public int $from,
        public int $to,
        public DateTimeZone $tz,
        public string $label,
    ) {}

    public static function fromRequest(string $key, ?string $fromDate, ?string $toDate, string $tzName): self
    {
        $tz = new DateTimeZone($tzName);
        $today = new DateTimeImmutable('today', $tz);
        if (!isset(self::PRESETS[$key])) $key = '7d';
        [$a, $b] = match ($key) {
            'today'     => [$today, $today->modify('+1 day')],
            'yesterday' => [$today->modify('-1 day'), $today],
            '30d'       => [$today->modify('-29 days'), $today->modify('+1 day')],
            '90d'       => [$today->modify('-89 days'), $today->modify('+1 day')],
            '12m'       => [$today->modify('first day of this month')->modify('-11 months'), $today->modify('+1 day')],
            'month'     => [$today->modify('first day of this month'), $today->modify('+1 day')],
            'lastmonth' => [$today->modify('first day of last month'), $today->modify('first day of this month')],
            'custom'    => self::custom($fromDate, $toDate, $tz, $today),
            default     => [$today->modify('-6 days'), $today->modify('+1 day')],
        };
        $label = $key === 'custom'
            ? $a->format('j M Y') . ' – ' . $b->modify('-1 day')->format('j M Y')
            : self::PRESETS[$key];
        return new self($key, $a->getTimestamp(), $b->getTimestamp(), $tz, $label);
    }

    private static function custom(?string $f, ?string $t, DateTimeZone $tz, DateTimeImmutable $today): array
    {
        $re = '~^\d{4}-\d{2}-\d{2}$~';
        $a = ($f && preg_match($re, $f)) ? new DateTimeImmutable($f, $tz) : $today->modify('-6 days');
        $b = ($t && preg_match($re, $t)) ? (new DateTimeImmutable($t, $tz))->modify('+1 day') : $today->modify('+1 day');
        if ($b <= $a) $b = $a->modify('+1 day');
        if ($a->diff($b)->days > 3660) $a = $b->modify('-3660 days');
        return [$a, $b];
    }

    /** Same-length period immediately before this one. */
    public function previous(): array
    {
        $len = $this->to - $this->from;
        return [$this->from - $len, $this->from];
    }

    /** Chart buckets as [label, from, to] honouring the timezone (DST-safe). */
    public function buckets(): array
    {
        $a = (new DateTimeImmutable('@' . $this->from))->setTimezone($this->tz);
        $end = (new DateTimeImmutable('@' . $this->to))->setTimezone($this->tz);
        $days = ($this->to - $this->from) / 86400;
        [$step, $fmt] = match (true) {
            $days <= 2   => ['+1 hour', 'H:00'],
            $days <= 120 => ['+1 day', 'j M'],
            default      => ['+1 month', 'M Y'],
        };
        if ($step === '+1 month') $a = $a->modify('first day of this month');
        $out = [];
        while ($a < $end && count($out) < 400) {
            // Hours use real elapsed time so DST changes keep 23/25 buckets; days/months use wall-clock.
            $n = $step === '+1 hour' ? $a->setTimestamp($a->getTimestamp() + 3600) : $a->modify($step);
            $out[] = [$days <= 2 && $days > 1 ? $a->format('D H:00') : $a->format($fmt), $a->getTimestamp(), min($n->getTimestamp(), $this->to)];
            $a = $n;
        }
        return $out;
    }

    public function query(): array
    {
        $q = ['range' => $this->key];
        if ($this->key === 'custom') {
            $q['from'] = (new DateTimeImmutable('@' . $this->from))->setTimezone($this->tz)->format('Y-m-d');
            $q['to'] = (new DateTimeImmutable('@' . ($this->to - 1)))->setTimezone($this->tz)->format('Y-m-d');
        }
        return $q;
    }
}
