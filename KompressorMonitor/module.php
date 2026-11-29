<?php

declare(strict_types=1);

/**
 * KOMPRESSORMONITOR – SYMCON-MODUL
 *
 * Dashboard für eine Druckluftstation mit mehreren Kompressoren
 * (KAESER SIGMA AIR MANAGER 4.0, Prozessabbild ≥ sam_2.3.0).
 *
 * Design wie Maschinenmonitor:
 * Poppins · Schrift RGB(84,87,90) · Hintergrund RGB(240,240,240)
 * Karten weiß · Statusfarben Grün / Gelb / Rot
 *
 * Schichten (Beginn einstellbar, Standard 06:00, 3 × 8 h):
 * Früh 06–14 · Spät 14–22 · Nacht 22–06
 *
 * Je Kompressor:
 * - Strom: eigener Energiezähler (kWh) oder Leistung (kW) integriert
 * - Zeiten Last / Leerlauf / Bereit / AUS / Störung
 * - Energie je Zustand → Leerlaufenergie
 * - Motorstarts, Lastspiele
 * - Liefermenge und spezifische Energie (kWh/m³), falls vorhanden
 *
 * Station:
 * - Netzdruck Ø / min / max, Liefermenge, Leistung
 * - spezifische Energie, Kosten, Monatsprognose
 * - Grundlast- bzw. Leckage-Indikator
 *
 * Öffentliche Funktionen:
 * KMON_Update(int $InstanceID)     Messwerte verarbeiten
 * KMON_Render(int $InstanceID)     Dashboard sofort neu zeichnen
 * KMON_ResetData(int $InstanceID)  Archiv und Zustand löschen
 */
class KompressorMonitor extends IPSModule
{
    private const ST_AUS = 0;
    private const ST_BEREIT = 1;
    private const ST_LEER = 2;
    private const ST_LAST = 3;
    private const ST_STOER = 4;
    private const ST_KOMM = 5;
    private const ST_UNBEK = 6;

    // [Text, Pill-Klasse, Farbe]
    private const STATES = [
        0 => ['AUS', 'muted', '#cbd5e1'],
        1 => ['Bereit', 'blue', '#93c5fd'],
        2 => ['Leerlauf', 'warn', '#f59e0b'],
        3 => ['Last', 'good', '#16a34a'],
        4 => ['Störung', 'bad', '#dc2626'],
        5 => ['Komm.-Störung', 'bad', '#991b1b'],
        6 => ['Unbekannt', 'muted', '#e2e8f0']
    ];

    private const C_VARS = [
        'State', 'Power', 'EnergyShift', 'EnergyMonth',
        'LoadShift', 'IdleEnergyMonth', 'StartsShift'
    ];

    /** Hinweise zur Datenqualität während eines Laufs */
    private $issues = [];

    /** veraltete Messwerte während eines Laufs */
    private $stale = [];


    // ============================================
    // 1. SYMCON-LEBENSZYKLUS
    // ============================================

    public function Create()
    {
        parent::Create();

        // Kompressoren und Trockner (Listen)
        $this->RegisterPropertyString('Compressors', '[]');
        $this->RegisterPropertyString('Dryers', '[]');

        // Station (SAM 4.0)
        $this->RegisterPropertyInteger('StPressureVar', 0);
        $this->RegisterPropertyInteger('StFlowVar', 0);
        $this->RegisterPropertyInteger('StPowerVar', 0);
        $this->RegisterPropertyInteger('StVolumeVar', 0);
        $this->RegisterPropertyInteger('StEnergyVar', 0);
        $this->RegisterPropertyInteger('StSpecificVar', 0);
        $this->RegisterPropertyInteger('StCommVar', 0);
        $this->RegisterPropertyInteger('StStatusVar', 0);
        $this->RegisterPropertyInteger('StPANumberVar', 0);
        $this->RegisterPropertyInteger('ProductionVar', 0);
        $this->RegisterPropertyInteger('StationEnergySource', 0);

        // Einstellungen
        $this->RegisterPropertyString('Title', 'Druckluftstation');
        $this->RegisterPropertyFloat('PricePerKWh', 0.20);
        $this->RegisterPropertyInteger('ShiftStart', 6);
        $this->RegisterPropertyInteger('Interval', 10);
        $this->RegisterPropertyInteger('HtmlRefresh', 60);
        $this->RegisterPropertyInteger('MaxGap', 120);
        $this->RegisterPropertyInteger('StaleSeconds', 300);
        $this->RegisterPropertyInteger('Days', 7);
        $this->RegisterPropertyInteger('MonthRows', 12);
        $this->RegisterPropertyInteger('ChartHours', 8);
        $this->RegisterPropertyInteger('ArchiveShifts', 63);
        $this->RegisterPropertyInteger('ArchiveMonths', 36);
        $this->RegisterPropertyFloat('IdleThresholdPct', 10);
        $this->RegisterPropertyFloat('LoadThresholdPct', 45);
        $this->RegisterPropertyString('Font', 'lokal');

        // Gespeicherte Daten
        $this->RegisterAttributeString('State', '{}');
        $this->RegisterAttributeString('Archive', '[]');
        $this->RegisterAttributeString('MonthArchive', '[]');
        $this->RegisterAttributeString('History', '[]');

        $this->RegisterTimer(
            'Update',
            0,
            'KMON_Update($_IPS[\'TARGET\']);'
        );
    }


    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->EnsureProfiles();

        // ---------- Station ----------
        $this->RegisterVariableString('Dashboard', 'Kompressoren – Übersicht', '~HTMLBox', 1);
        $this->RegisterVariableString('Quality', 'Datenqualität', '', 2);
        $this->RegisterVariableString('Shift', 'Aktuelle Schicht', '', 3);

        $this->RegisterVariableFloat('EnergyShift', 'Station: Energie Schicht', 'KMON.kWh', 10);
        $this->RegisterVariableFloat('VolumeShift', 'Station: Liefermenge Schicht', 'KMON.m3', 11);
        $this->RegisterVariableFloat('SpecificShift', 'Station: spez. Energie Schicht', 'KMON.kWhm3', 12);
        $this->RegisterVariableFloat('CostShift', 'Station: Kosten Schicht', 'KMON.EUR', 13);
        $this->RegisterVariableFloat('PressureAvgShift', 'Station: Netzdruck Ø Schicht', 'KMON.bar', 14);

        $this->RegisterVariableFloat('EnergyMonth', 'Station: Energie Monat', 'KMON.kWh', 20);
        $this->RegisterVariableFloat('VolumeMonth', 'Station: Liefermenge Monat', 'KMON.m3', 21);
        $this->RegisterVariableFloat('SpecificMonth', 'Station: spez. Energie Monat', 'KMON.kWhm3', 22);
        $this->RegisterVariableFloat('CostMonth', 'Station: Kosten Monat', 'KMON.EUR', 23);
        $this->RegisterVariableFloat('IdleShareMonth', 'Station: Leerlaufenergie Monat', 'KMON.Pct', 24);
        $this->RegisterVariableFloat('ForecastMonth', 'Station: Prognose Monat', 'KMON.kWh', 25);
        $this->RegisterVariableFloat('BaseLoad', 'Station: Grundlast / Leckage', 'KMON.m3min', 26);

        // ---------- Kompressoren ----------
        $comps = $this->Compressors();

        foreach ($comps as $i => $c) {

            $n = $i + 1;
            $p = 100 + $n * 10;

            $defs = [
                'State' => ['int', 'Zustand', 'KMON.State'],
                'Power' => ['float', 'Leistung', 'KMON.kW'],
                'EnergyShift' => ['float', 'Energie Schicht', 'KMON.kWh'],
                'EnergyMonth' => ['float', 'Energie Monat', 'KMON.kWh'],
                'LoadShift' => ['float', 'Lastanteil Schicht', 'KMON.Pct'],
                'IdleEnergyMonth' => ['float', 'Leerlaufenergie Monat', 'KMON.Pct'],
                'StartsShift' => ['int', 'Motorstarts Schicht', '']
            ];

            $j = 0;
            foreach ($defs as $suffix => $def) {

                $ident = 'C' . $n . '_' . $suffix;
                $name = $c['name'] . ': ' . $def[1];

                $id = $def[0] === 'int'
                    ? $this->RegisterVariableInteger($ident, $name, $def[2], $p + $j)
                    : $this->RegisterVariableFloat($ident, $name, $def[2], $p + $j);

                IPS_SetName($id, $name);
                $j++;
            }
        }

        // überzählige Kompressor-Variablen entfernen
        for ($n = count($comps) + 1; $n <= 32; $n++) {
            foreach (self::C_VARS as $suffix) {
                if (@IPS_GetObjectIDByIdent('C' . $n . '_' . $suffix, $this->InstanceID) !== false) {
                    $this->UnregisterVariable('C' . $n . '_' . $suffix);
                }
            }
        }

        $this->SetStatus($comps ? 102 : 104);

        $this->SetTimerInterval(
            'Update',
            max(5, $this->ReadPropertyInteger('Interval')) * 1000
        );

        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->Run(true);
        }
    }


    // ============================================
    // 2. ÖFFENTLICHE FUNKTIONEN
    // ============================================

    public function Update(): void
    {
        $this->Run(false);
    }


    public function Render(): void
    {
        $this->Run(true);
    }


    private function Run(bool $forceHtml): void
    {
        $lock = 'KMON_' . $this->InstanceID;

        if (!IPS_SemaphoreEnter($lock, 5000)) {
            $this->SendDebug('Update', 'beschäftigt', 0);
            return;
        }

        try {
            $this->DoUpdate($forceHtml);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }


    public function ResetData(): void
    {
        $this->WriteAttributeString('State', '{}');
        $this->WriteAttributeString('Archive', '[]');
        $this->WriteAttributeString('MonthArchive', '[]');
        $this->WriteAttributeString('History', '[]');

        $this->Run(true);
    }


    /** Zeitquelle (für Tests überschreibbar) */
    protected function Now(): int
    {
        return time();
    }


    // ============================================
    // 3. KONFIGURATION
    // ============================================

    private function Compressors(): array
    {
        $list = json_decode($this->ReadPropertyString('Compressors'), true);

        if (!is_array($list)) {
            return [];
        }

        $out = [];
        $seen = [];

        foreach (array_values($list) as $i => $row) {

            $name = trim((string)($row['Name'] ?? ''));

            if ($name === '') {
                $name = 'K' . ($i + 1);
            }

            // Schlüssel für das Archiv: Name (Umbenennen = neuer Verlauf)
            $base = mb_strtolower($name);
            $key = $base;
            $k = 2;

            while (isset($seen[$key])) {
                $key = $base . '#' . $k++;
            }

            $seen[$key] = true;

            $out[] = [
                'name' => $name,
                'key' => $key,
                'status' => (int)($row['StatusVar'] ?? 0),
                'high' => (int)($row['Byte'] ?? 1) === 1,
                'comm' => (int)($row['CommNo'] ?? 0),
                'energy' => (int)($row['EnergyVar'] ?? 0),
                'power' => (int)($row['PowerVar'] ?? 0),
                'flow' => (int)($row['FlowVar'] ?? 0),
                'vet' => (int)($row['VETVar'] ?? 0),
                'rpm' => (int)($row['RPMVar'] ?? 0),
                'rated' => (float)($row['RatedKW'] ?? 0)
            ];
        }

        return $out;
    }


    private function Dryers(): array
    {
        $list = json_decode($this->ReadPropertyString('Dryers'), true);

        if (!is_array($list)) {
            return [];
        }

        $out = [];

        foreach (array_values($list) as $i => $row) {

            $name = trim((string)($row['Name'] ?? ''));

            $out[] = [
                'name' => $name !== '' ? $name : 'Trockner ' . ($i + 1),
                'status' => (int)($row['StatusVar'] ?? 0),
                'high' => (int)($row['Byte'] ?? 1) === 1
            ];
        }

        return $out;
    }


    private function EnsureProfiles(): void
    {
        $float = [
            'KMON.kW' => [' kW', 1],
            'KMON.kWh' => [' kWh', 1],
            'KMON.m3' => [' m³', 0],
            'KMON.m3min' => [' m³/min', 2],
            'KMON.kWhm3' => [' kWh/m³', 3],
            'KMON.EUR' => [' €', 2],
            'KMON.Pct' => [' %', 1],
            'KMON.bar' => [' bar', 2]
        ];

        foreach ($float as $name => $def) {

            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, 2);
            }

            IPS_SetVariableProfileText($name, '', $def[0]);
            IPS_SetVariableProfileDigits($name, $def[1]);
        }

        if (!IPS_VariableProfileExists('KMON.State')) {
            IPS_CreateVariableProfile('KMON.State', 1);
        }

        $colors = [0 => 0x94a3b8, 1 => 0x2563eb, 2 => 0xd97706, 3 => 0x16a34a, 4 => 0xdc2626, 5 => 0x991b1b, 6 => -1];

        foreach (self::STATES as $value => $def) {
            IPS_SetVariableProfileAssociation('KMON.State', $value, $def[0], '', $colors[$value]);
        }
    }


    // ============================================
    // 4. ZEITRÄUME
    // ============================================

    private function ShiftStartHour(): int
    {
        return max(0, min(7, $this->ReadPropertyInteger('ShiftStart')));
    }


    private function ShiftInfo(int $ts): array
    {
        $h0 = $this->ShiftStartHour();
        $hour = (int)date('G', $ts);
        $anchor = date('Y-m-d', $ts);

        if ($hour < $h0) {
            $anchor = date('Y-m-d', strtotime($anchor . ' -1 day'));
            $rel = $hour + 24 - $h0;
        } else {
            $rel = $hour - $h0;
        }

        $idx = min(2, intdiv($rel, 8));
        $names = ['Früh', 'Spät', 'Nacht'];

        $start = strtotime($anchor . sprintf(' %02d:00:00', $h0 + 8 * $idx));

        $end = $idx < 2
            ? strtotime($anchor . sprintf(' %02d:00:00', $h0 + 8 * ($idx + 1)))
            : strtotime(date('Y-m-d', strtotime($anchor . ' +1 day')) . sprintf(' %02d:00:00', $h0));

        return [
            'key' => $names[$idx] . '_' . $start,
            'name' => $names[$idx],
            'start' => $start,
            'end' => $end
        ];
    }


    private static function MonthInfo(int $ts): array
    {
        $start = strtotime(date('Y-m-01 00:00:00', $ts));

        return [
            'key' => date('Y-m', $start),
            'start' => $start,
            'end' => strtotime('+1 month', $start)
        ];
    }


    private function NewBucket(array $info, int $observed): array
    {
        $tolerance = max(30, $this->ReadPropertyInteger('MaxGap'));

        return $info + [
            'observed' => $observed,
            'partial' => $observed > $info['start'] + $tolerance,
            'gap' => false,
            'reset' => false,
            'st' => [
                'kwh' => 0.0,
                'm3' => 0.0,
                't' => 0,
                'pSum' => 0.0,
                'pT' => 0,
                'pMin' => null,
                'pMax' => null,
                'leakM3' => 0.0,
                'leakT' => 0
            ],
            'c' => []
        ];
    }


    private static function EnsureC(array &$bucket, string $key, string $name): void
    {
        if (!isset($bucket['c'][$key])) {
            $bucket['c'][$key] = [
                'name' => $name,
                'e' => array_fill(0, 7, 0.0),
                't' => array_fill(0, 7, 0),
                'm3' => 0.0,
                'hasFlow' => false,
                'starts' => 0,
                'cycles' => 0
            ];
        }

        $bucket['c'][$key]['name'] = $name;
    }


    /** Schicht / Monat abschließen: runden und Qualität bewerten */
    private static function Close(array $b): array
    {
        $b['complete'] = !($b['partial'] || $b['gap'] || $b['reset']);

        return self::RoundDeep($b);
    }


    private static function RoundDeep($v)
    {
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = self::RoundDeep($x);
            }
            return $v;
        }

        return is_float($v) ? round($v, 4) : $v;
    }


    // ============================================
    // 5. MESSWERTE LESEN
    // ============================================

    private function ReadVar(int $id, string $label): ?float
    {
        if ($id <= 0) {
            return null;
        }

        if (!IPS_VariableExists($id)) {
            $this->issues[] = 'Variable fehlt: ' . $label . ' (' . $id . ')';
            return null;
        }

        $v = GetValue($id);

        if (is_bool($v)) {
            $v = $v ? 1 : 0;
        }

        if (!is_numeric($v) || !is_finite((float)$v)) {
            $this->issues[] = 'Ungültiger Wert: ' . $label;
            return null;
        }

        $limit = $this->ReadPropertyInteger('StaleSeconds');

        if ($limit > 0) {

            $updated = (int)(IPS_GetVariable($id)['VariableUpdated'] ?? 0);

            if ($updated > 0 && $this->Now() - $updated > $limit) {
                $this->stale[] = $label;
            }
        }

        return (float)$v;
    }


    private function ReadWord(int $id, string $label): ?int
    {
        $v = $this->ReadVar($id, $label);

        return $v === null
            ? null
            : ((int)round($v)) & 0xFFFF;
    }


    private static function Bit(int $value, int $bit): bool
    {
        return (($value >> $bit) & 1) === 1;
    }


    // ============================================
    // 6. VERARBEITUNG
    // ============================================

    private function DoUpdate(bool $forceHtml): void
    {
        $this->issues = [];
        $this->stale = [];

        $now = $this->Now();
        $comps = $this->Compressors();
        $maxGap = max(30, $this->ReadPropertyInteger('MaxGap'));
        $price = $this->ReadPropertyFloat('PricePerKWh');

        // ---------- Station lesen ----------

        $s = [
            'p' => $this->ReadVar($this->ReadPropertyInteger('StPressureVar'), 'Netzdruck'),
            'flow' => $this->ReadVar($this->ReadPropertyInteger('StFlowVar'), 'Liefermenge Station'),
            'kW' => $this->ReadVar($this->ReadPropertyInteger('StPowerVar'), 'Leistung Station'),
            'vol' => $this->ReadVar($this->ReadPropertyInteger('StVolumeVar'), 'Gesamtliefervolumen'),
            'meter' => $this->ReadVar($this->ReadPropertyInteger('StEnergyVar'), 'Gesamtarbeit'),
            'spec' => $this->ReadVar($this->ReadPropertyInteger('StSpecificVar'), 'spez. Leistung'),
            'status' => $this->ReadWord($this->ReadPropertyInteger('StStatusVar'), 'Stationsstatus'),
            'comm' => $this->ReadWord($this->ReadPropertyInteger('StCommVar'), 'Kommunikationsstatus'),
            'pa' => $this->ReadVar($this->ReadPropertyInteger('StPANumberVar'), 'PA-Nummer')
        ];

        $prodID = $this->ReadPropertyInteger('ProductionVar');
        $prod = $this->ReadVar($prodID, 'Produktion');
        $s['prod'] = $prod === null ? null : $prod > 0;

        // ---------- Kompressoren lesen ----------

        $live = [];
        $idlePct = $this->ReadPropertyFloat('IdleThresholdPct');
        $loadPct = $this->ReadPropertyFloat('LoadThresholdPct');

        foreach ($comps as $c) {

            $l = [
                'name' => $c['name'],
                'rated' => $c['rated'],
                'kW' => $this->ReadVar($c['power'], $c['name'] . ' Leistung'),
                'meter' => $this->ReadVar($c['energy'], $c['name'] . ' Energiezähler'),
                'flow' => $this->ReadVar($c['flow'], $c['name'] . ' Liefermenge'),
                'vet' => $this->ReadVar($c['vet'], $c['name'] . ' VET'),
                'rpm' => $this->ReadVar($c['rpm'], $c['name'] . ' Drehzahl'),
                'hasFlow' => $c['flow'] > 0,
                'hasEnergy' => $c['energy'] > 0 || $c['power'] > 0,
                'comm' => false,
                'warn' => false,
                'maint' => false,
                'remote' => false,
                'motor' => false,
                'load' => false,
                'state' => self::ST_UNBEK
            ];

            // Kommunikationsstörung (ID 58): K1…K8 = Bit 8…15, K9…K16 = Bit 0…7
            if ($c['comm'] > 0 && $s['comm'] !== null) {
                $bit = $c['comm'] <= 8 ? 7 + $c['comm'] : $c['comm'] - 9;
                $l['comm'] = self::Bit($s['comm'], $bit);
            }

            $word = $this->ReadWord($c['status'], $c['name'] . ' Status');

            if ($word !== null) {

                // Bit 0 EIN · 1 EIN+Fern · 2 Motor · 3 Last · 4 Leerlauf
                // Bit 5 Störung · 6 Warnung · 7 Wartung
                $b = $c['high'] ? ($word >> 8) & 0xFF : $word & 0xFF;

                $on = self::Bit($b, 0);
                $l['remote'] = self::Bit($b, 1);
                $l['motor'] = self::Bit($b, 2);
                $l['load'] = self::Bit($b, 3);
                $idle = self::Bit($b, 4);
                $fault = self::Bit($b, 5);
                $l['warn'] = self::Bit($b, 6);
                $l['maint'] = self::Bit($b, 7);

                if ($fault) {
                    $l['state'] = self::ST_STOER;
                } elseif (!$on) {
                    $l['state'] = self::ST_AUS;
                } elseif ($l['load']) {
                    $l['state'] = self::ST_LAST;
                } elseif ($idle || $l['motor']) {
                    $l['state'] = self::ST_LEER;
                } else {
                    $l['state'] = self::ST_BEREIT;
                }

            } elseif ($l['kW'] !== null && $c['rated'] > 0) {

                // Ersatz: Zustand aus Leistung / Nennleistung
                $r = 100.0 * $l['kW'] / $c['rated'];

                $l['motor'] = $r >= $idlePct;
                $l['load'] = $r >= $loadPct;

                $l['state'] = $l['load']
                    ? self::ST_LAST
                    : ($l['motor'] ? self::ST_LEER : self::ST_BEREIT);
            }

            if ($l['comm']) {
                $l['state'] = self::ST_KOMM;
            }

            $live[$c['key']] = $l;
        }

        // ---------- Gespeicherte Daten ----------

        $state = json_decode($this->ReadAttributeString('State'), true);
        $archive = json_decode($this->ReadAttributeString('Archive'), true);
        $months = json_decode($this->ReadAttributeString('MonthArchive'), true);
        $history = json_decode($this->ReadAttributeString('History'), true);

        $state = is_array($state) ? $state : [];
        $archive = is_array($archive) ? $archive : [];
        $months = is_array($months) ? $months : [];
        $history = is_array($history) ? $history : [];

        $firstRun = !isset($state['lastTime'], $state['shift'], $state['month']);

        if ($firstRun) {

            $state = [
                'lastTime' => $now,
                'shift' => $this->NewBucket($this->ShiftInfo($now), $now),
                'month' => $this->NewBucket(self::MonthInfo($now), $now),
                'c' => [],
                'st' => []
            ];
        }

        $lastTime = (int)$state['lastTime'];

        if ($now < $lastTime) {
            $this->issues[] = 'Systemzeit liegt vor dem letzten Lauf';
            $lastTime = $now;
        }

        $dt = $now - $lastTime;
        $gap = $dt > $maxGap;
        $reset = false;
        $jump = false;

        $prevS = $state['st'] ?? [];

        // ---------- Deltas je Kompressor ----------

        $dc = [];
        $sumE = 0.0;
        $sumV = 0.0;
        $anyFlow = false;
        $anyEnergy = false;

        foreach ($live as $key => &$l) {

            $prevC = $state['c'][$key] ?? null;
            $e = 0.0;
            $v = 0.0;

            if ($l['meter'] !== null) {

                $anyEnergy = true;

                if ($prevC !== null && isset($prevC['meter']) && $dt > 0) {

                    $d = $l['meter'] - (float)$prevC['meter'];
                    $limit = max(3.0 * $l['rated'], 2000.0) * max($dt, 60) / 3600.0;

                    if ($d < 0) {
                        $reset = true;
                        $d = 0.0;
                    } elseif ($d > $limit) {
                        $jump = true;
                        $d = 0.0;
                    }

                    $e = $d;

                    if ($l['kW'] === null && !$gap) {
                        $l['kW'] = $e * 3600.0 / $dt;
                    }
                }

            } elseif ($l['kW'] !== null) {

                $anyEnergy = true;

                if ($prevC !== null && isset($prevC['kW']) && !$gap && $dt > 0) {
                    $e = max(0.0, ((float)$prevC['kW'] + $l['kW']) / 2.0) * $dt / 3600.0;
                }
            }

            if ($l['flow'] !== null) {

                $anyFlow = true;

                if ($prevC !== null && isset($prevC['flow']) && !$gap && $dt > 0) {
                    $v = max(0.0, ((float)$prevC['flow'] + $l['flow']) / 2.0) * $dt / 60.0;
                }
            }

            $prevState = isset($prevC['state'])
                ? (int)$prevC['state']
                : $l['state'];

            $dc[$key] = [
                'name' => $l['name'],
                'e' => $e,
                'v' => $v,
                'prev' => max(0, min(6, $prevState)),
                'hasFlow' => $l['hasFlow'],
                'start' => $prevC !== null && $l['motor'] && empty($prevC['motor']),
                'cycle' => $prevC !== null && $l['load'] && empty($prevC['load'])
            ];

            $sumE += $e;
            $sumV += $v;
        }
        unset($l);

        // ---------- Deltas Station ----------

        $useSam = $s['meter'] !== null
            && ($this->ReadPropertyInteger('StationEnergySource') === 1 || !$anyEnergy);

        $stE = $sumE;
        $energySrc = $anyEnergy ? 'Σ Kompressoren' : 'keine';

        if ($useSam) {

            $energySrc = 'SAM Gesamtarbeit';
            $stE = 0.0;

            if (isset($prevS['meter']) && $dt > 0) {

                $d = $s['meter'] - (float)$prevS['meter'];

                if ($d < 0) {
                    $reset = true;
                    $d = 0.0;
                } elseif ($d > 20000.0 * max($dt, 60) / 3600.0) {
                    $jump = true;
                    $d = 0.0;
                }

                $stE = $d;
            }
        }

        $stV = 0.0;
        $volumeSrc = 'keine';

        if ($s['vol'] !== null) {

            $volumeSrc = 'SAM Gesamtliefervolumen';

            if (isset($prevS['vol']) && $dt > 0) {

                $d = $s['vol'] - (float)$prevS['vol'];

                if ($d < 0) {
                    $reset = true;
                    $d = 0.0;
                } elseif ($d > 5000.0 * max($dt, 60) / 3600.0) {
                    $jump = true;
                    $d = 0.0;
                }

                $stV = $d;
            }

        } elseif ($s['flow'] !== null) {

            $volumeSrc = 'SAM Liefervolumenstrom';

            if (isset($prevS['flow']) && !$gap && $dt > 0) {
                $stV = max(0.0, ((float)$prevS['flow'] + $s['flow']) / 2.0) * $dt / 60.0;
            }

        } elseif ($anyFlow) {

            $volumeSrc = 'Σ Kompressoren';
            $stV = $sumV;
        }

        $pAvg = null;

        if ($s['p'] !== null) {
            $pAvg = (isset($prevS['p']) ? ((float)$prevS['p'] + $s['p']) / 2.0 : $s['p']);
        }

        $standstill = isset($prevS['prod']) && $prevS['prod'] === false;

        // ---------- Schicht- und Monatszuordnung ----------

        if ($dt > 0) {

            $cursor = $lastTime;
            $guard = 0;

            while ($cursor < $now && $guard++ < 2000) {

                $seg = $this->ShiftInfo($cursor);
                $mon = self::MonthInfo($cursor);

                if ($state['shift']['key'] !== $seg['key']) {
                    $archive[] = self::Close($state['shift']);
                    $state['shift'] = $this->NewBucket($seg, $cursor);
                }

                if ($state['month']['key'] !== $mon['key']) {
                    $months[] = self::Close($state['month']);
                    $state['month'] = $this->NewBucket($mon, $cursor);
                }

                $end = min($now, $seg['end'], $mon['end']);

                if ($end <= $cursor) {
                    break;
                }

                $dtSeg = $end - $cursor;
                $share = $dtSeg / $dt;

                foreach (['shift', 'month'] as $bk) {

                    $b = &$state[$bk];

                    $b['st']['kwh'] += $stE * $share;
                    $b['st']['m3'] += $stV * $share;

                    if (!$gap) {

                        $b['st']['t'] += $dtSeg;

                        if ($pAvg !== null) {
                            $b['st']['pSum'] += $pAvg * $dtSeg;
                            $b['st']['pT'] += $dtSeg;
                        }

                        if ($standstill) {
                            $b['st']['leakM3'] += $stV * $share;
                            $b['st']['leakT'] += $dtSeg;
                        }
                    }

                    foreach ($dc as $key => $d) {

                        self::EnsureC($b, $key, $d['name']);

                        $b['c'][$key]['e'][$d['prev']] += $d['e'] * $share;
                        $b['c'][$key]['m3'] += $d['v'] * $share;

                        if (!$gap) {
                            $b['c'][$key]['t'][$d['prev']] += $dtSeg;
                        }

                        if ($d['hasFlow']) {
                            $b['c'][$key]['hasFlow'] = true;
                        }
                    }

                    if ($gap) {
                        $b['gap'] = true;
                    }

                    if ($reset || $jump) {
                        $b['reset'] = true;
                    }

                    unset($b);
                }

                $cursor = $end;
            }
        }

        // Wechsel genau zum aktuellen Zeitpunkt
        $seg = $this->ShiftInfo($now);
        $mon = self::MonthInfo($now);

        if ($state['shift']['key'] !== $seg['key']) {
            $archive[] = self::Close($state['shift']);
            $state['shift'] = $this->NewBucket($seg, $now);
        }

        if ($state['month']['key'] !== $mon['key']) {
            $months[] = self::Close($state['month']);
            $state['month'] = $this->NewBucket($mon, $now);
        }

        // Starts, Lastspiele, Druckextreme (laufende Schicht / Monat)
        foreach (['shift', 'month'] as $bk) {

            foreach ($dc as $key => $d) {

                self::EnsureC($state[$bk], $key, $d['name']);

                if ($d['start']) {
                    $state[$bk]['c'][$key]['starts']++;
                }

                if ($d['cycle']) {
                    $state[$bk]['c'][$key]['cycles']++;
                }
            }

            if ($s['p'] !== null) {
                $st = &$state[$bk]['st'];
                $st['pMin'] = $st['pMin'] === null ? $s['p'] : min((float)$st['pMin'], $s['p']);
                $st['pMax'] = $st['pMax'] === null ? $s['p'] : max((float)$st['pMax'], $s['p']);
                unset($st);
            }
        }

        if ($reset) {
            IPS_LogMessage('KompressorMonitor', 'Zählerrücksprung erkannt');
        }

        if ($jump) {
            IPS_LogMessage('KompressorMonitor', 'Unplausibler Zählersprung verworfen (Wortreihenfolge prüfen?)');
        }

        // ---------- Letzte Werte merken ----------

        foreach ($live as $key => $l) {

            $prevC = $state['c'][$key] ?? [];

            $state['c'][$key] = [
                'meter' => $l['meter'] ?? ($prevC['meter'] ?? null),
                'kW' => $l['kW'],
                'flow' => $l['flow'],
                'state' => $l['state'],
                'motor' => $l['motor'],
                'load' => $l['load']
            ];
        }

        // entfernte Kompressoren vergessen
        $state['c'] = array_intersect_key($state['c'], $live);

        $state['st'] = [
            'meter' => $s['meter'] ?? ($prevS['meter'] ?? null),
            'vol' => $s['vol'] ?? ($prevS['vol'] ?? null),
            'flow' => $s['flow'],
            'p' => $s['p'],
            'prod' => $s['prod']
        ];

        $state['lastTime'] = $now;


        // ========================================
        // 7. KENNZAHLEN
        // ========================================

        $shift = $state['shift'];
        $month = $state['month'];

        $sS = self::StationStats($shift, $price);
        $mS = self::StationStats($month, $price);

        // Live-Werte Station
        $sumKW = null;
        $sumFlow = null;
        $nLoad = 0;
        $nRun = 0;

        foreach ($live as $l) {

            if ($l['kW'] !== null) {
                $sumKW = ($sumKW ?? 0.0) + $l['kW'];
            }

            if ($l['flow'] !== null) {
                $sumFlow = ($sumFlow ?? 0.0) + $l['flow'];
            }

            if ($l['state'] === self::ST_LAST) {
                $nLoad++;
            }

            if ($l['state'] === self::ST_LAST || $l['state'] === self::ST_LEER) {
                $nRun++;
            }
        }

        $kWNow = $s['kW'] ?? $sumKW;
        $flowNow = $s['flow'] ?? $sumFlow;

        $specNow = $s['spec'] ?? (
            ($kWNow !== null && $flowNow !== null && $flowNow > 0.05)
                ? $kWNow / $flowNow
                : null
        );

        // Prognose Monat
        // Hochrechnung des beobachteten Zeitraums auf den ganzen Monat
        $elapsed = $now - max((int)$month['start'], (int)($month['observed'] ?? $month['start']));
        $monthLen = (int)$month['end'] - (int)$month['start'];

        $forecast = ($elapsed >= 6 * 3600 && $monthLen > 0)
            ? $mS['kwh'] / $elapsed * $monthLen
            : null;

        // Grundlast aus dem Verlauf (kleinstes 15-min-Mittel der letzten 24 h)
        $baseLoad = $mS['leak'] ?? self::BaseLoad($history, $now);
        $baseLoadSrc = $mS['leak'] !== null ? 'Stillstand' : '24 h';

        $trockner = [];

        foreach ($this->Dryers() as $dr) {

            $w = $this->ReadWord($dr['status'], $dr['name'] . ' Status');

            if ($w === null) {
                continue;
            }

            // Bit 0 Störung · 1 betriebsbereit · 2 Warnung · 3 Taupunkt hoch · 4 Kältekompressor
            $b = $dr['high'] ? ($w >> 8) & 0xFF : $w & 0xFF;

            $trockner[] = [
                'name' => $dr['name'],
                'fault' => self::Bit($b, 0),
                'ready' => self::Bit($b, 1),
                'warn' => self::Bit($b, 2),
                'dew' => self::Bit($b, 3),
                'run' => self::Bit($b, 4)
            ];
        }


        // ========================================
        // 8. DATENQUALITÄT
        // ========================================

        $flags = [];

        if ($firstRun || $shift['partial']) {
            $flags[] = 'Teilmessung';
        }

        if ($shift['gap']) {
            $flags[] = 'Messlücke';
        }

        if ($shift['reset']) {
            $flags[] = 'Zählerrücksprung / -sprung';
        }

        if ($s['pa'] !== null && (int)round($s['pa']) !== 0) {
            $flags[] = 'PA-Nummer ' . (int)round($s['pa']) . ' statt 0 – falsches Prozessabbild';
        }

        foreach ($live as $l) {
            if ($l['comm']) {
                $flags[] = 'Kommunikationsstörung ' . $l['name'];
            }
        }

        if ($s['status'] !== null && self::Bit($s['status'], 7)) {
            $flags[] = 'SAM meldet Kommunikationsstörung Leittechnik';
        }

        if ($this->stale) {
            $flags[] = 'veraltet: ' . implode(', ', array_slice($this->stale, 0, 4))
                . (count($this->stale) > 4 ? ' …' : '');
        }

        foreach (array_slice(array_unique($this->issues), 0, 4) as $issue) {
            $flags[] = $issue;
        }

        // Abgleich SAM-Leistung ↔ Summe Kompressoren
        $deviation = null;

        if ($s['kW'] !== null && $sumKW !== null && $s['kW'] > 5) {
            $deviation = 100.0 * ($sumKW - $s['kW']) / $s['kW'];

            if (abs($deviation) > 20) {
                $flags[] = 'Σ Kompressoren weicht ' . self::N($deviation, 0) . ' % von SAM-Leistung ab';
            }
        }

        $font = $this->ReadPropertyString('Font');
        $fontDir = IPS_GetKernelDir() . 'webfront' . DIRECTORY_SEPARATOR . 'user'
            . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR;
        $fontFiles = $font === 'lokal' ? self::FontFiles($fontDir) : [];

        if ($font === 'lokal' && !$fontFiles) {
            $flags[] = 'Schrift Poppins fehlt in ' . $fontDir;
        }

        $quality = $flags ? implode(' · ', $flags) : 'OK';


        // ========================================
        // 9. AUSGABEVARIABLEN
        // ========================================

        $this->SetValue('Quality', $quality);
        $this->SetValue('Shift', $shift['name']);

        $this->SetValue('EnergyShift', round($sS['kwh'], 3));
        $this->SetValue('VolumeShift', round($sS['m3'], 2));
        $this->SetValue('SpecificShift', round($sS['spec'] ?? 0.0, 4));
        $this->SetValue('CostShift', round($sS['cost'], 2));
        $this->SetValue('PressureAvgShift', round($sS['pAvg'] ?? 0.0, 3));

        $this->SetValue('EnergyMonth', round($mS['kwh'], 2));
        $this->SetValue('VolumeMonth', round($mS['m3'], 1));
        $this->SetValue('SpecificMonth', round($mS['spec'] ?? 0.0, 4));
        $this->SetValue('CostMonth', round($mS['cost'], 2));
        $this->SetValue('IdleShareMonth', round($mS['idlePct'] ?? 0.0, 2));
        $this->SetValue('ForecastMonth', round($forecast ?? 0.0, 1));
        $this->SetValue('BaseLoad', round($baseLoad ?? 0.0, 3));

        $n = 0;

        foreach ($live as $key => $l) {

            $n++;
            $cs = self::CompStats($shift['c'][$key] ?? null);
            $cm = self::CompStats($month['c'][$key] ?? null);

            $this->SetValue('C' . $n . '_State', $l['state']);
            $this->SetValue('C' . $n . '_Power', round($l['kW'] ?? 0.0, 2));
            $this->SetValue('C' . $n . '_EnergyShift', round($cs['kwh'], 3));
            $this->SetValue('C' . $n . '_EnergyMonth', round($cm['kwh'], 2));
            $this->SetValue('C' . $n . '_LoadShift', round($cs['loadPct'] ?? 0.0, 1));
            $this->SetValue('C' . $n . '_IdleEnergyMonth', round($cm['idlePct'] ?? 0.0, 1));
            $this->SetValue('C' . $n . '_StartsShift', (int)$cs['starts']);
        }


        // ========================================
        // 10. VERLAUF (1 Punkt je Minute, 24 h)
        // ========================================

        $lastTs = $history ? (int)end($history)['ts'] : 0;

        if ($now - $lastTs >= 55) {

            $history[] = [
                'ts' => $now,
                'kW' => $kWNow === null ? null : round($kWNow, 2),
                'flow' => $flowNow === null ? null : round($flowNow, 3),
                'p' => $s['p'] === null ? null : round($s['p'], 3),
                'load' => $nLoad
            ];

            $history = array_values(array_filter(
                $history,
                static function ($h) use ($now) {
                    return isset($h['ts']) && (int)$h['ts'] > $now - 86400;
                }
            ));
        }

        $archive = array_slice($archive, -max(30, $this->ReadPropertyInteger('ArchiveShifts')));
        $months = array_slice($months, -max(12, $this->ReadPropertyInteger('ArchiveMonths')));


        // ========================================
        // 11. HTML
        // ========================================

        $refresh = $forceHtml
            || $firstRun
            || ($now - (int)($state['lastHtmlAt'] ?? 0)) >= max(10, $this->ReadPropertyInteger('HtmlRefresh'))
            || ($state['lastHtmlShift'] ?? '') !== $shift['key'];

        if ($refresh) {

            $html = $this->RenderDashboard([
                'now' => $now,
                'price' => $price,
                'shift' => $state['shift'],
                'month' => $state['month'],
                'sS' => $sS,
                'mS' => $mS,
                'live' => $live,
                'kWNow' => $kWNow,
                'flowNow' => $flowNow,
                'specNow' => $specNow,
                'pNow' => $s['p'],
                'status' => $s['status'],
                'nLoad' => $nLoad,
                'nRun' => $nRun,
                'forecast' => $forecast,
                'baseLoad' => $baseLoad,
                'baseLoadSrc' => $baseLoadSrc,
                'dryers' => $trockner,
                'archive' => $archive,
                'months' => $months,
                'history' => $history,
                'quality' => $quality,
                'energySrc' => $energySrc,
                'volumeSrc' => $volumeSrc,
                'deviation' => $deviation,
                'fontCss' => self::FontCss($font, '/user/fonts/', $fontFiles)
            ]);

            if (GetValue($this->GetIDForIdent('Dashboard')) !== $html) {
                $this->SetValue('Dashboard', $html);
            }

            $state['lastHtmlAt'] = $now;
            $state['lastHtmlShift'] = $shift['key'];
        }

        // ---------- Speichern ----------

        $this->WriteAttributeString('State', json_encode(self::RoundDeep($state), JSON_UNESCAPED_UNICODE));
        $this->WriteAttributeString('Archive', json_encode($archive, JSON_UNESCAPED_UNICODE));
        $this->WriteAttributeString('MonthArchive', json_encode($months, JSON_UNESCAPED_UNICODE));
        $this->WriteAttributeString('History', json_encode($history, JSON_UNESCAPED_UNICODE));

        $this->SendDebug(
            'Update',
            sprintf(
                '%s kW · %s m³/min · Schicht %s kWh · %s kWh/m³ · %s',
                self::O($kWNow, 1),
                self::O($flowNow, 2),
                self::N($sS['kwh'], 1),
                self::O($sS['spec'], 3),
                $quality
            ),
            0
        );
    }


    // ============================================
    // 12. AUSWERTUNG
    // ============================================

    private static function CompStats(?array $c): array
    {
        $e = $c['e'] ?? array_fill(0, 7, 0.0);
        $t = $c['t'] ?? array_fill(0, 7, 0);

        $kwh = (float)array_sum($e);
        $tLast = (float)($t[self::ST_LAST] ?? 0);
        $tLeer = (float)($t[self::ST_LEER] ?? 0);
        $run = $tLast + $tLeer;
        $m3 = (float)($c['m3'] ?? 0);
        $hasFlow = !empty($c['hasFlow']);

        return [
            'kwh' => $kwh,
            'kwhLeer' => (float)($e[self::ST_LEER] ?? 0),
            'hLast' => $tLast / 3600.0,
            'hLeer' => $tLeer / 3600.0,
            'loadPct' => $run > 0 ? 100.0 * $tLast / $run : null,
            'idlePct' => $kwh > 0.01 ? 100.0 * (float)($e[self::ST_LEER] ?? 0) / $kwh : null,
            'm3' => $m3,
            'spec' => ($hasFlow && $m3 > 0.5) ? $kwh / $m3 : null,
            'starts' => (int)($c['starts'] ?? 0),
            'cycles' => (int)($c['cycles'] ?? 0),
            't' => $t
        ];
    }


    private static function StationStats(array $b, float $price): array
    {
        $st = $b['st'] ?? [];
        $kwh = (float)($st['kwh'] ?? 0);
        $m3 = (float)($st['m3'] ?? 0);

        $idle = 0.0;
        $cKwh = 0.0;
        $tLast = 0.0;
        $tRun = 0.0;

        foreach ($b['c'] ?? [] as $c) {
            $cs = self::CompStats($c);
            $idle += $cs['kwhLeer'];
            $cKwh += $cs['kwh'];
            $tLast += $cs['hLast'];
            $tRun += $cs['hLast'] + $cs['hLeer'];
        }

        $leakT = (float)($st['leakT'] ?? 0);

        return [
            'kwh' => $kwh,
            'm3' => $m3,
            'spec' => $m3 > 0.5 ? $kwh / $m3 : null,
            'cost' => $kwh * $price,
            'pAvg' => ($st['pT'] ?? 0) > 0 ? (float)$st['pSum'] / (float)$st['pT'] : null,
            'pMin' => isset($st['pMin']) ? (float)$st['pMin'] : null,
            'pMax' => isset($st['pMax']) ? (float)$st['pMax'] : null,
            'idleKwh' => $idle,
            'cKwh' => $cKwh,
            'idlePct' => $cKwh > 0.01 ? 100.0 * $idle / $cKwh : null,
            'loadPct' => $tRun > 0 ? 100.0 * $tLast / $tRun : null,
            'flowAvg' => ($st['t'] ?? 0) > 0 ? $m3 / ((float)$st['t'] / 60.0) : null,
            'leak' => $leakT >= 900 ? (float)$st['leakM3'] / ($leakT / 60.0) : null
        ];
    }


    /** kleinstes gleitendes 15-min-Mittel der Liefermenge in den letzten 24 h */
    private static function BaseLoad(array $history, int $now): ?float
    {
        $pts = [];

        foreach ($history as $h) {
            if (isset($h['ts'], $h['flow']) && $h['flow'] !== null && (int)$h['ts'] > $now - 86400) {
                $pts[] = [(int)$h['ts'], (float)$h['flow']];
            }
        }

        $n = count($pts);

        if ($n < 15) {
            return null;
        }

        $min = null;

        for ($i = 14; $i < $n; $i++) {

            // nur zusammenhängende Fenster (max. 20 min)
            if ($pts[$i][0] - $pts[$i - 14][0] > 1200) {
                continue;
            }

            $sum = 0.0;

            for ($j = $i - 14; $j <= $i; $j++) {
                $sum += $pts[$j][1];
            }

            $avg = $sum / 15.0;
            $min = $min === null ? $avg : min($min, $avg);
        }

        return $min;
    }


    // ============================================
    // 13. FORMATIERUNG
    // ============================================

    private static function N($number, int $decimals = 0): string
    {
        return number_format((float)$number, $decimals, ',', '.');
    }


    private static function O($number, int $decimals, string $unit = ''): string
    {
        if ($number === null || !is_finite((float)$number)) {
            return '–';
        }

        return self::N($number, $decimals) . ($unit !== '' ? ' ' . $unit : '');
    }


    private static function E($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }


    private static function MonthLabel(int $ts): string
    {
        $names = [
            1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli',
            'August', 'September', 'Oktober', 'November', 'Dezember'
        ];

        return $names[(int)date('n', $ts)] . ' ' . date('Y', $ts);
    }


    /** Farbe für spezifische Energie kWh/m³ (Richtwerte) */
    private static function SpecColor(?float $v): string
    {
        if ($v === null) {
            return '';
        }

        return $v <= 0.11 ? '#16a34a' : ($v <= 0.14 ? '#d97706' : '#dc2626');
    }


    private static function IdleColor(?float $pct): string
    {
        if ($pct === null) {
            return '';
        }

        return $pct <= 10 ? '#16a34a' : ($pct <= 20 ? '#d97706' : '#dc2626');
    }


    private static function Tile(string $label, string $value, string $unit = '', string $sub = '', string $class = '', string $color = ''): string
    {
        return '<div class="kc-tile ' . $class . '">'
            . '<div class="kc-tl">' . self::E($label) . '</div>'
            . '<div class="kc-tv"' . ($color !== '' ? ' style="color:' . $color . '"' : '') . '>' . self::E($value)
                . ($unit !== '' && $value !== '–' ? '<small>' . self::E($unit) . '</small>' : '')
            . '</div>'
            . '<div class="kc-ts">' . self::E($sub) . '</div>'
            . '</div>';
    }


    /** Spaltenbreiten in Einheiten der 1920er-Fläche */
    private static function Cols(array $widths): string
    {
        $out = '';

        foreach ($widths as $w) {
            $out .= '<col style="width:calc(' . $w . ' * var(--u))">';
        }

        return $out;
    }


    private static function Dot(string $class, string $title): string
    {
        return '<span class="kc-dot ' . $class . '" title="' . self::E($title) . '">●</span>';
    }


    // ============================================
    // 14. SCHRIFT
    // ============================================

    private static function FontFiles(string $dir): array
    {
        $cuts = [400 => 'Poppins-Regular', 500 => 'Poppins-Medium', 600 => 'Poppins-SemiBold', 700 => 'Poppins-Bold'];
        $dir = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR;
        $found = [];

        foreach ($cuts as $weight => $base) {
            foreach (['woff2', 'woff', 'ttf'] as $ext) {
                if (is_file($dir . $base . '.' . $ext)) {
                    $found[$weight] = $base . '.' . $ext;
                    break;
                }
            }
        }

        return $found;
    }


    private static function FontCss(string $mode, string $url, array $files): string
    {
        if ($mode === 'google') {
            return '<style>@import url(\'https://fonts.googleapis.com/css2'
                . '?family=Poppins:wght@400;500;600;700&display=swap\');</style>';
        }

        if ($mode !== 'lokal' || !$files) {
            return '';
        }

        $fmt = ['ttf' => 'truetype', 'woff2' => 'woff2', 'woff' => 'woff'];
        $css = '';

        foreach ($files as $weight => $file) {

            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $base = pathinfo($file, PATHINFO_FILENAME);

            $css .= "@font-face{font-family:'Poppins';font-style:normal;"
                . 'font-weight:' . $weight . ';font-display:swap;'
                . "src:local('" . str_replace('-', ' ', $base) . "'),"
                . "local('" . $base . "'),"
                . "url('" . rtrim($url, '/') . '/' . rawurlencode($file) . "')"
                . " format('" . $fmt[$ext] . "');}\n";
        }

        return '<style>' . $css . '</style>';
    }


    // ============================================
    // 15. VERLAUF (SVG)
    // ============================================

    private function Chart(array $history, int $now): string
    {
        $hours = max(1, min(24, $this->ReadPropertyInteger('ChartHours')));
        $from = $now - $hours * 3600;

        $pts = array_values(array_filter(
            $history,
            static function ($h) use ($from) {
                return isset($h['ts']) && (int)$h['ts'] >= $from;
            }
        ));

        $head = '<section class="kc-card kc-chartcard"><div class="kc-h">Verlauf Station <span>';

        if (count($pts) < 2) {
            return $head . 'noch keine Daten</span></div><div class="kc-chart"></div></section>';
        }

        $t0 = (int)$pts[0]['ts'];
        $t1 = (int)end($pts)['ts'];
        $span = max(1, $t1 - $t0);

        $maxKW = 1.0;
        $maxFlow = 0.1;
        $pMin = null;
        $pMax = null;

        foreach ($pts as $h) {
            $maxKW = max($maxKW, (float)($h['kW'] ?? 0));
            $maxFlow = max($maxFlow, (float)($h['flow'] ?? 0));

            if (isset($h['p']) && $h['p'] !== null) {
                $pMin = $pMin === null ? (float)$h['p'] : min($pMin, (float)$h['p']);
                $pMax = $pMax === null ? (float)$h['p'] : max($pMax, (float)$h['p']);
            }
        }

        $step = $maxKW > 200 ? 50 : ($maxKW > 50 ? 20 : ($maxKW > 20 ? 10 : 5));
        $maxKW = ceil($maxKW * 1.05 / $step) * $step;
        $fStep = $maxFlow > 20 ? 5 : ($maxFlow > 5 ? 2 : 1);
        $maxFlow = ceil($maxFlow * 1.05 / $fStep) * $fStep;

        $hasP = $pMin !== null;

        if ($hasP) {
            $pMin = floor(($pMin - 0.1) * 4) / 4;
            $pMax = ceil(($pMax + 0.1) * 4) / 4;
        }

        $line = static function (string $key, float $lo, float $hi) use ($pts, $t0, $span): string {

            $out = [];
            $range = max(0.0001, $hi - $lo);

            foreach ($pts as $h) {

                if (!isset($h[$key]) || $h[$key] === null) {
                    continue;
                }

                $x = 1000.0 * ((int)$h['ts'] - $t0) / $span;
                $y = 300.0 - 300.0 * min(1.0, max(0.0, ((float)$h[$key] - $lo) / $range));
                $out[] = number_format($x, 1, '.', '') . ',' . number_format($y, 1, '.', '');
            }

            return implode(' ', $out);
        };

        $kw = $line('kW', 0.0, $maxKW);
        $flow = $line('flow', 0.0, $maxFlow);
        $p = $hasP ? $line('p', $pMin, $pMax) : '';

        $svg = '<svg viewBox="0 0 1000 300" preserveAspectRatio="none">'
            . '<line x1="0" y1="150" x2="1000" y2="150" stroke="#e2e8f0" stroke-width="1" vector-effect="non-scaling-stroke"/>'
            . '<line x1="0" y1="75" x2="1000" y2="75" stroke="#f1f5f9" stroke-width="1" vector-effect="non-scaling-stroke"/>'
            . '<line x1="0" y1="225" x2="1000" y2="225" stroke="#f1f5f9" stroke-width="1" vector-effect="non-scaling-stroke"/>'
            . '<line x1="0" y1="0.5" x2="1000" y2="0.5" stroke="#e2e8f0" stroke-width="1" vector-effect="non-scaling-stroke"/>'
            . '<line x1="0" y1="299.5" x2="1000" y2="299.5" stroke="#cbd5e1" stroke-width="1" vector-effect="non-scaling-stroke"/>'
            . ($kw !== '' ? '<polygon points="0,300 ' . $kw . ' 1000,300" fill="#2563eb" fill-opacity="0.07"/>'
                . '<polyline points="' . $kw . '" fill="none" stroke="#2563eb" stroke-width="2" vector-effect="non-scaling-stroke" stroke-linejoin="round"/>' : '')
            . ($flow !== '' ? '<polyline points="' . $flow . '" fill="none" stroke="#0d9488" stroke-width="2" vector-effect="non-scaling-stroke" stroke-linejoin="round"/>' : '')
            . ($p !== '' ? '<polyline points="' . $p . '" fill="none" stroke="#d97706" stroke-width="1.5" stroke-dasharray="4 3" vector-effect="non-scaling-stroke" stroke-linejoin="round"/>' : '')
            . '</svg>';

        $mins = (int)round($span / 60);

        return $head . 'letzte ' . ($mins >= 90 ? self::N($mins / 60, 1) . ' h' : $mins . ' min') . '</span></div>'
            . '<div class="kc-chart">' . $svg . '</div>'
            . '<div class="kc-axis"><span>' . date('H:i', $t0) . '</span><span>'
                . date('H:i', $t0 + (int)($span / 2)) . '</span><span>' . date('H:i', $t1) . '</span></div>'
            . '<div class="kc-legend">'
                . ($kw !== '' ? '<span><i style="background:#2563eb"></i>Leistung 0–' . self::N($maxKW) . ' kW</span>' : '')
                . ($flow !== '' ? '<span><i style="background:#0d9488"></i>Liefermenge 0–' . self::N($maxFlow) . ' m³/min</span>' : '')
                . ($p !== '' ? '<span><i style="background:#d97706"></i>Druck ' . self::N($pMin, 2) . '–' . self::N($pMax, 2) . ' bar</span>' : '')
            . '</div></section>';
    }


    // ============================================
    // 16. DASHBOARD (FULLHD 1920×1080, Hochformat-Fallback)
    // ============================================

    private function RenderDashboard(array $d): string
    {
        $now = $d['now'];
        $shift = $d['shift'];
        $month = $d['month'];
        $sS = $d['sS'];
        $mS = $d['mS'];
        $live = $d['live'];
        $price = $d['price'];
        $nC = max(1, count($live));

        $cols = $nC <= 8 ? $nC : (int)ceil($nC / 2);
        $dense = $nC > 8 ? ' dense' : '';

        // Tabellenzeilen an die verfügbare Höhe anpassen
        $rowC = min(38.0, 300.0 / ($nC + 3));
        $days = max(1, min(10, $this->ReadPropertyInteger('Days')));
        $rowD = min(38.0, 300.0 / ($days + 3));
        $mRows = max(3, min(24, $this->ReadPropertyInteger('MonthRows')));
        $rowM = min(30.0, 320.0 / ($mRows + 1));

        $h0 = $this->ShiftStartHour();
        $times = [
            'Früh' => sprintf('%02d–%02d', $h0, $h0 + 8),
            'Spät' => sprintf('%02d–%02d', $h0 + 8, $h0 + 16),
            'Nacht' => sprintf('%02d–%02d', ($h0 + 16) % 24, $h0)
        ];

        $css = <<<'CSS'
<style>
html, body { margin: 0; padding: 0; width: 100%; height: 100%; overflow: hidden; background: rgb(240,240,240); }

.kc-wrap {
    container-type: size;
    container-name: kcwrap;
    width: 100%;
    height: 100vh;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgb(240,240,240);
}

/* --u = ein Pixel der 1920×1080-Fläche, skaliert ohne Skript */
.kc {
    --u: min(calc(100cqw / 1920), calc(100cqh / 1080));
    font-family: 'Poppins', Arial, sans-serif;
    color: #54575A;
    background: rgb(240,240,240);
    width: calc(1920 * var(--u));
    height: calc(1080 * var(--u));
    flex: none;
    padding: calc(14 * var(--u)) calc(18 * var(--u)) calc(8 * var(--u));
    box-sizing: border-box;
    display: grid;
    grid-template-rows: auto minmax(0, 1fr) auto calc(372 * var(--u)) auto;
    gap: calc(12 * var(--u));
    overflow: hidden;
    font-size: calc(13 * var(--u));
    line-height: 1.35;
}
.kc * { box-sizing: border-box; font-family: inherit; }

/* ---------- Kopf ---------- */
.kc-head { display: flex; align-items: center; gap: calc(16 * var(--u)); min-width: 0; }
.kc-title { font-size: calc(24 * var(--u)); font-weight: 700; white-space: nowrap; }
.kc-shiftinfo { font-size: calc(14 * var(--u)); white-space: nowrap; }
.kc-right { margin-left: auto; display: flex; align-items: center; gap: calc(8 * var(--u)); min-width: 0; }
.kc-stand { font-size: calc(12 * var(--u)); margin-right: calc(6 * var(--u)); white-space: nowrap; }

.kc-pill {
    display: inline-flex; align-items: center;
    border-radius: calc(999 * var(--u));
    padding: calc(6 * var(--u)) calc(12 * var(--u));
    font-weight: 600; font-size: calc(12 * var(--u));
    white-space: nowrap; max-width: calc(560 * var(--u));
    overflow: hidden; text-overflow: ellipsis;
}
.kc-pill.sm { padding: calc(3 * var(--u)) calc(9 * var(--u)); font-size: calc(11 * var(--u)); }
.kc-pill.good  { background: #dcfce7; color: #166534; }
.kc-pill.off,
.kc-pill.muted { background: #e2e8f0; color: #54575A; }
.kc-pill.warn  { background: #fef3c7; color: #92400e; }
.kc-pill.blue  { background: #dbeafe; color: #1d4ed8; }
.kc-pill.bad   { background: #fee2e2; color: #b91c1c; }

/* ---------- Karten ---------- */
.kc-top {
    display: grid;
    grid-template-columns: minmax(0, 0.95fr) minmax(0, 1.05fr) minmax(0, 1.05fr) minmax(0, 1.35fr);
    gap: calc(12 * var(--u));
    min-height: 0;
}
.kc-card {
    background: #fff;
    border: 1px solid #e1e8f0;
    border-radius: calc(14 * var(--u));
    padding: calc(14 * var(--u)) calc(16 * var(--u));
    box-shadow: 0 calc(2 * var(--u)) calc(8 * var(--u)) rgba(15,23,42,.035);
    min-height: 0; min-width: 0;
    display: flex; flex-direction: column;
}
.kc-h {
    font-size: calc(13 * var(--u)); font-weight: 700;
    margin-bottom: calc(10 * var(--u));
    display: flex; justify-content: space-between; gap: calc(8 * var(--u));
    white-space: nowrap;
}
.kc-h span { font-weight: 400; overflow: hidden; text-overflow: ellipsis; }
.kc-label { font-size: calc(12 * var(--u)); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

/* Station */
.kc-big { font-size: calc(54 * var(--u)); font-weight: 700; line-height: 1.05; font-variant-numeric: tabular-nums; white-space: nowrap; }
.kc-big small { font-size: calc(22 * var(--u)); font-weight: 600; margin-left: calc(6 * var(--u)); }
.kc-bigsub { font-size: calc(12 * var(--u)); margin-top: calc(4 * var(--u)); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.kc-pair {
    display: grid; grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: calc(8 * var(--u)) calc(12 * var(--u));
    margin-top: auto;
}
.kc-pair > div { border-top: 1px solid #e2e8f0; padding-top: calc(6 * var(--u)); min-width: 0; }
.kc-num { font-size: calc(21 * var(--u)); font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.kc-num small { font-size: calc(12 * var(--u)); font-weight: 600; margin-left: calc(4 * var(--u)); }
.kc-statecount { display: flex; flex-wrap: wrap; gap: calc(6 * var(--u)) calc(16 * var(--u)); margin-top: calc(14 * var(--u)); font-size: calc(13 * var(--u)); }
.kc-statecount b { font-size: calc(17 * var(--u)); margin-right: calc(2 * var(--u)); }
.kc-dryers { display: flex; flex-wrap: wrap; gap: calc(6 * var(--u)); margin-top: calc(8 * var(--u)); }

/* Kacheln */
.kc-tiles {
    flex: 1; display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    grid-auto-rows: minmax(0, 1fr);
    gap: calc(10 * var(--u)); min-height: 0;
}
.kc-tile {
    background: #f8fafc; border-radius: calc(10 * var(--u));
    padding: calc(8 * var(--u)) calc(12 * var(--u));
    min-width: 0; min-height: 0;
    display: flex; flex-direction: column; justify-content: center; overflow: hidden;
}
.kc-tile.key { background: #eef4fb; }
.kc-tl { font-size: calc(12 * var(--u)); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.kc-tv {
    font-size: calc(26 * var(--u)); font-weight: 700; font-variant-numeric: tabular-nums;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis; line-height: 1.25;
}
.kc-tv small { font-size: calc(13 * var(--u)); font-weight: 600; margin-left: calc(5 * var(--u)); }
.kc-tile.key .kc-tv { font-size: calc(30 * var(--u)); }
.kc-ts { font-size: calc(11.5 * var(--u)); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

/* Verlauf */
.kc-chart { flex: 1; min-height: calc(80 * var(--u)); position: relative; }
.kc-chart svg { position: absolute; inset: 0; width: 100%; height: 100%; }
.kc-legend { display: flex; flex-wrap: wrap; gap: calc(4 * var(--u)) calc(12 * var(--u)); font-size: calc(11.5 * var(--u)); margin-top: calc(6 * var(--u)); white-space: nowrap; }
.kc-legend i { display: inline-block; width: calc(14 * var(--u)); height: calc(3 * var(--u)); border-radius: calc(2 * var(--u)); vertical-align: middle; margin-right: calc(5 * var(--u)); }
.kc-axis { display: flex; justify-content: space-between; font-size: calc(11 * var(--u)); margin-top: calc(2 * var(--u)); }

/* ---------- Kompressoren live ---------- */
.kc-comps {
    display: grid;
    grid-template-columns: repeat(var(--cols), minmax(0, 1fr));
    gap: calc(10 * var(--u));
}
.kc-comp {
    background: #f8fafc;
    border-radius: calc(10 * var(--u));
    border-top: calc(4 * var(--u)) solid var(--sc);
    padding: calc(9 * var(--u)) calc(12 * var(--u)) calc(10 * var(--u));
    display: flex; flex-direction: column; gap: calc(4 * var(--u));
    min-width: 0; overflow: hidden;
}
.kc-comp-head { display: flex; align-items: center; justify-content: space-between; gap: calc(8 * var(--u)); min-width: 0; }
.kc-comp-name { font-weight: 700; font-size: calc(15 * var(--u)); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.kc-comp-kw { font-size: calc(30 * var(--u)); font-weight: 700; font-variant-numeric: tabular-nums; line-height: 1.15; white-space: nowrap; }
.kc-comp-kw small { font-size: calc(13 * var(--u)); font-weight: 600; margin-left: calc(5 * var(--u)); }
.kc-comp-kw span { font-size: calc(12 * var(--u)); font-weight: 400; margin-left: calc(8 * var(--u)); }
.kc-comp-sub { font-size: calc(11.5 * var(--u)); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.kc-sbar { display: flex; height: calc(8 * var(--u)); border-radius: calc(999 * var(--u)); overflow: hidden; background: #e2e8f0; margin: calc(2 * var(--u)) 0; }
.kc-sbar i { display: block; height: 100%; }
.kc-badges { display: flex; gap: calc(5 * var(--u)); flex-wrap: nowrap; overflow: hidden; }
.kc-badge { border-radius: calc(999 * var(--u)); padding: calc(1 * var(--u)) calc(7 * var(--u)); font-size: calc(10.5 * var(--u)); font-weight: 600; white-space: nowrap; }
.kc-badge.warn { background: #fef3c7; color: #92400e; }
.kc-badge.bad { background: #fee2e2; color: #b91c1c; }
.kc-badge.blue { background: #dbeafe; color: #1d4ed8; }

.kc.dense .kc-comp { padding: calc(6 * var(--u)) calc(10 * var(--u)); gap: calc(2 * var(--u)); }
.kc.dense .kc-comp-kw { font-size: calc(22 * var(--u)); }
.kc.dense .kc-comp-name { font-size: calc(13 * var(--u)); }
.kc.dense .kc-comp-sub.second { display: none; }
.kc.dense .kc-big { font-size: calc(40 * var(--u)); }
.kc.dense .kc-big small { font-size: calc(18 * var(--u)); }
.kc.dense .kc-statecount { margin-top: calc(6 * var(--u)); }
.kc.dense .kc-statecount b { font-size: calc(15 * var(--u)); }
.kc.dense .kc-dryers { margin-top: calc(4 * var(--u)); }
.kc.dense .kc-pair { gap: calc(4 * var(--u)) calc(12 * var(--u)); }
.kc.dense .kc-pair > div { padding-top: calc(3 * var(--u)); }
.kc.dense .kc-num { font-size: calc(18 * var(--u)); }
.kc.dense .kc-h { margin-bottom: calc(6 * var(--u)); }
.kc.dense .kc-card { padding: calc(10 * var(--u)) calc(14 * var(--u)); }
.kc.dense .kc-tiles { gap: calc(6 * var(--u)); }
.kc.dense .kc-tile { padding: calc(4 * var(--u)) calc(10 * var(--u)); }
.kc.dense .kc-tv { font-size: calc(22 * var(--u)); line-height: 1.15; }
.kc.dense .kc-tile.key .kc-tv { font-size: calc(24 * var(--u)); }

/* ---------- Tabellen ---------- */
.kc-bottom {
    display: grid;
    grid-template-columns: minmax(0, 1.32fr) minmax(0, 1.12fr) minmax(0, 0.82fr);
    gap: calc(12 * var(--u));
    min-height: 0;
}
.kc-tablecard { overflow: hidden; }
.kc-tablewrap { min-height: 0; overflow: hidden; flex: 1; }
.kc-table {
    width: 100%; border-collapse: collapse;
    font-size: calc(var(--fs) * var(--u));
    font-variant-numeric: tabular-nums; table-layout: fixed;
}
.kc-table th {
    text-align: right; font-weight: 600; background: #e8eef5;
    padding: calc(5 * var(--u)) calc(5 * var(--u));
    white-space: nowrap; font-size: calc(11.5 * var(--u));
    overflow: hidden; text-overflow: ellipsis;
}
.kc-table thead tr.grp th { background: #dde6f0; font-size: calc(12 * var(--u)); text-align: center; }
.kc-table td {
    text-align: right; padding: 0 calc(5 * var(--u));
    height: calc(var(--rh) * var(--u));
    border-top: 1px solid #edf1f5;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.kc-table th.l, .kc-table td.l { text-align: left; }
.kc-table th.c, .kc-table td.c { text-align: center; }
.kc-table .g { border-left: calc(2 * var(--u)) solid #ffffff; }
.kc-table td.g { border-left: calc(2 * var(--u)) solid #e8eef5; }
.kc-table tr.cur td { background: #f1f6fc; }
.kc-table td.now { background: #e3eefb; font-weight: 600; }
.kc-table td.em { font-weight: 700; }
.kc-table td.na { color: #b6bcc3; }
.kc-table tr.sum td { border-top: 2px solid #cbd5e1; font-weight: 600; background: #f8fafc; }
.kc-sw { display: inline-block; width: calc(9 * var(--u)); height: calc(9 * var(--u)); border-radius: 50%; margin-right: calc(6 * var(--u)); vertical-align: middle; }

.kc-dot { font-size: calc(13 * var(--u)); }
.kc-dot.good { color: #16a34a; }
.kc-dot.warn { color: #d97706; }
.kc-dot.blue { color: #2563eb; }

.kc-foot { font-size: calc(11 * var(--u)); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

/* ==========================================================
   HOCHFORMAT (schmale Kachel, Smartphone, Tablet hochkant)
   ========================================================== */
@container kcwrap (orientation: portrait) and (max-width: 1199px) {

    .kc {
        --u: 1px;
        display: block; width: 100%; height: 100%;
        padding: 10px; overflow-x: hidden; overflow-y: auto;
        -webkit-overflow-scrolling: touch; font-size: 13px;
    }
    .kc > * + * { margin-top: 10px; }

    .kc-head { flex-wrap: wrap; gap: 6px 10px; }
    .kc-title { font-size: 20px; width: 100%; }
    .kc-shiftinfo { font-size: 13px; width: 100%; white-space: normal; }
    .kc-right { margin-left: 0; width: 100%; flex-wrap: wrap; gap: 6px; }
    .kc-stand { width: 100%; margin: 0; }
    .kc-pill { max-width: 100%; white-space: normal; text-align: left; }

    .kc-top, .kc-bottom { display: grid; grid-template-columns: minmax(0, 1fr); gap: 10px; }
    .kc-card, .kc-chartcard, .kc-tablecard { flex: none; height: auto; min-height: auto; overflow: visible; }
    .kc-card { padding: 12px 14px; }
    .kc-h { white-space: normal; flex-wrap: wrap; }
    .kc-h span { white-space: normal; }

    .kc-big { font-size: 42px; }
    .kc-pair { margin-top: 10px; }
    .kc-num { font-size: 19px; }

    .kc-tiles { flex: none; grid-auto-rows: auto; }
    .kc-tile { min-height: 78px; }
    .kc-tv { font-size: 22px; }
    .kc-tile.key .kc-tv { font-size: 24px; }

    .kc-chart { flex: none; height: 180px; }

    .kc-comps { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .kc.dense .kc-comp-sub.second { display: block; }
    .kc.dense .kc-big { font-size: 42px; }
    .kc.dense .kc-tv { font-size: 22px; }
    .kc.dense .kc-card { padding: 12px 14px; }
    .kc-comp-kw, .kc.dense .kc-comp-kw { font-size: 24px; }

    .kc-table { --fs: 13 !important; }
    .kc-table td { height: 34px; }
    .kc-tablewrap { overflow-x: auto; overflow-y: visible; -webkit-overflow-scrolling: touch; }
    .kc-table { min-width: 640px; }
    .kc-table th.l, .kc-table td.l { position: sticky; left: 0; z-index: 1; box-shadow: 1px 0 0 #e2e8f0; }
    .kc-table td.l { background: #ffffff; }
    .kc-table tr.cur td.l { background: #f1f6fc; }
    .kc-table tr.sum td.l { background: #f8fafc; }
    .kc-table th.l { background: #dde6f0; }

    .kc-foot { white-space: normal; }
}

@container kcwrap (orientation: portrait) and (min-width: 700px) and (max-width: 1199px) {
    .kc-top { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .kc-comps { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
</style>
CSS;

        // ========== Kopf ==========

        $qualityOK = $d['quality'] === 'OK';
        $pills = '';

        if ($d['status'] !== null) {

            $w = (int)$d['status'];

            if (self::Bit($w, 11)) {
                $pills .= '<span class="kc-pill good">Automatik</span>';
            } elseif (self::Bit($w, 10)) {
                $pills .= '<span class="kc-pill warn">Handbetrieb</span>';
            } elseif (self::Bit($w, 9)) {
                $pills .= '<span class="kc-pill muted">Station AUS</span>';
            }

            if (self::Bit($w, 13)) {
                $pills .= '<span class="kc-pill blue">Fernbetrieb</span>';
            }

            if (self::Bit($w, 12)) {
                $pills .= '<span class="kc-pill blue">Zeitsteuerung</span>';
            }

            if (self::Bit($w, 5)) {
                $pills .= '<span class="kc-pill bad">Sammelstörung</span>';
            }

            if (self::Bit($w, 6)) {
                $pills .= '<span class="kc-pill warn">Sammelwartung</span>';
            }
        }

        $html = $d['fontCss'] . $css
            . '<div class="kc-wrap"><div class="kc' . $dense . '">'
            . '<header class="kc-head">'
            . '<div class="kc-title">' . self::E($this->ReadPropertyString('Title')) . '</div>'
            . '<div class="kc-shiftinfo">'
                . self::E($shift['name']) . 'schicht · '
                . date('d.m.Y', (int)$shift['start']) . ' · '
                . date('H:i', (int)$shift['start']) . '–' . date('H:i', (int)$shift['end']) . ' Uhr · Restzeit '
                . self::N(max(0, ((int)$shift['end'] - $now) / 60)) . ' min'
            . '</div>'
            . '<div class="kc-right">'
                . '<span class="kc-stand">Stand ' . date('d.m.Y H:i', $now) . '</span>'
                . '<span class="kc-pill ' . ($qualityOK ? 'good' : 'warn') . '" title="' . self::E($d['quality']) . '">Daten: '
                    . self::E($qualityOK ? 'OK' : $d['quality']) . '</span>'
                . $pills
            . '</div>'
            . '</header>';

        // ========== Obere Reihe ==========

        $html .= '<div class="kc-top">';

        // --- A: Station live ---

        $pRange = $sS['pMin'] !== null
            ? 'Schicht Ø ' . self::O($sS['pAvg'], 2) . ' · min ' . self::O($sS['pMin'], 2) . ' · max ' . self::O($sS['pMax'], 2) . ' bar'
            : 'kein Druckwert konfiguriert';

        $dryers = '';

        foreach ($d['dryers'] as $dr) {

            if ($dr['fault']) {
                $cls = 'bad';
                $txt = 'Störung';
            } elseif ($dr['dew']) {
                $cls = 'bad';
                $txt = 'Taupunkt hoch';
            } elseif ($dr['warn']) {
                $cls = 'warn';
                $txt = 'Warnung';
            } elseif ($dr['ready']) {
                $cls = 'good';
                $txt = $dr['run'] ? 'läuft' : 'bereit';
            } else {
                $cls = 'muted';
                $txt = 'nicht bereit';
            }

            $dryers .= '<span class="kc-pill sm ' . $cls . '">' . self::E($dr['name'] . ': ' . $txt) . '</span>';
        }

        $counts = array_fill(0, 7, 0);

        foreach ($live as $l) {
            $counts[$l['state']]++;
        }

        $stateCount = '';

        foreach ([self::ST_LAST, self::ST_LEER, self::ST_BEREIT, self::ST_AUS, self::ST_STOER, self::ST_KOMM, self::ST_UNBEK] as $i) {
            if ($counts[$i] > 0) {
                $stateCount .= '<div><i class="kc-sw" style="background:' . self::STATES[$i][2] . '"></i>'
                    . '<b>' . $counts[$i] . '</b> ' . self::E(self::STATES[$i][0]) . '</div>';
            }
        }

        $html .= '<section class="kc-card">'
            . '<div class="kc-h">Station · live <span>' . $d['nLoad'] . ' von ' . count($live) . ' in Last</span></div>'
            . '<div class="kc-label">Netzdruck</div>'
            . '<div class="kc-big">' . self::O($d['pNow'], 2) . ($d['pNow'] !== null ? '<small>bar</small>' : '') . '</div>'
            . '<div class="kc-bigsub">' . self::E($pRange) . '</div>'
            . '<div class="kc-statecount">' . $stateCount . '</div>'
            . ($dryers !== '' ? '<div class="kc-dryers">' . $dryers . '</div>' : '')
            . '<div class="kc-pair">'
                . '<div><div class="kc-label">Liefermenge</div><div class="kc-num">' . self::O($d['flowNow'], 2)
                    . ($d['flowNow'] !== null ? '<small>m³/min</small>' : '') . '</div></div>'
                . '<div><div class="kc-label">Leistung</div><div class="kc-num">' . self::O($d['kWNow'], 1)
                    . ($d['kWNow'] !== null ? '<small>kW</small>' : '') . '</div></div>'
                . '<div><div class="kc-label">Spez. Leistung</div><div class="kc-num">' . self::O($d['specNow'], 2)
                    . ($d['specNow'] !== null ? '<small>kW/(m³/min)</small>' : '') . '</div></div>'
                . '<div><div class="kc-label">≙ spez. Energie</div><div class="kc-num" style="color:'
                    . self::SpecColor($d['specNow'] !== null ? $d['specNow'] / 60.0 : null) . '">'
                    . self::O($d['specNow'] !== null ? $d['specNow'] / 60.0 : null, 3)
                    . ($d['specNow'] !== null ? '<small>kWh/m³</small>' : '') . '</div></div>'
            . '</div>'
            . '</section>';

        // --- B: Aktuelle Schicht ---

        $html .= '<section class="kc-card">'
            . '<div class="kc-h">Aktuelle Schicht <span>' . self::E($shift['name']) . ' · ' . $times[$shift['name']] . ' Uhr</span></div>'
            . '<div class="kc-tiles">'
            . self::Tile('Energie Station', self::O($sS['kwh'], 1), 'kWh', $d['energySrc'], 'key')
            . self::Tile('Spez. Energie', self::O($sS['spec'], 3), 'kWh/m³', 'Liefermenge ' . self::O($sS['m3'], 0, 'm³'), 'key', self::SpecColor($sS['spec']))
            . self::Tile('Kosten', self::O($sS['cost'], 2), '€', self::N($price, 4) . ' €/kWh')
            . self::Tile('Leerlaufenergie', self::O($sS['idlePct'], 1), '%', self::O($sS['idleKwh'], 1, 'kWh') . ' ohne Druckluft', '', self::IdleColor($sS['idlePct']))
            . self::Tile('Lastanteil', self::O($sS['loadPct'], 0), '%', 'Last ÷ (Last + Leerlauf)')
            . self::Tile('Ø Liefermenge', self::O($sS['flowAvg'], 2), 'm³/min', 'Netzdruck Ø ' . self::O($sS['pAvg'], 2, 'bar'))
            . '</div></section>';

        // --- C: Laufender Monat ---

        $baseTxt = $d['baseLoad'] !== null && $mS['flowAvg'] !== null && $mS['flowAvg'] > 0
            ? self::N(100.0 * $d['baseLoad'] / $mS['flowAvg'], 0) . ' % der Ø-Liefermenge'
            : 'noch zu wenig Daten';

        $html .= '<section class="kc-card">'
            . '<div class="kc-h">' . self::E(self::MonthLabel((int)$month['start']))
                . ' <span>Prognose ' . self::O($d['forecast'], 0, 'kWh') . '</span></div>'
            . '<div class="kc-tiles">'
            . self::Tile('Energie Station', self::O($mS['kwh'], 0), 'kWh', 'Prognose ' . self::O($d['forecast'] !== null ? $d['forecast'] * $price : null, 0, '€'), 'key')
            . self::Tile('Spez. Energie', self::O($mS['spec'], 3), 'kWh/m³', 'Liefermenge ' . self::O($mS['m3'], 0, 'm³'), 'key', self::SpecColor($mS['spec']))
            . self::Tile('Kosten', self::O($mS['cost'], 0), '€', 'bisher im Monat')
            . self::Tile('Leerlaufenergie', self::O($mS['idlePct'], 1), '%', self::O($mS['idleKwh'], 0, 'kWh') . ' · ' . self::O($mS['idleKwh'] * $price, 0, '€'), '', self::IdleColor($mS['idlePct']))
            . self::Tile('Lastanteil', self::O($mS['loadPct'], 0), '%', 'Last ÷ (Last + Leerlauf)')
            . self::Tile(
                $d['baseLoadSrc'] === 'Stillstand' ? 'Leckage bei Stillstand' : 'Grundlast (min. 15 min, 24 h)',
                self::O($d['baseLoad'], 2),
                'm³/min',
                $baseTxt
            )
            . '</div></section>';

        // --- D: Verlauf ---

        $html .= $this->Chart($d['history'], $now);

        $html .= '</div>'; // kc-top

        // ========== Kompressoren live ==========

        $tiles = '';
        $order = [self::ST_LAST, self::ST_LEER, self::ST_BEREIT, self::ST_AUS, self::ST_STOER, self::ST_KOMM];

        foreach ($live as $key => $l) {

            $cs = self::CompStats($shift['c'][$key] ?? null);
            $info = self::STATES[$l['state']];

            $tSum = 0;
            foreach ($order as $i) {
                $tSum += (int)($cs['t'][$i] ?? 0);
            }

            $bar = '';

            if ($tSum > 0) {
                foreach ($order as $i) {
                    $w = 100.0 * (int)($cs['t'][$i] ?? 0) / $tSum;
                    if ($w > 0.2) {
                        $bar .= '<i style="width:' . number_format($w, 2, '.', '') . '%;background:'
                            . self::STATES[$i][2] . '" title="' . self::E(self::STATES[$i][0] . ' ' . self::N($w, 0) . ' %') . '"></i>';
                    }
                }
            }

            $tech = array_filter([
                $l['vet'] !== null ? 'VET ' . self::N($l['vet'], 1) . ' °C' : null,
                $l['rpm'] !== null ? self::N($l['rpm']) . ' rpm' : null,
                $l['flow'] !== null ? self::N($l['flow'], 2) . ' m³/min' : null
            ]);

            $badges = ($l['maint'] ? '<span class="kc-badge warn">Wartung</span>' : '')
                . ($l['warn'] ? '<span class="kc-badge warn">Warnung</span>' : '')
                . ($l['state'] === self::ST_STOER ? '<span class="kc-badge bad">Störung</span>' : '');

            $ratedTxt = ($l['kW'] !== null && $l['rated'] > 0)
                ? '<span>' . self::N(100.0 * $l['kW'] / $l['rated'], 0) . ' % Nenn</span>'
                : '';

            $tiles .= '<div class="kc-comp" style="--sc:' . $info[2] . '">'
                . '<div class="kc-comp-head"><div class="kc-comp-name">' . self::E($l['name']) . '</div>'
                    . '<span class="kc-pill sm ' . $info[1] . '">' . self::E($info[0]) . '</span></div>'
                . '<div class="kc-comp-kw">' . self::O($l['kW'], 1)
                    . ($l['kW'] !== null ? '<small>kW</small>' : '') . $ratedTxt . '</div>'
                . '<div class="kc-sbar">' . $bar . '</div>'
                . '<div class="kc-comp-sub">Schicht ' . self::O($cs['kwh'], 1, 'kWh') . ' · Last '
                    . self::O($cs['loadPct'], 0, '%') . ' · ' . $cs['starts'] . ' Starts</div>'
                . '<div class="kc-comp-sub second">' . self::E($tech ? implode(' · ', $tech) : ' ') . '</div>'
                . ($badges !== '' ? '<div class="kc-badges">' . $badges . '</div>' : '')
                . '</div>';
        }

        $legend = '';
        foreach ([self::ST_LAST, self::ST_LEER, self::ST_BEREIT, self::ST_AUS, self::ST_STOER] as $i) {
            $legend .= '<i class="kc-sw" style="background:' . self::STATES[$i][2] . '"></i>' . self::STATES[$i][0] . ' &nbsp;';
        }

        $html .= '<section class="kc-card">'
            . '<div class="kc-h">Kompressoren · live <span>Balken = Zeitanteile der Schicht: ' . $legend . '</span></div>'
            . '<div class="kc-comps" style="--cols:' . max(1, $cols) . '">'
            . ($tiles !== '' ? $tiles : '<div>Keine Kompressoren konfiguriert</div>')
            . '</div></section>';

        // ========== Untere Reihe ==========

        $html .= '<div class="kc-bottom">';

        // --- Kompressoren: Schicht und Monat ---

        $fsC = number_format(min(13.0, max(10.0, $rowC * 0.42)), 1, '.', '');

        $html .= '<section class="kc-card kc-tablecard">'
            . '<div class="kc-h">Kompressoren · Strom einzeln <span>Leer-E = Energie im Leerlauf · spez. = kWh/m³</span></div>'
            . '<div class="kc-tablewrap"><table class="kc-table" style="--rh:' . number_format($rowC, 1, '.', '') . ';--fs:' . $fsC . '">'
            . '<colgroup><col>'
                . self::Cols([54, 46, 46, 44, 50, 50, 52, 62, 52, 50, 54])
            . '</colgroup>'
            . '<thead><tr class="grp"><th class="l" rowspan="2" style="text-align:left">Kompressor</th>'
            . '<th class="g" colspan="7">Aktuelle Schicht</th><th class="g" colspan="4">' . self::E(self::MonthLabel((int)$month['start'])) . '</th></tr>'
            . '<tr><th class="g">kWh</th><th>Last h</th><th>Leer h</th><th>Last</th><th>Leer-E</th><th>Starts</th><th>spez.</th>'
            . '<th class="g">kWh</th><th>Anteil</th><th>Leer-E</th><th>€</th></tr></thead><tbody>';

        $tot = ['s' => 0.0, 'm' => 0.0, 'hl' => 0.0, 'hi' => 0.0, 'st' => 0, 'ie' => 0.0, 'mie' => 0.0, 'mS' => 0.0, 'm3' => 0.0, 'kwhF' => 0.0];

        foreach ($live as $key => $l) {

            $cs = self::CompStats($shift['c'][$key] ?? null);
            $cm = self::CompStats($month['c'][$key] ?? null);
            $share = $mS['cKwh'] > 0 ? 100.0 * $cm['kwh'] / $mS['cKwh'] : null;

            $tot['s'] += $cs['kwh'];
            $tot['m'] += $cm['kwh'];
            $tot['hl'] += $cs['hLast'];
            $tot['hi'] += $cs['hLeer'];
            $tot['st'] += $cs['starts'];
            $tot['ie'] += $cs['kwhLeer'];
            $tot['mie'] += $cm['kwhLeer'];

            if ($cs['spec'] !== null) {
                $tot['m3'] += $cs['m3'];
                $tot['kwhF'] += $cs['kwh'];
            }

            $na = $l['hasEnergy'] ? '' : ' na';

            $html .= '<tr>'
                . '<td class="l"><i class="kc-sw" style="background:' . self::STATES[$l['state']][2] . '"></i><strong>' . self::E($l['name']) . '</strong></td>'
                . '<td class="g em' . $na . '">' . self::O($l['hasEnergy'] ? $cs['kwh'] : null, 1) . '</td>'
                . '<td>' . self::N($cs['hLast'], 1) . '</td>'
                . '<td>' . self::N($cs['hLeer'], 1) . '</td>'
                . '<td>' . self::O($cs['loadPct'], 0, '%') . '</td>'
                . '<td style="color:' . self::IdleColor($cs['idlePct']) . '">' . self::O($cs['idlePct'], 0, '%') . '</td>'
                . '<td>' . $cs['starts'] . '</td>'
                . '<td style="color:' . self::SpecColor($cs['spec']) . '">' . self::O($cs['spec'], 3) . '</td>'
                . '<td class="g em' . $na . '">' . self::O($l['hasEnergy'] ? $cm['kwh'] : null, 0) . '</td>'
                . '<td>' . self::O($share, 0, '%') . '</td>'
                . '<td style="color:' . self::IdleColor($cm['idlePct']) . '">' . self::O($cm['idlePct'], 0, '%') . '</td>'
                . '<td>' . self::O($l['hasEnergy'] ? $cm['kwh'] * $price : null, 0) . '</td>'
                . '</tr>';
        }

        $idleS = $tot['s'] > 0.01 ? 100.0 * $tot['ie'] / $tot['s'] : null;
        $idleM = $tot['m'] > 0.01 ? 100.0 * $tot['mie'] / $tot['m'] : null;
        $loadS = ($tot['hl'] + $tot['hi']) > 0 ? 100.0 * $tot['hl'] / ($tot['hl'] + $tot['hi']) : null;

        $html .= '<tr class="sum"><td class="l">Σ Gesamt</td>'
            . '<td class="g">' . self::N($tot['s'], 1) . '</td>'
            . '<td>' . self::N($tot['hl'], 1) . '</td>'
            . '<td>' . self::N($tot['hi'], 1) . '</td>'
            . '<td>' . self::O($loadS, 0, '%') . '</td>'
            . '<td>' . self::O($idleS, 0, '%') . '</td>'
            . '<td>' . $tot['st'] . '</td>'
            . '<td>' . self::O($tot['m3'] > 0.5 ? $tot['kwhF'] / $tot['m3'] : null, 3) . '</td>'
            . '<td class="g">' . self::N($tot['m'], 0) . '</td>'
            . '<td>' . ($tot['m'] > 0 ? '100 %' : '–') . '</td>'
            . '<td>' . self::O($idleM, 0, '%') . '</td>'
            . '<td>' . self::N($tot['m'] * $price, 0) . '</td>'
            . '</tr></tbody></table></div></section>';

        // --- Letzte Tage je Schicht (Station) ---

        $byDay = [];
        $all = $d['archive'];
        $cur = $shift;
        $cur['current'] = true;
        $all[] = $cur;

        foreach ($all as $sh) {
            if (isset($sh['start'], $sh['name'])) {
                $byDay[date('Y-m-d', (int)$sh['start'])][$sh['name']] = $sh;
            }
        }

        $names = ['Früh', 'Spät', 'Nacht'];
        $wd = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
        $fsD = number_format(min(13.0, max(10.0, $rowD * 0.42)), 1, '.', '');

        $html .= '<section class="kc-card kc-tablecard">'
            . '<div class="kc-h">Letzte ' . $days . ' Tage je Schicht <span>Station · spez. = kWh/m³ · Nacht = Datum Schichtbeginn</span></div>'
            . '<div class="kc-tablewrap"><table class="kc-table" style="--rh:' . number_format($rowD, 1, '.', '') . ';--fs:' . $fsD . '">'
            . '<colgroup><col>' . self::Cols([52, 50, 52, 50, 52, 50, 58, 62, 50, 50]) . '</colgroup>'
            . '<thead><tr class="grp"><th class="l" rowspan="2" style="text-align:left">Tag</th>';

        foreach ($names as $nm) {
            $html .= '<th class="g" colspan="2">' . $nm . ' · ' . $times[$nm] . '</th>';
        }

        $html .= '<th class="g" colspan="4">Tag gesamt</th></tr><tr>';

        foreach ($names as $nm) {
            $html .= '<th class="g">kWh</th><th>spez.</th>';
        }

        $html .= '<th class="g">kWh</th><th>m³</th><th>spez.</th><th>€</th></tr></thead><tbody>';

        $sumByName = ['Früh' => [0.0, 0.0, 0], 'Spät' => [0.0, 0.0, 0], 'Nacht' => [0.0, 0.0, 0]];
        $sumAll = [0.0, 0.0, 0];

        for ($i = 0; $i < $days; $i++) {

            $ts = strtotime('-' . $i . ' days', (int)$shift['start']);
            $row = $byDay[date('Y-m-d', $ts)] ?? [];
            $dayE = 0.0;
            $dayV = 0.0;

            $html .= '<tr' . ($i === 0 ? ' class="cur"' : '') . '>'
                . '<td class="l"><strong>' . $wd[(int)date('w', $ts)] . '</strong> ' . date('d.m.', $ts) . '</td>';

            foreach ($names as $nm) {

                if (!isset($row[$nm])) {
                    $html .= '<td class="g na">–</td><td class="na">–</td>';
                    continue;
                }

                $sh = $row[$nm];
                $e = (float)($sh['st']['kwh'] ?? 0);
                $v = (float)($sh['st']['m3'] ?? 0);
                $spec = $v > 0.5 ? $e / $v : null;
                $nowCls = !empty($sh['current']) ? ' now' : '';
                $warn = (empty($sh['current']) && empty($sh['complete'])) ? ' title="Teilmessung / Messlücke – prüfen"' : '';

                $dayE += $e;
                $dayV += $v;
                $sumByName[$nm][0] += $e;
                $sumByName[$nm][1] += $v;
                $sumByName[$nm][2]++;

                $html .= '<td class="g' . $nowCls . '"' . $warn . '>' . self::N($e, 0)
                    . ($warn !== '' ? '<sup>*</sup>' : '') . '</td>'
                    . '<td class="em' . $nowCls . '" style="color:' . self::SpecColor($spec) . '">' . self::O($spec, 3) . '</td>';
            }

            if ($row) {
                $sumAll[0] += $dayE;
                $sumAll[1] += $dayV;
                $sumAll[2]++;
                $specD = $dayV > 0.5 ? $dayE / $dayV : null;

                $html .= '<td class="g em">' . self::N($dayE, 0) . '</td>'
                    . '<td>' . self::N($dayV, 0) . '</td>'
                    . '<td class="em" style="color:' . self::SpecColor($specD) . '">' . self::O($specD, 3) . '</td>'
                    . '<td>' . self::N($dayE * $price, 0) . '</td>';
            } else {
                $html .= '<td class="g na">–</td><td class="na">–</td><td class="na">–</td><td class="na">–</td>';
            }

            $html .= '</tr>';
        }

        $html .= '<tr class="sum"><td class="l">Σ ' . $days . ' Tage</td>';

        foreach ($names as $nm) {
            [$e, $v, $cnt] = $sumByName[$nm];
            $html .= $cnt
                ? '<td class="g">' . self::N($e, 0) . '</td><td>' . self::O($v > 0.5 ? $e / $v : null, 3) . '</td>'
                : '<td class="g na">–</td><td class="na">–</td>';
        }

        $html .= $sumAll[2]
            ? '<td class="g">' . self::N($sumAll[0], 0) . '</td><td>' . self::N($sumAll[1], 0) . '</td>'
                . '<td>' . self::O($sumAll[1] > 0.5 ? $sumAll[0] / $sumAll[1] : null, 3) . '</td>'
                . '<td>' . self::N($sumAll[0] * $price, 0) . '</td>'
            : '<td class="g na">–</td><td class="na">–</td><td class="na">–</td><td class="na">–</td>';

        $html .= '</tr></tbody></table></div></section>';

        // --- Monatsübersicht ---

        $rows = array_slice($d['months'], -max(0, $mRows - 1));
        $curM = $month;
        $curM['current'] = true;
        $rows[] = $curM;
        $rows = array_reverse($rows);

        $html .= '<section class="kc-card kc-tablecard">'
            . '<div class="kc-h">Monatsübersicht <span>'
                . self::Dot('good', 'OK') . ' OK &nbsp;' . self::Dot('warn', 'Prüfen') . ' Prüfen &nbsp;'
                . self::Dot('blue', 'laufend') . ' laufend</span></div>'
            . '<div class="kc-tablewrap"><table class="kc-table" style="--rh:' . number_format($rowM, 1, '.', '') . ';--fs:12.5">'
            . '<colgroup><col>' . self::Cols([60, 66, 60, 50, 54, 22]) . '</colgroup>'
            . '<thead><tr><th class="l">Monat</th><th>kWh</th><th>m³</th><th>kWh/m³</th><th>Leer-E</th><th>€</th><th></th></tr></thead><tbody>';

        foreach ($rows as $m) {

            $isCur = !empty($m['current']);
            $ms = self::StationStats($m, $price);

            $html .= '<tr' . ($isCur ? ' class="cur"' : '') . '>'
                . '<td class="l">' . self::E(self::MonthLabel((int)$m['start'])) . '</td>'
                . '<td class="em">' . self::N($ms['kwh'], 0) . '</td>'
                . '<td>' . self::N($ms['m3'], 0) . '</td>'
                . '<td class="em" style="color:' . self::SpecColor($ms['spec']) . '">' . self::O($ms['spec'], 3) . '</td>'
                . '<td style="color:' . self::IdleColor($ms['idlePct']) . '">' . self::O($ms['idlePct'], 0, '%') . '</td>'
                . '<td>' . self::N($ms['cost'], 0) . '</td>'
                . '<td class="c">'
                    . ($isCur ? self::Dot('blue', 'laufend') : (!empty($m['complete']) ? self::Dot('good', 'OK') : self::Dot('warn', 'Prüfen')))
                . '</td></tr>';
        }

        $html .= '</tbody></table></div></section>';

        $html .= '</div>'; // kc-bottom

        // ========== Fuß ==========

        $dev = $d['deviation'] !== null
            ? ' · Abgleich Σ Kompressoren ↔ SAM ' . ($d['deviation'] >= 0 ? '+' : '') . self::N($d['deviation'], 0) . ' %'
            : '';

        $html .= '<footer class="kc-foot">'
            . 'Energie Station = ' . self::E($d['energySrc'])
            . ' · Liefermenge = ' . self::E($d['volumeSrc'])
            . ' · Leer-E = Energie während Leerlauf (Motor läuft, keine Förderung)'
            . ' · 1 kW/(m³/min) = 0,0167 kWh/m³ · Farben kWh/m³: ≤ 0,110 grün, ≤ 0,140 gelb'
            . $dev
            . ' · * Schicht unvollständig'
            . '</footer>';

        return $html . '</div></div>';
    }
}
