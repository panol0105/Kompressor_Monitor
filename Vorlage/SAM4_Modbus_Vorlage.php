<?php
/**
 * KAESER SIGMA AIR MANAGER 4.0 – MODBUS-TCP-VORLAGE FÜR IP-SYMCON
 *
 * Grundlage: Prozessabbild ≥ sam_2.3.0, „Advanced“ (7_9696_PA_20D)
 * Tabelle 1_1 (ID 0–63) und Tabelle 1_2 (ID 64–106, nur Modbus TCP)
 *
 * Das Skript legt einmalig an (erneutes Ausführen aktualisiert):
 *   Client Socket  →  ModBus Gateway (Modbus TCP)  →  ModBus Devices
 * und befüllt auf Wunsch direkt die KompressorMonitor-Instanz.
 *
 * Ausführung: Skript in Symcon anlegen, Konfiguration anpassen,
 * zuerst mit $dryRun = true prüfen, dann mit false ausführen.
 *
 * Adressierung:
 *   Funktion 04 (Input Register):   Protokolladresse = ID      (30001 + ID)
 *   Funktion 03 (Holding Register): Protokolladresse = 256 + ID (40257 + ID)
 *   INT32/UINT32: High-Word an der niedrigeren Adresse (Big Endian)
 *
 * Wichtig:
 * - Es wird nur GELESEN. Fernsteuerung (Tabelle 2, Überwachungszähler)
 *   wird bewusst nicht angelegt.
 * - PA-Nummer (ID 47) muss 0 sein, sonst sendet der SAM das Abbild
 *   eines einzelnen Kompressors/Trockners (Vorgabe über Holding ID 9).
 * - Die drei Analogwerte je Kompressor sind am SAM-Display wählbar.
 *   Die Belegung unten MUSS mit der Einstellung am SAM übereinstimmen.
 */

// ============================================
// 1. KONFIGURATION
// ============================================

$dryRun = true;                // true = nur Registerliste ausgeben, nichts anlegen

$samHost = '192.168.0.50';      // IP-Adresse SAM 4.0
$samPort = 502;
$samUnitID = 1;                 // Modbus Geräte-ID / Unit-ID

$compressorCount = 4;           // 1 … 16
$dryerCount = 0;                // 0 … 16

// Namen (optional, sonst K1, K2 …)
$compressorNames = [
    // 1 => 'K1 · SM 15',
    // 2 => 'K2 · SM 15',
];

// Belegung der drei Analogwerte je Kompressor (Auswahl am SAM-Display)
// 'druck'       Netz-Istdruck pNloc     mbar       → bar
// 'drehzahl'    Motordrehzahl (SFC)     rpm
// 'vet'         Verdichtungsendtemp.    0,1 °C     → °C
// 'leistung'    Leistungsaufnahme       0,1 kW     → kW
// 'liefermenge' Liefermenge             0,1 m³/min → m³/min
// ''            Slot nicht anlegen
//
// Werksvorbelegung SAM: druck, drehzahl, vet
// EMPFEHLUNG für Energiemonitoring: leistung, liefermenge, vet
$slotDefault = ['druck', 'drehzahl', 'vet'];

$slotOverride = [
    // 1 => ['leistung', 'liefermenge', 'vet'],
    // 3 => ['leistung', 'liefermenge', 'drehzahl'],   // SFC
];

$functionCode = 4;              // 4 = Input Register, 3 = Holding Register

$pollStatusMs = 5000;           // Statusworte
$pollAnalogMs = 5000;           // Druck, Leistung, Liefermenge …
$pollCounterMs = 30000;         // kWh- und m³-Zähler

$swapWords = false;             // SAM: High-Word zuerst → false

$parentCategory = 0;            // Kategorie für die Geräte (0 = Root)

$monitorID = 0;                 // Instanz-ID KompressorMonitor (0 = nicht befüllen)

// Externe Energiezähler je Kompressor (Variablen-ID, kWh fortlaufend)
$energyMeters = [
    // 1 => 12345,
    // 2 => 12346,
];


// ============================================
// 2. REGISTERKARTE (aus dem Prozessabbild)
// ============================================

const SAM_SLOTS = [
    'druck' => ['Netz-Istdruck pNloc', 'bar', 0.001],
    'drehzahl' => ['Motordrehzahl', 'rpm', 1.0],
    'vet' => ['Verdichtungsendtemperatur', '°C', 0.1],
    'leistung' => ['Leistungsaufnahme', 'kW', 0.1],
    'liefermenge' => ['Liefermenge', 'm³/min', 0.1]
];

/** ID des Statusworts für Kompressor k (1…16) */
function samStatusID(int $k): int
{
    $pair = intdiv($k - 1, 2);              // 0 … 7
    return $pair < 4 ? 7 * $pair : 64 + 7 * ($pair - 4);
}

/** IDs der drei Analogwerte für Kompressor k */
function samAnalogIDs(int $k): array
{
    $base = samStatusID($k);
    $off = ($k % 2 === 1) ? 1 : 4;          // ungerade: +1…+3, gerade: +4…+6
    return [$base + $off, $base + $off + 1, $base + $off + 2];
}

/** ID des Statusworts für Trockner d (1…16) */
function samDryerID(int $d): int
{
    $pair = intdiv($d - 1, 2);              // 0 … 7
    return $pair < 4 ? 42 + $pair : 97 + ($pair - 4);
}

/** Bit für Kommunikationsstörung (ID 58) */
function samCommBit(int $k): int
{
    return $k <= 8 ? 7 + $k : $k - 9;
}

// Stationswerte: Ident => [ID, Name, Typ, Faktor, Einheit, Poll]
$station = [
    'SAM_Druck' => [46, 'Netzdruck', 'short', 0.001, 'bar', $pollAnalogMs],
    'SAM_PA' => [47, 'PA-Nummer (muss 0 sein)', 'short', 1.0, '', $pollCounterMs],
    'SAM_Flow' => [48, 'Liefervolumenstrom', 'int32', 0.001, 'm³/min', $pollAnalogMs],
    'SAM_Power' => [50, 'Elektrische Leistungsaufnahme', 'int32', 0.001, 'kW', $pollAnalogMs],
    'SAM_Volume' => [52, 'Gesamtliefervolumen', 'uint32', 1.0, 'm³', $pollCounterMs],
    'SAM_Energy' => [54, 'Elektrische Gesamtarbeit', 'uint32', 1.0, 'kWh', $pollCounterMs],
    'SAM_SpecNow' => [56, 'Spezifische Leistung aktuell', 'short', 0.001, 'kW/(m³/min)', $pollAnalogMs],
    'SAM_SpecReset' => [57, 'Spezifische Leistung seit Reset', 'short', 0.001, 'kW/(m³/min)', $pollCounterMs],
    'SAM_Comm' => [58, 'Kommunikationsstörung K1–K16 (Wort)', 'word', 1.0, '', $pollStatusMs],
    'SAM_Status' => [59, 'Stationsstatus (Wort)', 'word', 1.0, '', $pollStatusMs]
];

$plan = [];   // [Ident, ID, Name, Typ, Faktor, Einheit, Poll]

foreach ($station as $ident => $def) {
    $plan[] = array_merge([$ident], $def);
}

$compressors = [];

for ($k = 1; $k <= max(0, min(16, $compressorCount)); $k++) {

    $name = $compressorNames[$k] ?? ('K' . $k);
    $sid = samStatusID($k);
    $pairIdent = 'SAM_StatusWort_' . $sid;

    if (!in_array($pairIdent, array_column($plan, 0), true)) {
        $a = $k % 2 === 1 ? $k : $k - 1;
        $plan[] = [$pairIdent, $sid, 'Statuswort K' . $a . ' (High) / K' . ($a + 1) . ' (Low)', 'word', 1.0, '', $pollStatusMs];
    }

    $slots = $slotOverride[$k] ?? $slotDefault;
    $ids = samAnalogIDs($k);
    $vars = ['status' => $pairIdent, 'high' => $k % 2 === 1];

    foreach ($ids as $i => $id) {

        $slot = $slots[$i] ?? '';

        if ($slot === '' || !isset(SAM_SLOTS[$slot])) {
            continue;
        }

        [$label, $unit, $factor] = SAM_SLOTS[$slot];
        $ident = 'SAM_K' . $k . '_' . $slot;
        $plan[] = [$ident, $id, $name . ' ' . $label, 'short', $factor, $unit, $pollAnalogMs];
        $vars[$slot] = $ident;
    }

    $compressors[$k] = ['name' => $name, 'vars' => $vars];
}

for ($d = 1; $d <= max(0, min(16, $dryerCount)); $d++) {

    $id = samDryerID($d);
    $ident = 'SAM_TrocknerWort_' . $id;

    if (!in_array($ident, array_column($plan, 0), true)) {
        $a = $d % 2 === 1 ? $d : $d - 1;
        $plan[] = [$ident, $id, 'Statuswort Trockner ' . $a . ' (High) / ' . ($a + 1) . ' (Low)', 'word', 1.0, '', $pollStatusMs];
    }
}


// ============================================
// 3. TROCKENLAUF: NUR AUSGEBEN
// ============================================

$offset = $functionCode === 3 ? 256 : 0;
$regBase = $functionCode === 3 ? 40001 : 30001;

echo str_pad('Ident', 26) . str_pad('ID', 5) . str_pad('Adr.', 6) . str_pad('Register', 10)
    . str_pad('Typ', 8) . str_pad('Faktor', 8) . str_pad('Einheit', 13) . "Name\n";
echo str_repeat('-', 120) . "\n";

foreach ($plan as $p) {
    [$ident, $id, $name, $type, $factor, $unit] = $p;
    echo str_pad($ident, 26) . str_pad((string)$id, 5) . str_pad((string)($id + $offset), 6)
        . str_pad((string)($regBase + $id + $offset), 10) . str_pad($type, 8)
        . str_pad((string)$factor, 8) . str_pad($unit, 13) . $name . "\n";
}

echo "\nStatusbyte Kompressor (High-Byte = ungerade K, Low-Byte = gerade K):\n"
    . "  Bit 0 EIN · 1 EIN+Fernbetrieb · 2 Motor läuft · 3 Lastlauf · 4 Leerlauf\n"
    . "  Bit 5 Sammelstörung · 6 Sammelwarnung · 7 Sammelwartung\n"
    . "Stationsstatus ID 59: Bit 9 Station AUS · 10 Hand · 11 Automatik · 12 Zeitsteuerung\n"
    . "  13 Fernbetrieb · 5 Sammelstörung · 6 Sammelwartung · 7 Komm.-Störung Leittechnik\n"
    . "Kommunikationsstörung ID 58: K1…K8 = Bit 8…15, K9…K16 = Bit 0…7\n\n";

if ($dryRun) {
    echo "TROCKENLAUF – es wurde nichts angelegt. \$dryRun = false setzen und erneut ausführen.\n";
    return;
}


// ============================================
// 4. SYMCON-INSTANZEN ANLEGEN
// ============================================

const GUID_SOCKET = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';
const GUID_GATEWAY = '{A5F663AB-C400-4FE5-B207-4D67CC030564}';
const GUID_DEVICE = '{CB197E50-273D-4535-8C91-BB35273E3CA5}';

/** setzt nur Eigenschaften, die die Instanz wirklich hat */
function samSetProps(int $id, array $props): void
{
    $conf = json_decode(IPS_GetConfiguration($id), true) ?: [];

    foreach ($props as $k => $v) {
        if (array_key_exists($k, $conf)) {
            IPS_SetProperty($id, $k, $v);
        } else {
            echo '  Hinweis: Eigenschaft „' . $k . '“ gibt es bei #' . $id . " nicht – übersprungen\n";
        }
    }

    if (IPS_HasChanges($id)) {
        IPS_ApplyChanges($id);
    }
}

/**
 * Liest die Datentyp-Auswahl aus dem Formular eines Modbus Device,
 * damit die Nummern zur installierten Symcon-Version passen.
 */
function samDataTypes(int $deviceID): array
{
    // Rückfall (Symcon 5–8): 0 Bit, 1 Byte, 2 Word, 3 DWord, 4 Char, 5 Short, 6 Integer, 7 Real
    $map = ['word' => 2, 'uint32' => 3, 'short' => 5, 'int32' => 6];

    $form = json_decode(IPS_GetConfigurationForm($deviceID), true);
    $options = null;

    $walk = function ($node) use (&$walk, &$options) {
        if (!is_array($node)) {
            return;
        }
        if (($node['name'] ?? '') === 'DataType' && isset($node['options'])) {
            $options = $node['options'];
            return;
        }
        foreach ($node as $child) {
            $walk($child);
        }
    };

    $walk($form);

    if (!is_array($options)) {
        echo "  Datentypen: Formular nicht lesbar, verwende Standardnummern\n";
        return $map;
    }

    foreach ($options as $o) {

        $c = mb_strtolower((string)($o['caption'] ?? ''));
        $v = (int)($o['value'] ?? -1);

        if (preg_match('/\bdword\b/', $c)) {
            $map['uint32'] = $v;
        } elseif (preg_match('/\bword\b/', $c)) {
            $map['word'] = $v;
        } elseif (preg_match('/\bshort\b/', $c)) {
            $map['short'] = $v;
        } elseif (preg_match('/\binteger\b/', $c)) {
            $map['int32'] = $v;
        }
    }

    echo '  Datentypen erkannt: ' . json_encode($map) . "\n";

    return $map;
}

function samFindVar(int $deviceID): int
{
    foreach (IPS_GetChildrenIDs($deviceID) as $child) {
        if (IPS_VariableExists($child)) {
            return $child;
        }
    }

    return 0;
}

// ---------- Kategorie ----------

$cat = @IPS_GetObjectIDByIdent('SAM4_Modbus', $parentCategory);

if ($cat === false) {
    $cat = IPS_CreateCategory();
    IPS_SetParent($cat, $parentCategory);
    IPS_SetIdent($cat, 'SAM4_Modbus');
}

IPS_SetName($cat, 'KAESER SAM 4.0 (Modbus)');

// ---------- Gateway + Client Socket ----------

$gw = 0;

foreach (IPS_GetInstanceListByModuleID(GUID_GATEWAY) as $id) {
    if (IPS_GetName($id) === 'SAM 4.0 Modbus Gateway') {
        $gw = $id;
        break;
    }
}

if ($gw === 0) {
    $gw = IPS_CreateInstance(GUID_GATEWAY);
    IPS_SetName($gw, 'SAM 4.0 Modbus Gateway');
    echo "Gateway angelegt: #$gw\n";
}

$io = (int)IPS_GetInstance($gw)['ConnectionID'];

if ($io === 0 || IPS_GetInstance($io)['ModuleInfo']['ModuleID'] !== GUID_SOCKET) {
    $io = IPS_CreateInstance(GUID_SOCKET);
    IPS_SetName($io, 'SAM 4.0 Client Socket');
    IPS_ConnectInstance($gw, $io);
    echo "Client Socket angelegt: #$io\n";
}

samSetProps($io, ['Host' => $samHost, 'Port' => $samPort, 'Open' => true]);
samSetProps($gw, ['GatewayMode' => 0, 'DeviceID' => $samUnitID, 'SwapWords' => $swapWords]);

// ---------- Modbus Devices ----------

$types = null;
$varIDs = [];
$pos = 0;

foreach ($plan as $p) {

    [$ident, $id, $name, $type, $factor, $unit, $poll] = $p;

    $dev = @IPS_GetObjectIDByIdent($ident, $cat);

    if ($dev === false) {
        $dev = IPS_CreateInstance(GUID_DEVICE);
        IPS_SetParent($dev, $cat);
        IPS_SetIdent($dev, $ident);
    }

    if ((int)IPS_GetInstance($dev)['ConnectionID'] !== $gw) {
        if ((int)IPS_GetInstance($dev)['ConnectionID'] > 0) {
            IPS_DisconnectInstance($dev);
        }
        IPS_ConnectInstance($dev, $gw);
    }

    IPS_SetName($dev, $name . ($unit !== '' ? ' (' . $unit . ')' : ''));
    IPS_SetPosition($dev, $pos++);

    if ($types === null) {
        $types = samDataTypes($dev);
    }

    samSetProps($dev, [
        'DataType' => $types[$type],
        'EmulateStatus' => false,
        'Poller' => $poll,
        'ReadAddress' => $id + $offset,
        'ReadFunctionCode' => $functionCode,
        'Factor' => $factor
    ]);

    $var = samFindVar($dev);

    if ($var > 0) {
        IPS_SetName($var, 'Wert');

        // Nur lesen: keine Schaltaktion in der Visu (1 = Aktion deaktiviert),
        // damit nie versehentlich in SAM-Holding-Register geschrieben wird
        IPS_SetVariableCustomAction($var, 1);
    } else {
        echo "  Hinweis: Variable von $name noch nicht vorhanden (wird beim ersten Lesen angelegt)\n";
    }

    $varIDs[$ident] = $var;
}

echo "\nAngelegt / aktualisiert: " . count($plan) . " Modbus Devices in Kategorie #$cat\n";


// ============================================
// 5. KOMPRESSORMONITOR BEFÜLLEN
// ============================================

if ($monitorID > 0 && IPS_InstanceExists($monitorID)) {

    $list = [];

    foreach ($compressors as $k => $c) {

        $v = $c['vars'];

        $list[] = [
            'Name' => $c['name'],
            'StatusVar' => $varIDs[$v['status']] ?? 0,
            'Byte' => $v['high'] ? 1 : 0,
            'CommNo' => $k,
            'EnergyVar' => (int)($energyMeters[$k] ?? 0),
            'PowerVar' => isset($v['leistung']) ? ($varIDs[$v['leistung']] ?? 0) : 0,
            'FlowVar' => isset($v['liefermenge']) ? ($varIDs[$v['liefermenge']] ?? 0) : 0,
            'VETVar' => isset($v['vet']) ? ($varIDs[$v['vet']] ?? 0) : 0,
            'RPMVar' => isset($v['drehzahl']) ? ($varIDs[$v['drehzahl']] ?? 0) : 0,
            'RatedKW' => 0
        ];
    }

    $dryers = [];

    for ($d = 1; $d <= max(0, min(16, $dryerCount)); $d++) {
        $dryers[] = [
            'Name' => 'Trockner ' . $d,
            'StatusVar' => $varIDs['SAM_TrocknerWort_' . samDryerID($d)] ?? 0,
            'Byte' => $d % 2 === 1 ? 1 : 0
        ];
    }

    IPS_SetProperty($monitorID, 'Compressors', json_encode($list));
    IPS_SetProperty($monitorID, 'Dryers', json_encode($dryers));
    IPS_SetProperty($monitorID, 'StPressureVar', $varIDs['SAM_Druck'] ?? 0);
    IPS_SetProperty($monitorID, 'StFlowVar', $varIDs['SAM_Flow'] ?? 0);
    IPS_SetProperty($monitorID, 'StPowerVar', $varIDs['SAM_Power'] ?? 0);
    IPS_SetProperty($monitorID, 'StVolumeVar', $varIDs['SAM_Volume'] ?? 0);
    IPS_SetProperty($monitorID, 'StEnergyVar', $varIDs['SAM_Energy'] ?? 0);
    IPS_SetProperty($monitorID, 'StSpecificVar', $varIDs['SAM_SpecNow'] ?? 0);
    IPS_SetProperty($monitorID, 'StCommVar', $varIDs['SAM_Comm'] ?? 0);
    IPS_SetProperty($monitorID, 'StStatusVar', $varIDs['SAM_Status'] ?? 0);
    IPS_SetProperty($monitorID, 'StPANumberVar', $varIDs['SAM_PA'] ?? 0);

    // Ohne eigene Zähler je Kompressor: Stationsenergie aus dem SAM
    IPS_SetProperty($monitorID, 'StationEnergySource', $energyMeters ? 0 : 1);

    IPS_ApplyChanges($monitorID);

    echo "KompressorMonitor #$monitorID konfiguriert (" . count($list) . " Kompressoren)\n";
}

echo "\nNächste Schritte:\n"
    . "1. Nach ~10 s prüfen: PA-Nummer = 0, Netzdruck plausibel (z. B. 6–8 bar).\n"
    . "2. Gesamtarbeit / Gesamtliefervolumen mit dem SAM-Display vergleichen.\n"
    . "   Riesige Werte → SwapWords im Gateway umschalten.\n"
    . "3. Analogwerte je Kompressor mit dem SAM-Display vergleichen (Slot-Belegung!).\n";
