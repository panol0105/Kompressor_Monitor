<?php
/**
 * Verknüpft die Variablen der Instanz „ModBus Gerät“ (Vorlage SAM4_ModBusGeraet_*.json)
 * mit dem KompressorMonitor. Einmal ausführen – und erneut, wenn in der Vorlage
 * Kompressoren/Trockner aktiviert oder deaktiviert wurden.
 */

$geraetID = 0;      // Instanz-ID „ModBus Gerät“ (SAM 4.0)
$monitorID = 0;     // Instanz-ID KompressorMonitor

// optional je Kompressor-Nr.
$namen = [
    // 1 => 'K1 · SM 15',
];
$energiezaehler = [
    // 1 => 12345,     // Variablen-ID eines eigenen kWh-Zählers (fortlaufend)
];
$nennleistung = [
    // 1 => 15.0,      // kW
];


// ============================================

if (!IPS_InstanceExists($geraetID) || !IPS_InstanceExists($monitorID)) {
    echo 'Bitte $geraetID und $monitorID eintragen.';
    return;
}

$v = function (string $ident) use ($geraetID): int {
    $id = @IPS_GetObjectIDByIdent($ident, $geraetID);
    return $id === false ? 0 : (int)$id;
};

$list = [];

for ($k = 1; $k <= 16; $k++) {

    // aktiv = Zustandsvariable existiert (in der Vorlage angehakt)
    if ($v('k' . $k . '_zustand') === 0) {
        continue;
    }

    $lo = $k % 2 === 1 ? $k : $k - 1;

    $list[] = [
        'Name' => $namen[$k] ?? ('K' . $k),
        'StatusVar' => $v('sam_status_k' . $lo . '_k' . ($lo + 1)),
        'Byte' => $k % 2 === 1 ? 1 : 0,
        'CommNo' => $k,
        'EnergyVar' => (int)($energiezaehler[$k] ?? 0),
        'PowerVar' => $v('k' . $k . '_leistung'),
        'FlowVar' => $v('k' . $k . '_liefermenge'),
        'VETVar' => $v('k' . $k . '_vet'),
        'RPMVar' => $v('k' . $k . '_drehzahl'),
        'RatedKW' => (float)($nennleistung[$k] ?? 0)
    ];
}

$dryers = [];

for ($d = 1; $d <= 16; $d++) {

    if ($v('d' . $d . '_zustand') === 0) {
        continue;
    }

    $lo = $d % 2 === 1 ? $d : $d - 1;

    $dryers[] = [
        'Name' => 'Trockner ' . $d,
        'StatusVar' => $v('sam_status_d' . $lo . '_d' . ($lo + 1)),
        'Byte' => $d % 2 === 1 ? 1 : 0
    ];
}

$station = [
    'StPressureVar' => 'sam_netzdruck',
    'StFlowVar' => 'sam_liefermenge',
    'StPowerVar' => 'sam_leistung',
    'StVolumeVar' => 'sam_liefervolumen',
    'StEnergyVar' => 'sam_gesamtarbeit',
    'StSpecificVar' => 'sam_spez_leistung',
    'StSpecResetVar' => 'sam_spez_leistung_reset',
    'StCommVar' => 'sam_komm_wort',
    'StStatusVar' => 'sam_status_wort',
    'StPANumberVar' => 'sam_pa_nummer'
];

IPS_SetProperty($monitorID, 'Compressors', json_encode($list));
IPS_SetProperty($monitorID, 'Dryers', json_encode($dryers));

foreach ($station as $prop => $ident) {
    IPS_SetProperty($monitorID, $prop, $v($ident));
}

// ohne eigene Zähler je Kompressor: Stationsenergie aus dem SAM
IPS_SetProperty($monitorID, 'StationEnergySource', $energiezaehler ? 0 : 1);
IPS_ApplyChanges($monitorID);

echo 'KompressorMonitor verknüpft: ' . count($list) . ' Kompressoren, ' . count($dryers) . " Trockner\n";

foreach ($list as $c) {
    echo $c['Name'] . ': Status ' . $c['StatusVar'] . ' · Leistung ' . ($c['PowerVar'] ?: '–')
        . ' · Liefermenge ' . ($c['FlowVar'] ?: '–') . ' · Zähler ' . ($c['EnergyVar'] ?: '–') . "\n";
}
