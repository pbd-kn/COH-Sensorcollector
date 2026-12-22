<?php
declare(strict_types=1);

namespace PbdKn\cohSensorcollector;

/** Nur Metadaten, keine Messwerte, URLs oder Fehlermeldungen aus Geräten. */
final class PollReport
{
    private array $latest = [];
    private array $lines = [];

    public function begin(array $sensors): void
    {
        $this->lines = [];
        $this->latest = array_intersect_key($this->latest, array_flip(array_column($sensors, 'geraeteID')));
    }

    public function record(string $id, int $start, int $durationMs, int $received, int $expected, string $status): void
    {
        $row = compact('id', 'start', 'durationMs', 'received', 'expected', 'status');
        $row['gap'] = isset($this->latest[$id]) ? $start - $this->latest[$id]['start'] : null;
        $this->latest[$id] = $row;
    }

    public function snapshot(array $devices, \DateTimeImmutable $now): array
    {
        $rows = [];
        foreach ($devices as $id => $device) {
            $last = $this->latest[$id] ?? [];
            $from = $device['from'] ?? '';
            $to = $device['to'] ?? '';
            $next = null;
            if (empty($device['blocked'])) {
                $next = $last ? $now->setTimestamp($last['start'] + $device['interval']) : $now;
                if ($next < $now) {
                    $next = $now;
                }
                $time = $next->format('H:i');
                if ($from !== '' && ($from < $to ? $time >= $from && $time < $to : $time >= $from || $time < $to)) {
                    if ($time >= $from && $from > $to) {
                        $next = $next->modify('+1 day');
                    }
                    $next = $next->setTime((int) substr($to, 0, 2), (int) substr($to, 3));
                }
            }
            $rows[] = $last + [
                'id' => (string) $id,
                'status' => 'Ausstehend',
                'interval' => $device['interval'] ?? 0,
                'quiet' => $from ? $from.'–'.$to : '',
                'next' => $next?->getTimestamp(),
            ];
        }
        return ['at' => $now->getTimestamp(), 'devices' => $rows];
    }

    public function addLine(array $row): void
    {
        $this->lines[] = sprintf('%s | Start %s | %s | %d/%d Werte | %d ms | Abstand %s | Soll %d s | geplant %s',
            preg_replace('/[\x00-\x1f\x7f]/', '', $row['id']), date('H:i:s', $row['start']), $row['status'],
            $row['received'], $row['expected'], $row['durationMs'],
            $row['gap'] === null ? 'Erstabruf' : $row['gap'].' s', $row['interval'],
            date('H:i:s', $row['next']));
    }

    public function lines(): array
    {
        return $this->lines;
    }
}
