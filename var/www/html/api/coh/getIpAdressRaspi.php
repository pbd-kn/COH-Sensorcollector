<?php

// ---------------------------------------------------
// Netzwerkgeräte auf dem Raspberry Pi ermitteln
// ---------------------------------------------------
function getIpAdressRaspi(): array
{
    // ---------------------------------------------------
    // Geräte-Mapping
    // ---------------------------------------------------

    $deviceMap = [
        "b8-d8-12-a1-e0-4f" => "IQBox",
        "d4-8a-fc-15-ff-98" => "Tasmota",
        "98-6d-35-c2-54-61" => "myPV",
        "d8-3a-dd-66-0c-92" => "Raspberry",
        "60-e8-5b-6e-b0-44" => "SYR Leckage (WLAN)",
        "c4-98-94-e1-2e-b9" => "SYR Leckage (LAN)",
        "30-e3-a4-a9-16-31" => "Laptop-DellXPS (WLAN)",
        "c0-47-0e-7a-20-30" => "Laptop-DellXPS (LAN)",
        "e0-28-6d-ba-67-13" => "Fritzbox Gateway",
        "00-04-00-61-61-f1" => "E352 Drucker",
        "c4-de-e2-ea-cb-e3" => "Wechselrichter",
        "38-f4-06-10-68-cf" => "Buderus Tcp Adapter",
    ];

    $devices = [];

    // ---------------------------------------------------
    // Zulässige Netzwerkzustände
    // ---------------------------------------------------

    $validStates = [
        'REACHABLE',
        'STALE',
        'DELAY',
        'PROBE',
        'PERMANENT'
    ];

    // ---------------------------------------------------
    // Nachbartabelle als JSON einlesen
    // ---------------------------------------------------

    $output = shell_exec('/usr/bin/ip -j -4 neigh show');

    $neighbors = json_decode((string) $output, true);

    if (!is_array($neighbors))
    {
        $neighbors = [];
    }

    // ---------------------------------------------------
    // Netzwerkgeräte auswerten
    // ---------------------------------------------------

    foreach ($neighbors as $neighbor)
    {
        $ip = $neighbor['dst'] ?? '';

        // Nur gültige IPv4-Adressen
        if (!filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4
        ))
        {
            continue;
        }

        // Broadcast ausschließen
        if (
            $ip === '192.168.178.255' ||
            $ip === '255.255.255.255'
        )
        {
            continue;
        }

        // Multicast ausschließen
        $firstOctet = (int) explode('.', $ip)[0];

        if ($firstOctet >= 224 && $firstOctet <= 239)
        {
            continue;
        }

        // ---------------------------------------------------
        // Netzwerkstatus überprüfen
        // ---------------------------------------------------

        $states = (array) ($neighbor['state'] ?? []);

        $states = array_map('strtoupper', $states);

        // Fehlgeschlagene oder unvollständige Einträge
        // grundsätzlich ignorieren
        if (array_intersect(
            $states,
            ['FAILED', 'INCOMPLETE', 'NONE']
        ))
        {
            continue;
        }

        // Nur zulässige Zustände übernehmen
        if (empty(array_intersect($states, $validStates)))
        {
            continue;
        }

        // ---------------------------------------------------
        // MAC-Adresse ermitteln
        // ---------------------------------------------------

        $mac = strtolower(
            str_replace(
                ':',
                '-',
                $neighbor['lladdr'] ?? ''
            )
        );

        // MAC-Adresse auf Gültigkeit überprüfen
        if (!preg_match(
            '/^[0-9a-f]{2}(?:-[0-9a-f]{2}){5}$/D',
            $mac
        ))
        {
            continue;
        }

        // Ungültige MAC-Adressen ausschließen
        if (
            $mac === '00-00-00-00-00-00' ||
            $mac === 'ff-ff-ff-ff-ff-ff'
        )
        {
            continue;
        }

        // ---------------------------------------------------
        // Gerätetyp anhand der MAC-Adresse bestimmen
        // ---------------------------------------------------

        $type = $deviceMap[$mac] ?? 'unknown';

        // ---------------------------------------------------
        // Hostname ermitteln
        // ---------------------------------------------------

        $hostname = @gethostbyaddr($ip);

        // Falls keine Namensauflösung möglich ist,
        // Geräte-Mapping als Ersatz verwenden
        if (
            $hostname === false ||
            $hostname === '' ||
            $hostname === $ip
        )
        {
            $hostname = $deviceMap[$mac] ?? 'Unbekannt';
        }

        // ---------------------------------------------------
        // Gerät übernehmen
        // ---------------------------------------------------

        $devices[$mac] = [
            'ip'       => $ip,
            'mac'      => $mac,
            'hostname' => $hostname,
            'type'     => $type
        ];
    }

    // ---------------------------------------------------
    // Eigene physische Netzwerkschnittstellen
    // des Raspberry Pi ermitteln
    // ---------------------------------------------------

    $interfaces = json_decode(
        (string) shell_exec(
            '/usr/bin/ip -j -4 address show scope global'
        ),
        true
    );

    foreach (is_array($interfaces) ? $interfaces : [] as $interface)
    {
        $name = $interface['ifname'] ?? '';

        if (
            !is_string($name) ||
            !preg_match('/^[a-zA-Z0-9_.-]+$/D', $name)
        )
        {
            continue;
        }

        $sysPath = '/sys/class/net/' . $name;

        // Virtuelle Schnittstellen ausschließen
        // Nur aktive physische Schnittstellen verwenden
        if (
            !is_dir($sysPath . '/device') ||
            ($interface['operstate'] ?? '') !== 'UP'
        )
        {
            continue;
        }

        // Eigene MAC-Adresse ermitteln
        $mac = strtolower(
            str_replace(
                ':',
                '-',
                trim(
                    (string) @file_get_contents(
                        $sysPath . '/address'
                    )
                )
            )
        );

        if (!preg_match(
            '/^[0-9a-f]{2}(?:-[0-9a-f]{2}){5}$/D',
            $mac
        ))
        {
            continue;
        }

        foreach ($interface['addr_info'] ?? [] as $address)
        {
            $ip = $address['local'] ?? '';

            if (!filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV4
            ))
            {
                continue;
            }

            // Eigenen Hostnamen ermitteln
            $hostname = @gethostbyaddr($ip);

            if (
                $hostname === false ||
                $hostname === '' ||
                $hostname === $ip
            )
            {
                $hostname = gethostname() ?: 'Raspberry';
            }

            $devices[$mac] = [
                'ip'       => $ip,
                'mac'      => $mac,
                'hostname' => $hostname,
                'type'     => 'Raspberry'
            ];

            // Ein Eintrag pro MAC-Adresse
            break;
        }
    }

    // ---------------------------------------------------
    // Numerisch nach IP-Adresse sortieren
    // MAC-Adressen als Array-Schlüssel erhalten
    // ---------------------------------------------------

    uasort($devices, function ($a, $b)
    {
        return ip2long($a['ip']) <=> ip2long($b['ip']);
    });

    // ---------------------------------------------------
    // Ausgabe
    // ---------------------------------------------------

    return $devices;
}