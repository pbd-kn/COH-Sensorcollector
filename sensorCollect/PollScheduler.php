<?php
declare(strict_types=1);

namespace PbdKn\cohSensorcollector;

use DateTimeImmutable;

final class PollScheduler
{
    private array $lastStart = [];
    private array $devices = [];
    private array $warned = [];

    public function refresh(array $sensors, int $globalMinutes, Logger $logger): void
    {
        $this->devices = [];
        foreach ($sensors as $row) {
            $id = $row['geraeteID'];
            if (isset($this->devices[$id])) {
                continue;
            }

            $interval = (int) ($row['pollInterval'] ?? 0);
            $from = $to = '';
            if (($row['pollQuietTime'] ?? '') == '1') {
                $from = (string) ($row['pollQuietFrom'] ?? '');
                $to = (string) ($row['pollQuietTo'] ?? '');
                $pattern = '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D';
                if (!preg_match($pattern, $from) || !preg_match($pattern, $to) || $from === $to) {
                    if (!isset($this->warned[$id])) {
                        $logger->Error("Ungültige Ruhezeit für $id. Abfrage bis zur Korrektur ausgesetzt.");
                    }
                    $this->warned[$id] = true;
                    $this->devices[$id] = ['blocked' => true];
                    continue;
                }
            }
            unset($this->warned[$id]);
            $this->devices[$id] = [
                'interval' => $interval > 0 ? $interval : max(1, $globalMinutes) * 60,
                'from' => $from,
                'to' => $to,
            ];
        }
        $this->lastStart = array_intersect_key($this->lastStart, $this->devices);
        $this->warned = array_intersect_key($this->warned, $this->devices);
    }

    public function deviceSettings(): array
    {
        return $this->devices;
    }

    private function waitingTime(string $id, DateTimeImmutable $now): int
    {
        $device = $this->devices[$id] ?? null;
        if (!$device || !empty($device['blocked'])) {
            return 30;
        }
        $from = $device['from'];
        $to = $device['to'];
        $time = $now->format('H:i');
        if ($from !== '' && ($from < $to
            ? $time >= $from && $time < $to
            : $time >= $from || $time < $to)) {
            // Lokale Uhrzeit auch bei Zeitumstellung neu bewerten.
            return 60 - (int) $now->format('s');
        }

        return isset($this->lastStart[$id])
            ? max(0, $this->lastStart[$id] + $device['interval'] - $now->getTimestamp())
            : 0;
    }

    public function isDue(string $id, DateTimeImmutable $now): bool
    {
        return $this->waitingTime($id, $now) === 0;
    }

    public function markStarted(string $id, DateTimeImmutable $now): void
    {
        $this->lastStart[$id] = $now->getTimestamp();
    }

    public function sleepSeconds(DateTimeImmutable $now): int
    {
        // Auch bei langen Intervallen Änderungen aus Contao übernehmen.
        $seconds = 30;
        foreach (array_keys($this->devices) as $id) {
            $seconds = min($seconds, $this->waitingTime((string) $id, $now));
        }
        return max(1, $seconds);
    }
}
