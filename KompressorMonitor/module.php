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

    // Ident => [Name, Profil, Position] – werden einmal je Tagesabschluss gesetzt und archiviert
    private const ENPI_VARS = [
        'EnPI_EnergyDay' => ['EnPI Tag: Energie', 'KMON.kWh', 40],
        'EnPI_VolumeDay' => ['EnPI Tag: Liefermenge', 'KMON.m3', 41],
        'EnPI_SpecDay' => ['EnPI Tag: spez. Energie', 'KMON.kWhm3', 42],
        'EnPI_ExpectedDay' => ['EnPI Tag: Energie erwartet (EnB)', 'KMON.kWh', 43],
        'EnPI_IndexDay' => ['EnPI Tag: Index Ist / EnB', 'KMON.Index', 44],
        'EnPI_SavingDay' => ['EnPI Tag: Einsparung', 'KMON.kWh', 45],
        'EnPI_SpecMonth' => ['EnPI Monat: spez. Energie', 'KMON.kWhm3', 46],
        'EnPI_IndexMonth' => ['EnPI Monat: Index Ist / EnB', 'KMON.Index', 47],
        'EnPI_SavingMonth' => ['EnPI Monat: Einsparung', 'KMON.kWh', 48],
        'EnPI_SavingCum' => ['EnPI: kumulierte Einsparung seit EnB', 'KMON.kWh', 49]
    ];

    /** Hinweise zur Datenqualität während eines Laufs */
    private $issues = [];

    /** veraltete Messwerte während eines Laufs */
    private $stale = [];

    /** Datenquellen des aktuellen Laufs (für EnPI-Dokumentation) */
    private $srcE = '';
    private $srcV = '';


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

        // EnPI (ISO 50001 / ISO 50006)
        $this->RegisterPropertyInteger('MeasVolumeVar', 0);
        $this->RegisterPropertyInteger('MeasFlowVar', 0);
        $this->RegisterPropertyInteger('AmbientTempVar', 0);
        $this->RegisterPropertyInteger('EnPIModel', 1);
        $this->RegisterPropertyInteger('EnPIVars', 0);
        $this->RegisterPropertyString('BaselineStart', '');
        $this->RegisterPropertyString('BaselineEnd', '');
        $this->RegisterPropertyInteger('MinCoverage', 95);
        $this->RegisterPropertyFloat('MinR2', 0.75);
        $this->RegisterPropertyFloat('MaxCV', 20);
        $this->RegisterPropertyFloat('PressureTolerance', 0.3);
        $this->RegisterPropertyInteger('ReportDays', 14);
        $this->RegisterPropertyBoolean('EnPILogging', true);
        $this->RegisterPropertyBoolean('EnPICsv', true);

        // Gespeicherte Daten
        $this->RegisterAttributeString('EnPIDays', '[]');
        $this->RegisterAttributeString('Baseline', '{}');
        $this->RegisterAttributeString('EnPIConfigHash', '');
        $this->RegisterAttributeString('EnPIEvents', '[]');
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

        // ---------- EnPI ----------
        $this->RegisterVariableString('EnPIReport', 'EnPI – Bericht', '~HTMLBox', 4);
        $this->RegisterVariableString('EnPIStatus', 'EnPI: Status', '', 5);

        foreach (self::ENPI_VARS as $ident => $def) {
            $this->RegisterVariableFloat($ident, $def[0], $def[1], $def[2]);
        }

        $this->SetupArchive(array_keys(self::ENPI_VARS));
        $this->LogConfigChange();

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
        $this->WriteAttributeString('EnPIDays', '[]');
        $this->LogEvent('Daten zurückgesetzt', 'Schicht-, Monats- und EnPI-Tagesdaten gelöscht (Baseline bleibt)');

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
            'KMON.bar' => [' bar', 2],
            'KMON.Index' => ['', 3]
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
                'leakT' => 0,
                'aSum' => 0.0,
                'aT' => 0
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

        $s['amb'] = $this->ReadVar($this->ReadPropertyInteger('AmbientTempVar'), 'Umgebungstemperatur');
        $s['xvol'] = $this->ReadVar($this->ReadPropertyInteger('MeasVolumeVar'), 'Volumenzähler (Messung)');
        $s['xflow'] = $this->ReadVar($this->ReadPropertyInteger('MeasFlowVar'), 'Volumenstrom (Messung)');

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

        if ($s['xvol'] !== null) {

            // gemessener Volumenzähler (bevorzugt für EnPI)
            $volumeSrc = 'Volumenzähler (Messung)';

            if (isset($prevS['xvol']) && $dt > 0) {

                $d = $s['xvol'] - (float)$prevS['xvol'];

                if ($d < 0) {
                    $reset = true;
                    $d = 0.0;
                } elseif ($d > 5000.0 * max($dt, 60) / 3600.0) {
                    $jump = true;
                    $d = 0.0;
                }

                $stV = $d;
            }

        } elseif ($s['xflow'] !== null) {

            $volumeSrc = 'Volumenstrom (Messung)';

            if (isset($prevS['xflow']) && !$gap && $dt > 0) {
                $stV = max(0.0, ((float)$prevS['xflow'] + $s['xflow']) / 2.0) * $dt / 60.0;
            }

        } elseif ($s['vol'] !== null) {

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

        $aAvg = null;

        if ($s['amb'] !== null) {
            $aAvg = (isset($prevS['amb']) ? ((float)$prevS['amb'] + $s['amb']) / 2.0 : $s['amb']);
        }

        $archiveCount = count($archive);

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

                        if ($aAvg !== null) {
                            $b['st']['aSum'] = (float)($b['st']['aSum'] ?? 0) + $aAvg * $dtSeg;
                            $b['st']['aT'] = (int)($b['st']['aT'] ?? 0) + $dtSeg;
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
            'prod' => $s['prod'],
            'amb' => $s['amb'],
            'xvol' => $s['xvol'] ?? ($prevS['xvol'] ?? null),
            'xflow' => $s['xflow']
        ];

        $state['lastTime'] = $now;


        // ========================================
        // 6a. ENPI: TAGESABSCHLUSS
        // ========================================

        $this->srcE = $energySrc;
        $this->srcV = $volumeSrc;

        $enpiDays = json_decode($this->ReadAttributeString('EnPIDays'), true);
        $enpiDays = is_array($enpiDays) ? $enpiDays : [];
        $enpiNew = false;

        // erste Inbetriebnahme: Tage aus dem Schichtarchiv nachtragen
        if (!$enpiDays && $archive) {
            foreach ($archive as $sh) {
                if (($sh['name'] ?? '') === 'Nacht') {
                    $day = $this->BuildDay(date('Y-m-d', (int)$sh['start']), $archive);
                    if ($day !== null) {
                        $day['src'] = 'nachgetragen';
                        $enpiDays[$day['d']] = $day;
                        $enpiNew = true;
                    }
                }
            }
        }

        foreach (array_slice($archive, $archiveCount) as $sh) {

            if (($sh['name'] ?? '') !== 'Nacht') {
                continue;
            }

            $day = $this->BuildDay(date('Y-m-d', (int)$sh['start']), $archive);

            if ($day !== null) {
                $enpiDays[$day['d']] = $day;
                $enpiNew = true;
            }
        }

        if ($enpiNew) {
            ksort($enpiDays);
            $enpiDays = array_slice($enpiDays, -1500, null, true);
            $this->WriteAttributeString('EnPIDays', json_encode($enpiDays, JSON_UNESCAPED_UNICODE));
            $this->CloseEnPIDay($enpiDays, $price);
        }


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
        $flowNow = $s['xflow'] ?? $s['flow'] ?? $sumFlow;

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
                'fontCss' => self::FontCss($font, '/user/fonts/', $fontFiles),
                'enpi' => $this->EnPIMonthNow($enpiDays, $now)
            ]);

            if (GetValue($this->GetIDForIdent('Dashboard')) !== $html) {
                $this->SetValue('Dashboard', $html);
            }

            $report = $this->RenderEnPI($enpiDays, $now, $price, self::FontCss($font, '/user/fonts/', $fontFiles), $mS['pAvg'] ?? null);

            if (GetValue($this->GetIDForIdent('EnPIReport')) !== $report) {
                $this->SetValue('EnPIReport', $report);
            }

            $evDays = $enpiDays ? $this->EvalAll(array_slice($enpiDays, -1, 1, true), $this->Baseline()) : [];
            $this->SetValue('EnPIStatus', $this->StatusText($this->Baseline(), $evDays ? end($evDays) : null));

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

    private static function BaseCss(): string
    {
        return <<<'CSS'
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
    }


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

        $css = self::BaseCss();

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

        if (($d['enpi']['idx'] ?? null) !== null) {
            $ix = $d['enpi']['idx'];
            $pills = '<span class="kc-pill ' . ($ix <= 1.0 ? 'good' : ($ix <= 1.03 ? 'warn' : 'bad'))
                . '" title="EnPI-Index Monat (Ist ÷ normalisierte Baseline), ' . $d['enpi']['n'] . ' gültige Tage">EnPI Monat '
                . self::N($ix, 3) . '</span>' . $pills;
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


    // ============================================
    // 17. ENPI NACH ISO 50001 / ISO 50006
    // ============================================
    //
    // EnPI-Grenze:     Druckluftstation (Energie- und Volumenquelle siehe Formular)
    // Zeitbasis:       Produktionstag = Früh + Spät + Nacht (Nacht = Datum Schichtbeginn)
    // Relevante Var.:  Liefermenge V (m³/Tag), optional Umgebungstemperatur T, Netzdruck p
    // EnB-Modell:      Verhältnis  E_erw = spez_EnB · V
    //                  Regression  E_erw = a + b·V (+ c·T) (+ d·p)
    // Bewertung:       Index = E_ist / E_erw   (< 1 = besser als EnB)
    //                  Einsparung = E_erw − E_ist, CUSUM ab Ende EnB-Zeitraum
    // Datenqualität:   nur Tage mit Abdeckung ≥ Mindestwert, ohne Zählersprung

    /** Baseline aus dem eingestellten Zeitraum berechnen (Vorschau, speichert nichts) */
    public function CalcBaseline(): string
    {
        return self::BaselineText($this->FitBaseline($this->EnPIDays()), false);
    }


    /** Baseline berechnen und festschreiben (wird protokolliert) */
    public function FixBaseline(): string
    {
        $fit = $this->FitBaseline($this->EnPIDays());

        if (!$fit['valid']) {
            return self::BaselineText($fit, false)
                . "\n\nNICHT festgeschrieben – Gütekriterien oder Datenumfang nicht erfüllt.";
        }

        $old = json_decode($this->ReadAttributeString('Baseline'), true);

        $fit['id'] = 'EnB-' . date('Ymd-Hi', $this->Now());
        $fit['created'] = $this->Now();
        $fit['replaces'] = $old['id'] ?? null;

        $this->WriteAttributeString('Baseline', json_encode($fit, JSON_UNESCAPED_UNICODE));

        $this->LogEvent(
            'EnB festgeschrieben',
            $fit['id'] . ' · ' . self::ModelFormula($fit) . ' · ' . $fit['start'] . ' bis ' . $fit['end']
                . ' · n=' . $fit['n'] . ' · R²=' . self::O($fit['r2'], 3) . ' · CV=' . self::O($fit['cv'], 1) . ' %'
                . ($fit['replaces'] ? ' · ersetzt ' . $fit['replaces'] : '')
                . ' · ' . json_encode($fit, JSON_UNESCAPED_UNICODE)
        );

        $this->Run(true);

        return self::BaselineText($fit, true);
    }


    /** alle Tage mit aktueller EnB als CSV exportieren */
    public function ExportEnPI(): string
    {
        $days = $this->EnPIDays();
        $bl = $this->Baseline();
        $dir = $this->EnPIDir();

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $path = $dir . 'KMON_' . $this->InstanceID . '_EnPI_Export_' . date('Ymd-His', $this->Now()) . '.csv';
        $fh = @fopen($path, 'w');

        if (!$fh) {
            return 'Datei nicht schreibbar: ' . $path;
        }

        fwrite($fh, "\xEF\xBB\xBF" . implode(';', self::DAY_HEADER) . "\r\n");

        foreach ($days as $day) {
            fwrite($fh, implode(';', $this->DayRow($this->EvalDay($day, $bl))) . "\r\n");
        }

        fclose($fh);
        $this->LogEvent('Export', count($days) . ' Tage → ' . $path);

        return 'Export: ' . $path . ' (' . count($days) . ' Tage, EnB ' . ($bl['id'] ?? 'keine') . ')';
    }


    /**
     * Tageswerte importieren (z. B. Vorjahr für die Baseline).
     * CSV mit Kopfzeile, Trenner „;“, Spalten: Datum; Energie kWh; Liefermenge m³;
     * optional Druck bar; Temperatur °C. Vorhandene gemessene Tage werden nicht überschrieben.
     */
    public function ImportDays(string $Path): string
    {
        if (!is_file($Path)) {
            return 'Datei nicht gefunden: ' . $Path;
        }

        $lines = preg_split('/\r\n|\r|\n/', (string)file_get_contents($Path));
        $head = array_map(
            static function ($h) {
                return mb_strtolower(trim(str_replace("\xEF\xBB\xBF", '', $h)));
            },
            str_getcsv((string)array_shift($lines), ';')
        );

        $col = static function (array $keys) use ($head): ?int {
            foreach ($head as $i => $h) {
                foreach ($keys as $k) {
                    if (strpos($h, $k) !== false) {
                        return $i;
                    }
                }
            }
            return null;
        };

        $cD = $col(['datum', 'date', 'tag']);
        $cE = $col(['energie', 'kwh']);
        $cV = $col(['liefermenge', 'volumen', 'm³', 'm3']);
        $cP = $col(['druck', 'bar']);
        $cT = $col(['temp', '°c']);
        $cOk = $col(['gültig', 'gueltig', 'valid']);
        $cCov = $col(['abdeckung']);

        if ($cD === null || $cE === null || $cV === null) {
            return 'Spalten Datum, Energie (kWh) und Liefermenge (m³) nicht gefunden.';
        }

        $num = static function ($v): ?float {
            $v = trim((string)$v);
            if ($v === '' || $v === '–' || $v === '-') {
                return null;
            }
            $v = str_replace([' ', "\u{00A0}"], '', $v);
            if (strpos($v, ',') !== false) {
                $v = str_replace(['.', ','], ['', '.'], $v);
            }
            return is_numeric($v) ? (float)$v : null;
        };

        $days = $this->EnPIDays();
        $added = 0;
        $skipped = 0;

        foreach ($lines as $line) {

            if (trim($line) === '') {
                continue;
            }

            $r = str_getcsv($line, ';');
            $ts = strtotime(trim((string)($r[$cD] ?? '')));
            $e = $num($r[$cE] ?? null);
            $v = $num($r[$cV] ?? null);

            if (!$ts || $e === null || $v === null) {
                $skipped++;
                continue;
            }

            $d = date('Y-m-d', $ts);

            if (isset($days[$d]) && ($days[$d]['src'] ?? '') !== 'import') {
                $skipped++;
                continue;
            }

            $days[$d] = [
                'd' => $d,
                'kwh' => $e,
                'm3' => $v,
                'p' => $cP !== null ? $num($r[$cP] ?? null) : null,
                'amb' => $cT !== null ? $num($r[$cT] ?? null) : null,
                'cov' => $cCov !== null && $num($r[$cCov] ?? null) !== null ? $num($r[$cCov]) / 100.0 : 1.0,
                'valid' => $e > 0 && $v > 0
                    && ($cOk === null || !in_array(mb_strtolower(trim((string)($r[$cOk] ?? ''))), ['nein', 'no', '0', 'false'], true)),
                'flags' => 'Import',
                'src' => 'import',
                'srcE' => 'Import',
                'srcV' => 'Import'
            ];
            $added++;
        }

        ksort($days);
        $this->WriteAttributeString('EnPIDays', json_encode($days, JSON_UNESCAPED_UNICODE));
        $this->LogEvent('Import', $added . ' Tage aus ' . $Path . ' (' . $skipped . ' übersprungen)');
        $this->Run(true);

        return $added . ' Tage importiert, ' . $skipped . ' übersprungen.';
    }


    private const DAY_HEADER = [
        'Datum', 'Energie kWh', 'Liefermenge m³', 'Druck Ø bar', 'Temperatur Ø °C', 'Abdeckung %',
        'gültig', 'Hinweise', 'EnPI kWh/m³', 'EnB', 'E erwartet kWh', 'EnPI-Index', 'Einsparung kWh',
        'außerhalb Modellbereich', 'Quelle Energie', 'Quelle Volumen', 'Herkunft'
    ];


    private function DayRow(array $e): array
    {
        $f = static function ($v, int $dec): string {
            return ($v === null || !is_finite((float)$v)) ? '' : number_format((float)$v, $dec, ',', '');
        };

        return array_map(
            static function ($v) {
                return str_replace([';', "\r", "\n"], [',', ' ', ' '], (string)$v);
            },
            [
                $e['d'], $f($e['kwh'], 2), $f($e['m3'], 1), $f($e['p'] ?? null, 3), $f($e['amb'] ?? null, 1),
                $f(100.0 * (float)($e['cov'] ?? 0), 1), !empty($e['valid']) ? 'ja' : 'nein', $e['flags'] ?? '',
                $f($e['spec'], 4), $e['bl'] ?? '', $f($e['exp'], 2), $f($e['idx'], 4), $f($e['sav'], 2),
                !empty($e['outside']) ? 'ja' : '', $e['srcE'] ?? '', $e['srcV'] ?? '', $e['src'] ?? 'gemessen'
            ]
        );
    }


    private function EnPIDays(): array
    {
        $d = json_decode($this->ReadAttributeString('EnPIDays'), true);
        return is_array($d) ? $d : [];
    }


    private function Baseline(): ?array
    {
        $b = json_decode($this->ReadAttributeString('Baseline'), true);
        return (is_array($b) && isset($b['id'])) ? $b : null;
    }


    private function EnPIDir(): string
    {
        return IPS_GetKernelDir() . 'enpi' . DIRECTORY_SEPARATOR;
    }


    private function DateProp(string $prop): ?string
    {
        $v = trim($this->ReadPropertyString($prop));

        if ($v === '') {
            return null;
        }

        if ($v[0] === '{') {
            $j = json_decode($v, true);
            return (!is_array($j) || empty($j['year']))
                ? null
                : sprintf('%04d-%02d-%02d', $j['year'], $j['month'], $j['day']);
        }

        $ts = strtotime($v);

        return $ts ? date('Y-m-d', $ts) : null;
    }


    private function EnPIVarNames(): array
    {
        return [
            0 => ['V'],
            1 => ['V', 'T'],
            2 => ['V', 'p'],
            3 => ['V', 'T', 'p']
        ][$this->ReadPropertyInteger('EnPIVars')] ?? ['V'];
    }


    private static function DayVar(array $day, string $var): ?float
    {
        $v = ['V' => $day['m3'] ?? null, 'T' => $day['amb'] ?? null, 'p' => $day['p'] ?? null][$var] ?? null;

        return $v === null ? null : (float)$v;
    }


    /** Produktionstag aus den drei Schichten des Archivs bilden */
    private function BuildDay(string $date, array $archive): ?array
    {
        $h0 = $this->ShiftStartHour();
        $start = strtotime($date . sprintf(' %02d:00:00', $h0));
        $end = strtotime(date('Y-m-d', strtotime($date . ' +1 day')) . sprintf(' %02d:00:00', $h0));

        $kwh = 0.0;
        $m3 = 0.0;
        $t = 0;
        $pS = 0.0;
        $pT = 0;
        $aS = 0.0;
        $aT = 0;
        $idle = 0.0;
        $cKwh = 0.0;
        $n = 0;
        $flags = [];
        $reset = false;

        foreach ($archive as $sh) {

            if (!isset($sh['start']) || (int)$sh['start'] < $start || (int)$sh['start'] >= $end) {
                continue;
            }

            $n++;
            $st = $sh['st'] ?? [];
            $kwh += (float)($st['kwh'] ?? 0);
            $m3 += (float)($st['m3'] ?? 0);
            $t += (int)($st['t'] ?? 0);
            $pS += (float)($st['pSum'] ?? 0);
            $pT += (int)($st['pT'] ?? 0);
            $aS += (float)($st['aSum'] ?? 0);
            $aT += (int)($st['aT'] ?? 0);

            foreach ($sh['c'] ?? [] as $c) {
                $cs = self::CompStats($c);
                $idle += $cs['kwhLeer'];
                $cKwh += $cs['kwh'];
            }

            if (!empty($sh['partial'])) {
                $flags[] = 'Teilmessung ' . $sh['name'];
            }

            if (!empty($sh['gap'])) {
                $flags[] = 'Messlücke ' . $sh['name'];
            }

            if (!empty($sh['reset'])) {
                $flags[] = 'Zählersprung ' . $sh['name'];
                $reset = true;
            }
        }

        if ($n === 0) {
            return null;
        }

        if ($n < 3) {
            $flags[] = ($n === 1 ? '1 Schicht' : $n . ' Schichten') . ' erfasst';
        }

        $cov = $t / max(1, $end - $start);
        $minCov = $this->ReadPropertyInteger('MinCoverage') / 100.0;

        if ($cov < $minCov) {
            $flags[] = 'Abdeckung ' . self::N(100 * $cov, 0) . ' %';
        }

        return [
            'd' => $date,
            'kwh' => round($kwh, 3),
            'm3' => round($m3, 2),
            'p' => $pT > 0 ? round($pS / $pT, 4) : null,
            'amb' => $aT > 0 ? round($aS / $aT, 2) : null,
            'cov' => round($cov, 4),
            'idle' => round($idle, 2),
            'ckwh' => round($cKwh, 2),
            'valid' => $n === 3 && $cov >= $minCov && !$reset && $kwh > 0 && $m3 > 0,
            'flags' => implode(', ', array_unique($flags)),
            'src' => 'gemessen',
            'srcE' => $this->srcE,
            'srcV' => $this->srcV
        ];
    }


    /** Tag mit EnB bewerten */
    private function EvalDay(array $day, ?array $bl): array
    {
        $day['spec'] = ($day['m3'] ?? 0) > 0 ? $day['kwh'] / $day['m3'] : null;
        $day['exp'] = null;
        $day['idx'] = null;
        $day['sav'] = null;
        $day['bl'] = $bl['id'] ?? '';
        $day['outside'] = false;
        $day['phase'] = 'pre';

        if ($bl === null) {
            return $day;
        }

        $day['phase'] = $day['d'] > $bl['end'] ? 'report' : ($day['d'] >= $bl['start'] ? 'base' : 'pre');

        if (empty($day['valid'])) {
            return $day;
        }

        $exp = self::Predict($bl, $day);

        if ($exp === null || $exp <= 0) {
            return $day;
        }

        foreach ($bl['vars'] as $var) {

            $v = self::DayVar($day, $var);
            [$lo, $hi] = $bl['range'][$var];
            $m = 0.1 * ($hi - $lo);

            if ($v !== null && ($v < $lo - $m || $v > $hi + $m)) {
                $day['outside'] = true;
            }
        }

        $day['exp'] = $exp;
        $day['idx'] = $day['kwh'] / $exp;
        $day['sav'] = $exp - $day['kwh'];

        return $day;
    }


    private static function Predict(array $bl, array $day): ?float
    {
        if ($bl['model'] === 'ratio') {
            $v = self::DayVar($day, 'V');
            return $v === null ? null : $bl['spec'] * $v;
        }

        $y = (float)$bl['coef'][0];

        foreach ($bl['vars'] as $i => $var) {

            $v = self::DayVar($day, $var);

            if ($v === null) {
                return null;
            }

            $y += (float)$bl['coef'][$i + 1] * $v;
        }

        return $y;
    }


    /** Baseline aus dem Zeitraum im Formular berechnen */
    private function FitBaseline(array $days): array
    {
        $start = $this->DateProp('BaselineStart');
        $end = $this->DateProp('BaselineEnd');
        $model = $this->ReadPropertyInteger('EnPIModel') === 1 ? 'regression' : 'ratio';
        $vars = $model === 'ratio' ? ['V'] : $this->EnPIVarNames();
        $minR2 = $this->ReadPropertyFloat('MinR2');
        $maxCV = $this->ReadPropertyFloat('MaxCV');

        $fit = [
            'model' => $model, 'vars' => $vars, 'start' => $start, 'end' => $end,
            'n' => 0, 'nAll' => 0, 'coef' => [], 'se' => [], 't' => [], 'r2' => null, 'adjR2' => null,
            'cv' => null, 'rmse' => null, 'meanE' => null, 'spec' => null, 'range' => [], 'mean' => [],
            'pAvg' => null, 'comps' => array_column($this->Compressors(), 'name'), 'h0' => $this->ShiftStartHour(),
            'srcE' => '', 'srcV' => '', 'minR2' => $minR2, 'maxCV' => $maxCV,
            'minCoverage' => $this->ReadPropertyInteger('MinCoverage'),
            'valid' => false, 'issues' => [], 'hints' => []
        ];

        if ($start === null || $end === null || $end < $start) {
            $fit['issues'][] = 'EnB-Zeitraum (Beginn/Ende) im Formular festlegen.';
            return $fit;
        }

        $X = [];
        $y = [];
        $sel = [];

        foreach ($days as $d) {

            if ($d['d'] < $start || $d['d'] > $end) {
                continue;
            }

            $fit['nAll']++;

            if (empty($d['valid'])) {
                continue;
            }

            $row = [];

            foreach ($vars as $var) {
                $v = self::DayVar($d, $var);
                if ($v === null) {
                    continue 2;
                }
                $row[] = $v;
            }

            $X[] = $row;
            $y[] = (float)$d['kwh'];
            $sel[] = $d;
        }

        $n = count($y);
        $fit['n'] = $n;

        if ($n === 0) {
            $fit['issues'][] = 'Keine gültigen Tage im EnB-Zeitraum.';
            return $fit;
        }

        $last = end($sel);
        $fit['srcE'] = $last['srcE'] ?? '';
        $fit['srcV'] = $last['srcV'] ?? '';
        $fit['meanE'] = array_sum($y) / $n;

        foreach ($vars as $i => $var) {
            $col = array_column($X, $i);
            $fit['range'][$var] = [min($col), max($col)];
            $fit['mean'][$var] = array_sum($col) / $n;
        }

        $ps = array_filter(array_column($sel, 'p'), static function ($v) { return $v !== null; });
        $fit['pAvg'] = $ps ? array_sum($ps) / count($ps) : null;

        $k = count($vars) + 1;
        $minN = $model === 'ratio' ? 14 : max(30, 10 * $k);

        if ($n < $minN) {
            $fit['issues'][] = 'Zu wenige gültige Tage: ' . $n . ' (mindestens ' . $minN . ').';
        }

        if ($fit['nAll'] > 0 && $n / $fit['nAll'] < 0.8) {
            $fit['hints'][] = 'Nur ' . self::N(100 * $n / $fit['nAll'], 0) . ' % der Tage im Zeitraum gültig.';
        }

        $span = (strtotime($end) - strtotime($start)) / 86400 + 1;

        if ($span < 330) {
            $fit['hints'][] = 'Zeitraum ' . self::N($span) . ' Tage (< 12 Monate) – saisonale Einflüsse ggf. nicht abgebildet.';
        }

        // Grundlastanteil prüfen (einfache Regression E = a + b·V)
        $simple = $n > 3 ? self::Regress(array_map(static function ($r) { return [$r[0]]; }, $X), $y) : null;

        if ($model === 'ratio') {

            $fit['spec'] = array_sum($y) / max(0.001, array_sum(array_column($X, 0)));
            $fit['coef'] = [0.0, $fit['spec']];

            $sse = 0.0;
            $sst = 0.0;

            foreach ($y as $i => $yi) {
                $sse += ($yi - $fit['spec'] * $X[$i][0]) ** 2;
                $sst += ($yi - $fit['meanE']) ** 2;
            }

            $fit['r2'] = $sst > 0 ? 1 - $sse / $sst : null;
            $fit['rmse'] = $n > 1 ? sqrt($sse / ($n - 1)) : null;
            $fit['cv'] = ($fit['rmse'] !== null && $fit['meanE'] > 0) ? 100 * $fit['rmse'] / $fit['meanE'] : null;

            if ($simple !== null && $simple['coef'][0] > 0 && abs((float)$simple['t'][0]) >= 2
                && $simple['coef'][0] / $fit['meanE'] > 0.1) {
                $fit['hints'][] = 'Deutliche Grundlast (' . self::N(100 * $simple['coef'][0] / $fit['meanE'], 0)
                    . ' % des Tagesverbrauchs unabhängig von V) – Regressionsmodell empfohlen (ISO 50006).';
            }

        } else {

            $r = self::Regress($X, $y);

            if ($r === null) {
                $fit['issues'][] = 'Regression nicht lösbar (Variablen konstant oder abhängig).';
                return $fit;
            }

            foreach (['coef', 'se', 't', 'r2', 'adjR2', 'rmse', 'cv'] as $key) {
                $fit[$key] = $r[$key];
            }

            foreach ($vars as $i => $var) {
                if ($r['t'][$i + 1] === null || abs($r['t'][$i + 1]) < 2) {
                    $fit['issues'][] = 'Variable ' . $var . ' nicht signifikant (|t| = '
                        . self::O($r['t'][$i + 1] !== null ? abs($r['t'][$i + 1]) : null, 2) . ' < 2) – aus dem Modell nehmen.';
                }
            }

            if ($r['coef'][1] <= 0) {
                $fit['issues'][] = 'Steigung für V ≤ 0 – Modell physikalisch nicht plausibel.';
            }
        }

        if ($fit['r2'] === null || $fit['r2'] < $minR2) {
            $fit['issues'][] = 'R² = ' . self::O($fit['r2'], 3) . ' < ' . self::N($minR2, 2) . '.';
        }

        if ($fit['cv'] === null || $fit['cv'] > $maxCV) {
            $fit['issues'][] = 'CV(RMSE) = ' . self::O($fit['cv'], 1) . ' % > ' . self::N($maxCV, 0) . ' %.';
        }

        $fit['valid'] = !$fit['issues'];

        return $fit;
    }


    /** Kleinste Quadrate mit Achsenabschnitt; X = Zeilen der Regressoren */
    private static function Regress(array $X, array $y): ?array
    {
        $n = count($y);

        if ($n === 0) {
            return null;
        }

        $k = count($X[0]) + 1;

        if ($n <= $k) {
            return null;
        }

        $A = array_fill(0, $k, array_fill(0, $k, 0.0));
        $b = array_fill(0, $k, 0.0);

        for ($i = 0; $i < $n; $i++) {

            $row = array_merge([1.0], array_map('floatval', $X[$i]));

            for ($r = 0; $r < $k; $r++) {
                $b[$r] += $row[$r] * $y[$i];
                for ($c = 0; $c < $k; $c++) {
                    $A[$r][$c] += $row[$r] * $row[$c];
                }
            }
        }

        $inv = self::Invert($A);

        if ($inv === null) {
            return null;
        }

        $coef = [];

        for ($r = 0; $r < $k; $r++) {
            $coef[$r] = 0.0;
            for ($c = 0; $c < $k; $c++) {
                $coef[$r] += $inv[$r][$c] * $b[$c];
            }
        }

        $mean = array_sum($y) / $n;
        $sse = 0.0;
        $sst = 0.0;

        for ($i = 0; $i < $n; $i++) {

            $pred = $coef[0];

            for ($j = 1; $j < $k; $j++) {
                $pred += $coef[$j] * (float)$X[$i][$j - 1];
            }

            $sse += ($y[$i] - $pred) ** 2;
            $sst += ($y[$i] - $mean) ** 2;
        }

        $dof = $n - $k;
        $s2 = $sse / $dof;
        $se = [];
        $t = [];

        for ($r = 0; $r < $k; $r++) {
            $se[$r] = sqrt(max(0.0, $s2 * $inv[$r][$r]));
            $t[$r] = $se[$r] > 0 ? $coef[$r] / $se[$r] : null;
        }

        $r2 = $sst > 0 ? 1 - $sse / $sst : null;

        return [
            'coef' => $coef,
            'se' => $se,
            't' => $t,
            'r2' => $r2,
            'adjR2' => $r2 === null ? null : 1 - (1 - $r2) * ($n - 1) / $dof,
            'rmse' => sqrt($s2),
            'cv' => $mean != 0 ? 100 * sqrt($s2) / $mean : null
        ];
    }


    /** Gauß-Jordan mit Spaltenpivotisierung */
    private static function Invert(array $A): ?array
    {
        $n = count($A);
        $M = [];

        for ($i = 0; $i < $n; $i++) {
            $M[$i] = array_merge($A[$i], array_fill(0, $n, 0.0));
            $M[$i][$n + $i] = 1.0;
        }

        for ($c = 0; $c < $n; $c++) {

            $p = $c;

            for ($r = $c + 1; $r < $n; $r++) {
                if (abs($M[$r][$c]) > abs($M[$p][$c])) {
                    $p = $r;
                }
            }

            if (abs($M[$p][$c]) < 1e-12) {
                return null;
            }

            [$M[$c], $M[$p]] = [$M[$p], $M[$c]];
            $div = $M[$c][$c];

            for ($j = 0; $j < 2 * $n; $j++) {
                $M[$c][$j] /= $div;
            }

            for ($r = 0; $r < $n; $r++) {
                if ($r !== $c && $M[$r][$c] != 0.0) {
                    $f = $M[$r][$c];
                    for ($j = 0; $j < 2 * $n; $j++) {
                        $M[$r][$j] -= $f * $M[$c][$j];
                    }
                }
            }
        }

        $inv = [];

        for ($i = 0; $i < $n; $i++) {
            $inv[$i] = array_slice($M[$i], $n);
        }

        return $inv;
    }


    private static function ModelFormula(?array $bl): string
    {
        if ($bl === null || !$bl['coef']) {
            return '–';
        }

        if ($bl['model'] === 'ratio') {
            return 'E = ' . self::N($bl['spec'], 4) . ' kWh/m³ · V';
        }

        $units = ['V' => 'kWh/m³ · V', 'T' => 'kWh/K · T', 'p' => 'kWh/bar · p'];
        $f = 'E = ' . self::N($bl['coef'][0], 1) . ' kWh';

        foreach ($bl['vars'] as $i => $var) {
            $c = (float)$bl['coef'][$i + 1];
            $f .= ($c < 0 ? ' − ' : ' + ') . self::N(abs($c), $var === 'V' ? 4 : 2) . ' ' . $units[$var];
        }

        return $f;
    }


    private static function BaselineText(array $fit, bool $fixed): string
    {
        $t = ($fixed ? 'Energetische Ausgangsbasis FESTGESCHRIEBEN: ' . $fit['id'] : 'EnB-Vorschau (nicht gespeichert)') . "\n"
            . 'Zeitraum: ' . ($fit['start'] ?? '–') . ' bis ' . ($fit['end'] ?? '–') . "\n"
            . 'Modell: ' . ($fit['model'] === 'ratio' ? 'Verhältnis' : 'lineare Regression') . ' · ' . self::ModelFormula($fit) . "\n"
            . 'Tage: ' . $fit['n'] . ' gültig von ' . $fit['nAll'] . "\n"
            . 'R² = ' . self::O($fit['r2'], 3) . ($fit['adjR2'] !== null ? ' (korr. ' . self::O($fit['adjR2'], 3) . ')' : '')
            . ' · CV(RMSE) = ' . self::O($fit['cv'], 1) . ' % · RMSE = ' . self::O($fit['rmse'], 1) . " kWh/Tag\n";

        if ($fit['model'] === 'regression' && $fit['t']) {
            $names = array_merge(['a'], $fit['vars']);
            $parts = [];
            foreach ($names as $i => $nm) {
                $parts[] = $nm . ': t = ' . self::O($fit['t'][$i], 1);
            }
            $t .= 'Signifikanz: ' . implode(' · ', $parts) . "\n";
        }

        foreach ($fit['range'] as $var => $r) {
            $t .= 'Gültigkeitsbereich ' . $var . ': ' . self::N($r[0], 1) . ' … ' . self::N($r[1], 1) . "\n";
        }

        $t .= 'Ø Netzdruck EnB: ' . self::O($fit['pAvg'], 2, 'bar') . "\n"
            . 'Quellen: Energie = ' . ($fit['srcE'] ?: '–') . ' · Volumen = ' . ($fit['srcV'] ?: '–') . "\n";

        foreach ($fit['issues'] as $i) {
            $t .= '✗ ' . $i . "\n";
        }

        foreach ($fit['hints'] as $h) {
            $t .= 'ℹ ' . $h . "\n";
        }

        $t .= $fit['valid'] ? '✓ Gütekriterien erfüllt' : '✗ Gütekriterien nicht erfüllt';

        return $t;
    }


    /** Monatswerte aus den Tagen (nur gültige, bewertbare Tage gehen in den Index ein) */
    private static function MonthAgg(array $evalDays): array
    {
        $m = [];

        foreach ($evalDays as $e) {

            $key = substr($e['d'], 0, 7);

            if (!isset($m[$key])) {
                $m[$key] = ['key' => $key, 'kwh' => 0.0, 'm3' => 0.0, 'n' => 0, 'nValid' => 0,
                    'eKwh' => 0.0, 'eExp' => 0.0, 'nEval' => 0, 'idle' => 0.0, 'ckwh' => 0.0, 'phase' => $e['phase'], 'outside' => 0,
                    'r' => [0.0, 0.0, 0, 0], 'b' => [0.0, 0.0, 0, 0]];
            }

            $r = &$m[$key];
            $r['n']++;

            if (!empty($e['valid'])) {
                $r['nValid']++;
                $r['kwh'] += $e['kwh'];
                $r['m3'] += $e['m3'];
                $r['idle'] += (float)($e['idle'] ?? 0);
                $r['ckwh'] += (float)($e['ckwh'] ?? 0);
            }

            // Berichtstage und EnB-/Vortage getrennt summieren:
            // in einem Berichtsmonat zählen nur Tage nach EnB-Ende
            if ($e['exp'] !== null) {
                $g = $e['phase'] === 'report' ? 'r' : 'b';
                $r[$g][0] += $e['kwh'];
                $r[$g][1] += $e['exp'];
                $r[$g][2]++;
                $r[$g][3] += !empty($e['outside']) ? 1 : 0;
            }

            if ($e['phase'] === 'report') {
                $r['phase'] = 'report';
            }

            unset($r);
        }

        foreach ($m as &$r) {
            $g = $r['r'][2] > 0 ? $r['r'] : $r['b'];
            [$r['eKwh'], $r['eExp'], $r['nEval'], $r['outside']] = $g;
            unset($r['r'], $r['b']);
            $r['spec'] = $r['m3'] > 0 ? $r['kwh'] / $r['m3'] : null;
            $r['idx'] = $r['eExp'] > 0 ? $r['eKwh'] / $r['eExp'] : null;
            $r['sav'] = $r['eExp'] > 0 ? $r['eExp'] - $r['eKwh'] : null;
            $r['specN'] = ($r['eExp'] > 0 && $r['m3'] > 0) ? $r['eExp'] / $r['m3'] : null;
            $r['idlePct'] = $r['ckwh'] > 0 ? 100 * $r['idle'] / $r['ckwh'] : null;
        }
        unset($r);

        ksort($m);

        return $m;
    }


    private function EvalAll(array $days, ?array $bl): array
    {
        $out = [];

        foreach ($days as $d) {
            $out[$d['d']] = $this->EvalDay($d, $bl);
        }

        ksort($out);

        return $out;
    }


    private static function Cusum(array $evalDays): array
    {
        $cum = 0.0;
        $series = [];

        foreach ($evalDays as $e) {
            if ($e['phase'] === 'report' && $e['sav'] !== null) {
                $cum += $e['sav'];
                $series[] = [$e['d'], $cum];
            }
        }

        return $series;
    }


    /** EnPI-Monatsindex für die Kopfzeile des Dashboards */
    private function EnPIMonthNow(array $days, int $now): ?array
    {
        $bl = $this->Baseline();

        if ($bl === null || !$days) {
            return null;
        }

        $last = end($days);
        $month = self::MonthAgg($this->EvalAll($days, $bl))[substr($last['d'], 0, 7)] ?? null;

        return ($month !== null && $month['idx'] !== null && $month['phase'] === 'report')
            ? ['idx' => $month['idx'], 'n' => $month['nEval']]
            : null;
    }


    /** Statische Faktoren gegenüber der EnB prüfen (ISO 50001, 6.5) */
    private function StaticFactorIssues(?array $bl, array $evalDays): array
    {
        if ($bl === null) {
            return [];
        }

        $issues = [];
        $recent = array_slice(array_filter($evalDays, static function ($e) {
            return !empty($e['valid']) && $e['p'] !== null;
        }), -30);

        if ($bl['pAvg'] !== null && $recent) {
            $p = array_sum(array_column($recent, 'p')) / count($recent);
            if (abs($p - $bl['pAvg']) > $this->ReadPropertyFloat('PressureTolerance')
                && !in_array('p', $bl['vars'], true)) {
                $issues[] = 'Ø Netzdruck 30 Tage ' . self::N($p, 2) . ' bar statt ' . self::N($bl['pAvg'], 2)
                    . ' bar (EnB). Druckabsenkung = Maßnahme (bleibt in der Bewertung); dauerhaft höherer Druck aus anderem Grund → EnB-Anpassung prüfen.';
            }
        }

        $now = array_column($this->Compressors(), 'name');

        if ($bl['comps'] && $now !== $bl['comps']) {
            $issues[] = 'Kompressorbestand geändert (' . implode(', ', array_diff($now, $bl['comps']) ?: ['–'])
                . ' neu / ' . implode(', ', array_diff($bl['comps'], $now) ?: ['–']) . ' entfernt) – Maßnahme oder statischer Faktor? Ggf. EnB anpassen.';
        }

        $last = end($evalDays);

        if ($last && $bl['srcE'] !== '' && (($last['srcE'] ?? '') !== $bl['srcE'] || ($last['srcV'] ?? '') !== $bl['srcV'])
            && ($last['src'] ?? '') === 'gemessen') {
            $issues[] = 'Messquelle geändert (EnB: ' . $bl['srcE'] . ' / ' . $bl['srcV'] . ') – Vergleichbarkeit prüfen.';
        }

        if ($bl['h0'] !== $this->ShiftStartHour()) {
            $issues[] = 'Schichtbeginn geändert – Tagesgrenzen nicht mehr identisch zur EnB.';
        }

        return $issues;
    }


    /** wird nach jedem abgeschlossenen Produktionstag aufgerufen */
    private function CloseEnPIDay(array $days, float $price): void
    {
        $bl = $this->Baseline();
        $ev = $this->EvalAll($days, $bl);
        $last = end($ev);

        if (!$last) {
            return;
        }

        $months = self::MonthAgg($ev);
        $month = $months[substr($last['d'], 0, 7)];
        $cusum = self::Cusum($ev);

        // Tageswerte nur setzen, wenn der Tag gültig ist (Archiv enthält nur belastbare Werte)
        if (!empty($last['valid'])) {
            $this->SetValue('EnPI_EnergyDay', round($last['kwh'], 2));
            $this->SetValue('EnPI_VolumeDay', round($last['m3'], 1));
            $this->SetValue('EnPI_SpecDay', round((float)$last['spec'], 5));
            $this->SetValue('EnPI_SpecMonth', round((float)$month['spec'], 5));

            if ($last['exp'] !== null) {
                $this->SetValue('EnPI_ExpectedDay', round($last['exp'], 2));
                $this->SetValue('EnPI_IndexDay', round($last['idx'], 4));
                $this->SetValue('EnPI_SavingDay', round($last['sav'], 2));
            }

            if ($month['idx'] !== null && $month['phase'] === 'report') {
                $this->SetValue('EnPI_IndexMonth', round($month['idx'], 4));
                $this->SetValue('EnPI_SavingMonth', round($month['sav'], 1));
            }

            if ($cusum) {
                $this->SetValue('EnPI_SavingCum', round(end($cusum)[1], 1));
            }
        }

        $this->CsvAppend('EnPI_Tage.csv', self::DAY_HEADER, $this->DayRow($last));
        $this->SetValue('EnPIStatus', $this->StatusText($bl, $last));
    }


    private function StatusText(?array $bl, ?array $last): string
    {
        if ($bl === null) {
            return 'Keine EnB festgeschrieben – Tageswerte werden gesammelt';
        }

        return $bl['id'] . ' · ' . self::ModelFormula($bl) . ' · R² ' . self::O($bl['r2'], 3)
            . ' · CV ' . self::O($bl['cv'], 1) . ' %'
            . ($last !== null ? ' · letzter Tag ' . $last['d'] . ': ' . (!empty($last['valid']) ? 'gültig' : 'ungültig (' . $last['flags'] . ')') : '');
    }


    // ---------- Archiv, Dateien, Protokoll ----------

    private function SetupArchive(array $idents): void
    {
        if (!$this->ReadPropertyBoolean('EnPILogging') || !function_exists('AC_SetLoggingStatus')) {
            return;
        }

        $list = IPS_GetInstanceListByModuleID('{43192F0B-135B-4CE7-A0A7-1475603F3060}');

        if (!$list) {
            return;
        }

        $ac = $list[0];
        $changed = false;

        foreach ($idents as $ident) {

            $vid = $this->GetIDForIdent($ident);

            if (!AC_GetLoggingStatus($ac, $vid)) {
                AC_SetLoggingStatus($ac, $vid, true);
                AC_SetAggregationType($ac, $vid, 0);
                $changed = true;
            }
        }

        if ($changed) {
            IPS_ApplyChanges($ac);
        }
    }


    private function CsvAppend(string $file, array $header, array $row): void
    {
        if (!$this->ReadPropertyBoolean('EnPICsv')) {
            return;
        }

        $dir = $this->EnPIDir();

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $path = $dir . 'KMON_' . $this->InstanceID . '_' . $file;
        $new = !is_file($path);
        $fh = @fopen($path, 'a');

        if (!$fh) {
            IPS_LogMessage('KompressorMonitor', 'EnPI-Datei nicht schreibbar: ' . $path);
            return;
        }

        if ($new) {
            fwrite($fh, "\xEF\xBB\xBF" . implode(';', $header) . "\r\n");
        }

        fwrite($fh, implode(';', $row) . "\r\n");
        fclose($fh);
    }


    private function LogEvent(string $event, string $detail): void
    {
        $ts = date('Y-m-d H:i:s', $this->Now());

        $this->CsvAppend(
            'EnPI_Protokoll.csv',
            ['Zeitpunkt', 'Ereignis', 'Details'],
            [$ts, $event, str_replace([';', "\r", "\n"], [',', ' ', ' '], $detail)]
        );

        $events = json_decode($this->ReadAttributeString('EnPIEvents'), true);
        $events = is_array($events) ? $events : [];
        $events[] = [$ts, $event, mb_substr($detail, 0, 240)];
        $this->WriteAttributeString('EnPIEvents', json_encode(array_slice($events, -50), JSON_UNESCAPED_UNICODE));
    }


    /** EnPI-relevante Einstellungen versionieren (Nachvollziehbarkeit) */
    private function LogConfigChange(): void
    {
        $cfg = [];

        foreach (['EnPIModel', 'EnPIVars', 'MinCoverage', 'ShiftStart', 'StationEnergySource',
            'MeasVolumeVar', 'MeasFlowVar', 'AmbientTempVar', 'StEnergyVar', 'StVolumeVar', 'StFlowVar'] as $p) {
            $cfg[$p] = $this->ReadPropertyInteger($p);
        }

        foreach (['MinR2', 'MaxCV', 'PressureTolerance'] as $p) {
            $cfg[$p] = $this->ReadPropertyFloat($p);
        }

        $cfg['BaselineStart'] = $this->DateProp('BaselineStart');
        $cfg['BaselineEnd'] = $this->DateProp('BaselineEnd');
        $cfg['Compressors'] = array_map(static function ($c) {
            return [$c['name'], $c['energy'], $c['power'], $c['flow']];
        }, $this->Compressors());

        $json = json_encode($cfg, JSON_UNESCAPED_UNICODE);
        $hash = md5($json);
        $old = $this->ReadAttributeString('EnPIConfigHash');

        if ($hash !== $old) {
            $this->LogEvent($old === '' ? 'Konfiguration angelegt' : 'Konfiguration geändert', $json);
            $this->WriteAttributeString('EnPIConfigHash', $hash);
        }
    }


    // ============================================
    // 18. ENPI-BERICHT (FULLHD, Hochformat-Fallback)
    // ============================================

    private function RenderEnPI(array $days, int $now, float $price, string $fontCss, ?float $pMonth): string
    {
        $bl = $this->Baseline();
        $ev = $this->EvalAll($days, $bl);
        $months = self::MonthAgg($ev);
        $cusum = self::Cusum($ev);
        $static = $this->StaticFactorIssues($bl, $ev);
        $nValid = count(array_filter($ev, static function ($e) { return !empty($e['valid']); }));

        $lastKey = $ev ? substr((string)array_key_last($ev), 0, 7) : date('Y-m', $now);
        $cur = $months[$lastKey] ?? null;

        $css = self::BaseCss() . <<<'CSS'
<style>
.kc.enpi { grid-template-rows: auto minmax(0, 1fr) calc(500 * var(--u)) auto; }
.kc-etop {
    display: grid;
    grid-template-columns: minmax(0, 0.92fr) minmax(0, 1.08fr) minmax(0, 1.05fr) minmax(0, 1fr);
    gap: calc(12 * var(--u)); min-height: 0;
}
.kc-ebottom { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr); gap: calc(12 * var(--u)); min-height: 0; }
.kc-formula {
    font-weight: 700; font-size: calc(15 * var(--u)); background: #eef4fb;
    border-radius: calc(10 * var(--u)); padding: calc(8 * var(--u)) calc(12 * var(--u));
    margin-bottom: calc(10 * var(--u)); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    font-variant-numeric: tabular-nums;
}
.kc-kv { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: calc(5 * var(--u)) calc(12 * var(--u)); font-size: calc(12.5 * var(--u)); margin: 0; }
.kc-kv dt { white-space: nowrap; }
.kc-kv dd { margin: 0; text-align: right; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-variant-numeric: tabular-nums; }
.kc-issues { margin-top: auto; display: flex; flex-direction: column; gap: calc(5 * var(--u)); padding-top: calc(8 * var(--u)); }
.kc-issue {
    font-size: calc(11.5 * var(--u)); border-radius: calc(8 * var(--u)); padding: calc(5 * var(--u)) calc(9 * var(--u));
    color: #92400e; background: #fef3c7; line-height: 1.3;
    display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
}
.kc-issue.bad { color: #b91c1c; background: #fee2e2; }
.kc-issue.ok { color: #166534; background: #dcfce7; }
.kc-issue.info { color: #1d4ed8; background: #dbeafe; }
.kc-pair.three { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.kc-chartnote { font-size: calc(11 * var(--u)); display: flex; justify-content: space-between; margin-top: calc(2 * var(--u)); }
@container kcwrap (orientation: portrait) and (max-width: 1199px) {
    .kc-etop, .kc-ebottom { display: grid; grid-template-columns: minmax(0, 1fr); gap: 10px; }
    .kc-issue { -webkit-line-clamp: unset; display: block; }
    .kc-formula { white-space: normal; }
}
</style>
CSS;

        // ========== Kopf ==========

        $blPill = $bl === null
            ? '<span class="kc-pill warn">Keine EnB festgeschrieben</span>'
            : '<span class="kc-pill blue" title="' . self::E(self::ModelFormula($bl)) . '">' . self::E($bl['id']) . '</span>'
                . '<span class="kc-pill ' . ($static ? 'warn' : 'good') . '">Statische Faktoren: ' . ($static ? 'prüfen' : 'unverändert') . '</span>';

        $html = $fontCss . $css . '<div class="kc-wrap"><div class="kc enpi">'
            . '<header class="kc-head">'
            . '<div class="kc-title">' . self::E($this->ReadPropertyString('Title')) . ' · EnPI</div>'
            . '<div class="kc-shiftinfo">ISO 50001 / ISO 50006 · EnPI-Grenze Druckluftstation · Bezug Produktionstag</div>'
            . '<div class="kc-right"><span class="kc-stand">Stand ' . date('d.m.Y H:i', $now) . ' · '
                . $nValid . ' gültige Tage</span>' . $blPill . '</div>'
            . '</header>';

        // ========== Obere Reihe ==========

        $html .= '<div class="kc-etop">';

        // --- A: EnPI aktueller Monat ---

        $idx = $cur['idx'] ?? null;
        $idxColor = $idx === null ? '' : ($idx <= 1.0 ? '#16a34a' : ($idx <= 1.03 ? '#d97706' : '#dc2626'));
        $idxSub = $idx === null
            ? ($bl === null ? 'Index erst nach Festschreiben der EnB' : 'noch kein bewertbarer Tag')
            : (($idx <= 1 ? self::N(100 * (1 - $idx), 1) . ' % besser' : self::N(100 * ($idx - 1), 1) . ' % schlechter') . ' als die normalisierte EnB');
        $lastCum = $cusum ? end($cusum)[1] : null;

        $html .= '<section class="kc-card">'
            . '<div class="kc-h">EnPI · ' . self::E(self::MonthLabel(strtotime($lastKey . '-01'))) . ' <span>'
                . ($cur ? $cur['nEval'] . ' von ' . $cur['n'] . ' Tagen bewertet' : '') . '</span></div>'
            . '<div class="kc-label">EnPI-Index (Ist ÷ EnB normalisiert)</div>'
            . '<div class="kc-big" style="color:' . $idxColor . '">' . self::O($idx, 3) . '</div>'
            . '<div class="kc-bigsub">' . self::E($idxSub) . '</div>'
            . '<div class="kc-pair">'
                . '<div><div class="kc-label">Energie Ist (bewertete Tage)</div><div class="kc-num">' . self::O(($cur['eExp'] ?? 0) > 0 ? $cur['eKwh'] : null, 0)
                    . (($cur['eExp'] ?? 0) > 0 ? '<small>kWh</small>' : '') . '</div></div>'
                . '<div><div class="kc-label">Energie erwartet (EnB)</div><div class="kc-num">' . self::O(($cur['eExp'] ?? 0) > 0 ? $cur['eExp'] : null, 0)
                    . (($cur['eExp'] ?? 0) > 0 ? '<small>kWh</small>' : '') . '</div></div>'
                . '<div><div class="kc-label">kWh/m³ Ist</div><div class="kc-num" style="color:' . self::SpecColor($cur['spec'] ?? null) . '">'
                    . self::O($cur['spec'] ?? null, 4) . '</div></div>'
                . '<div><div class="kc-label">kWh/m³ EnB normalisiert</div><div class="kc-num">' . self::O($cur['specN'] ?? null, 4) . '</div></div>'
                . '<div><div class="kc-label">Einsparung Monat</div><div class="kc-num">' . self::O($cur['sav'] ?? null, 0)
                    . (($cur['sav'] ?? null) !== null ? '<small>kWh · ' . self::N($cur['sav'] * $price, 0) . ' €</small>' : '') . '</div></div>'
                . '<div><div class="kc-label">Σ seit EnB (CUSUM)</div><div class="kc-num">' . self::O($lastCum, 0)
                    . ($lastCum !== null ? '<small>kWh</small>' : '') . '</div></div>'
                . '<div><div class="kc-label">Gültige / bewertete Tage</div><div class="kc-num">' . ($cur ? $cur['nValid'] . ' / ' . $cur['nEval'] : '–')
                    . '<small>von ' . ($cur['n'] ?? 0) . '</small></div></div>'
                . '<div><div class="kc-label">außerhalb Modellbereich</div><div class="kc-num"' . (($cur['outside'] ?? 0) > 0 ? ' style="color:#d97706"' : '') . '>'
                    . ($cur['outside'] ?? 0) . '<small>Tage</small></div></div>'
            . '</div></section>';

        // --- B: Energetische Ausgangsbasis ---

        $html .= '<section class="kc-card"><div class="kc-h">Energetische Ausgangsbasis (EnB) <span>'
            . ($bl ? 'festgeschrieben ' . date('d.m.Y H:i', (int)$bl['created']) : 'nicht festgelegt') . '</span></div>';

        if ($bl === null) {

            $html .= '<div class="kc-formula">Tageswerte werden gesammelt</div>'
                . '<dl class="kc-kv">'
                . '<dt>Gültige Tage</dt><dd>' . $nValid . ' von ' . count($ev) . '</dd>'
                . '<dt>Erster Tag</dt><dd>' . ($ev ? date('d.m.Y', strtotime((string)array_key_first($ev))) : '–') . '</dd>'
                . '<dt>Modell (Formular)</dt><dd>' . ($this->ReadPropertyInteger('EnPIModel') === 1
                    ? 'Regression ' . implode(', ', $this->EnPIVarNames()) : 'Verhältnis kWh/m³') . '</dd>'
                . '</dl><div class="kc-issues">'
                . '<div class="kc-issue info">1. EnB-Zeitraum im Formular wählen (repräsentativ, möglichst 12 Monate).</div>'
                . '<div class="kc-issue info">2. „EnB berechnen“ → Gütekriterien prüfen → „EnB festschreiben“.</div>'
                . '</div></section>';

        } else {

            $tTxt = [];
            foreach (array_merge(['a'], $bl['vars']) as $i => $nm) {
                if ($bl['model'] === 'regression') {
                    $tTxt[] = $nm . ' ' . self::O($bl['t'][$i] ?? null, 1);
                }
            }

            $rangeTxt = isset($bl['range']['V'])
                ? self::N($bl['range']['V'][0], 0) . ' – ' . self::N($bl['range']['V'][1], 0) . ' m³/Tag'
                : '–';

            $html .= '<div class="kc-formula" title="' . self::E(self::ModelFormula($bl)) . '">' . self::E(self::ModelFormula($bl)) . '</div>'
                . '<dl class="kc-kv">'
                . '<dt>Zeitraum</dt><dd>' . date('d.m.Y', strtotime($bl['start'])) . ' – ' . date('d.m.Y', strtotime($bl['end'])) . '</dd>'
                . '<dt>Gültige Tage</dt><dd>' . $bl['n'] . ' von ' . $bl['nAll'] . ' (Abdeckung ≥ ' . (int)$bl['minCoverage'] . ' %)</dd>'
                . '<dt>R² · CV(RMSE)</dt><dd>' . self::O($bl['r2'], 3) . ' · ' . self::O($bl['cv'], 1) . ' %</dd>'
                . ($tTxt ? '<dt>t-Werte</dt><dd>' . self::E(implode(' · ', $tTxt)) . '</dd>' : '')
                . '<dt>Gültigkeitsbereich V</dt><dd>' . $rangeTxt . '</dd>'
                . '<dt>Ø Netzdruck EnB / aktuell</dt><dd>' . self::O($bl['pAvg'], 2) . ' / ' . self::O($pMonth, 2) . ' bar</dd>'
                . '<dt>Quellen</dt><dd title="' . self::E($bl['srcE'] . ' / ' . $bl['srcV']) . '">' . self::E($bl['srcE'] . ' / ' . $bl['srcV']) . '</dd>'
                . '</dl><div class="kc-issues">';

            foreach (array_slice($static, 0, 2) as $i) {
                $html .= '<div class="kc-issue" title="' . self::E($i) . '">' . self::E($i) . '</div>';
            }

            foreach (array_slice($bl['hints'] ?? [], 0, $static ? 0 : 1) as $h) {
                $html .= '<div class="kc-issue info" title="' . self::E($h) . '">' . self::E($h) . '</div>';
            }

            if (!$static) {
                $html .= '<div class="kc-issue ok">Gütekriterien erfüllt (R² ≥ ' . self::N($bl['minR2'], 2)
                    . ', CV ≤ ' . self::N($bl['maxCV'], 0) . ' %) · statische Faktoren unverändert</div>';
            }

            $html .= '</div></section>';
        }

        // --- C: Streudiagramm E über V ---

        $html .= $this->EnPIScatter($ev, $bl);

        // --- D: CUSUM ---

        $html .= self::EnPICusum($cusum, $price);

        $html .= '</div>'; // kc-etop

        // ========== Untere Reihe ==========

        $html .= '<div class="kc-ebottom">';

        // --- Tage ---

        $nRows = max(5, min(31, $this->ReadPropertyInteger('ReportDays')));
        $rows = array_slice(array_reverse($ev), 0, $nRows);
        $rh = number_format(min(30.0, 410.0 / ($nRows + 2)), 1, '.', '');
        $wd = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];

        $html .= '<section class="kc-card kc-tablecard">'
            . '<div class="kc-h">Tageswerte · letzte ' . $nRows . ' Produktionstage <span>Index &lt; 1 = besser als EnB · grau = nicht bewertbar</span></div>'
            . '<div class="kc-tablewrap"><table class="kc-table" style="--rh:' . $rh . ';--fs:12.5">'
            . '<colgroup><col>' . self::Cols([74, 74, 62, 58, 70, 82, 62, 86, 72, 22]) . '</colgroup>'
            . '<thead><tr><th class="l">Tag</th><th>E kWh</th><th>V m³</th><th>Ø p bar</th><th>Ø T °C</th><th>kWh/m³</th>'
            . '<th>E erw. kWh</th><th>Index</th><th>Einsp. kWh</th><th>Abdeck.</th><th></th></tr></thead><tbody>';

        foreach ($rows as $e) {

            $ts = strtotime($e['d']);
            $na = empty($e['valid']) ? ' na' : '';
            $title = trim(($e['flags'] ?? '') . (!empty($e['outside']) ? ' · außerhalb Modellbereich' : '') . ' · ' . ($e['src'] ?? ''), ' ·');
            $dot = empty($e['valid'])
                ? self::Dot('warn', 'ungültig: ' . $title)
                : ($e['phase'] === 'report' ? (!empty($e['outside']) ? self::Dot('warn', $title) : self::Dot('good', 'bewertet ' . $title))
                    : self::Dot('blue', ($e['phase'] === 'base' ? 'EnB-Zeitraum ' : 'vor EnB ') . $title));
            $ic = $e['idx'] === null ? '' : ($e['idx'] <= 1 ? '#16a34a' : ($e['idx'] <= 1.03 ? '#d97706' : '#dc2626'));

            $html .= '<tr title="' . self::E($title) . '">'
                . '<td class="l"><strong>' . $wd[(int)date('w', $ts)] . '</strong> ' . date('d.m.y', $ts) . '</td>'
                . '<td class="em' . $na . '">' . self::N($e['kwh'], 0) . '</td>'
                . '<td class="' . $na . '">' . self::N($e['m3'], 0) . '</td>'
                . '<td class="' . $na . '">' . self::O($e['p'] ?? null, 2) . '</td>'
                . '<td class="' . $na . '">' . self::O($e['amb'] ?? null, 1) . '</td>'
                . '<td class="em' . $na . '" style="color:' . ($na ? '' : self::SpecColor($e['spec'])) . '">' . self::O($e['spec'], 4) . '</td>'
                . '<td>' . self::O($e['exp'], 0) . '</td>'
                . '<td class="em" style="color:' . $ic . '">' . self::O($e['idx'], 3) . '</td>'
                . '<td>' . self::O($e['sav'], 0) . '</td>'
                . '<td class="' . $na . '">' . self::N(100 * (float)($e['cov'] ?? 0), 0) . ' %</td>'
                . '<td class="c">' . $dot . '</td></tr>';
        }

        if (!$rows) {
            $html .= '<tr><td class="l" colspan="11">Noch kein Produktionstag abgeschlossen (Tagesabschluss nach der Nachtschicht).</td></tr>';
        }

        $html .= '</tbody></table></div></section>';

        // --- Monate ---

        $mRows = array_slice(array_reverse($months), 0, 12);
        $rhM = number_format(min(30.0, 360.0 / (count($mRows) + 2)), 1, '.', '');

        $html .= '<section class="kc-card kc-tablecard">'
            . '<div class="kc-h">Monate <span>Index über bewertete Tage · ' . self::Dot('good', 'Berichtszeitraum') . ' bewertet '
                . self::Dot('blue', 'EnB') . ' EnB</span></div>'
            . '<div class="kc-tablewrap"><table class="kc-table" style="--rh:' . $rhM . ';--fs:12.5">'
            . '<colgroup><col>' . self::Cols([72, 78, 68, 60, 86, 56, 60, 22]) . '</colgroup>'
            . '<thead><tr><th class="l">Monat</th><th>E kWh</th><th>V m³</th><th>kWh/m³</th><th>Index</th><th>Einsp. kWh</th>'
            . '<th>€</th><th>Tage</th><th></th></tr></thead><tbody>';

        foreach ($mRows as $m) {

            $ts = strtotime($m['key'] . '-01');
            $ic = $m['idx'] === null ? '' : ($m['idx'] <= 1 ? '#16a34a' : ($m['idx'] <= 1.03 ? '#d97706' : '#dc2626'));
            $rep = $m['phase'] === 'report';

            $html .= '<tr>'
                . '<td class="l">' . self::E(self::MonthLabel($ts)) . '</td>'
                . '<td class="em">' . self::N($m['kwh'], 0) . '</td>'
                . '<td>' . self::N($m['m3'], 0) . '</td>'
                . '<td class="em" style="color:' . self::SpecColor($m['spec']) . '">' . self::O($m['spec'], 4) . '</td>'
                . '<td class="em" style="color:' . $ic . '">' . self::O($m['idx'], 3) . '</td>'
                . '<td>' . self::O($rep ? $m['sav'] : null, 0) . '</td>'
                . '<td>' . self::O($rep && $m['sav'] !== null ? $m['sav'] * $price : null, 0) . '</td>'
                . '<td>' . $m['nEval'] . '/' . $m['n'] . '</td>'
                . '<td class="c">' . ($rep ? self::Dot('good', 'Berichtszeitraum') : self::Dot('blue', 'EnB / vor EnB')) . '</td></tr>';
        }

        if (!$mRows) {
            $html .= '<tr><td class="l" colspan="9">Noch keine Daten.</td></tr>';
        }

        $html .= '</tbody></table></div></section>';

        $html .= '</div>'; // kc-ebottom

        // ========== Fuß ==========

        $events = json_decode($this->ReadAttributeString('EnPIEvents'), true) ?: [];
        $lastEv = end($events);

        $html .= '<footer class="kc-foot">'
            . 'Normalisierung: E erw. = EnB-Modell mit den relevanten Variablen des Tages · Index = E ÷ E erw. · Einsparung = E erw. − E'
            . ' · gültig: 3 Schichten, Abdeckung ≥ ' . $this->ReadPropertyInteger('MinCoverage') . ' %, kein Zählersprung'
            . ' · Journal: enpi/KMON_' . $this->InstanceID . '_EnPI_Tage.csv'
            . ($lastEv ? ' · letztes Ereignis ' . self::E($lastEv[0] . ' ' . $lastEv[1]) : '')
            . '</footer>';

        return $html . '</div></div>';
    }


    /** Streudiagramm Tagesenergie über Liefermenge mit EnB-Modell */
    private function EnPIScatter(array $ev, ?array $bl): string
    {
        $pts = array_values(array_filter($ev, static function ($e) {
            return !empty($e['valid']) && $e['m3'] > 0;
        }));

        $head = '<section class="kc-card kc-chartcard"><div class="kc-h">E über V je Tag <span>';

        if (count($pts) < 3) {
            return $head . 'zu wenige gültige Tage</span></div><div class="kc-chart"></div></section>';
        }

        $xs = array_column($pts, 'm3');
        $ys = array_column($pts, 'kwh');
        $x0 = 0.0;
        $x1 = max($xs) * 1.05;
        $y0 = 0.0;
        $y1 = max($ys) * 1.08;

        $groups = ['pre' => '', 'base' => '', 'report' => ''];

        foreach ($pts as $e) {
            $x = 1000.0 * ($e['m3'] - $x0) / max(1e-9, $x1 - $x0);
            $y = 300.0 - 300.0 * ($e['kwh'] - $y0) / max(1e-9, $y1 - $y0);
            $groups[$e['phase']] .= 'M' . number_format($x, 1, '.', '') . ' ' . number_format($y, 1, '.', '') . 'h0.01';
        }

        $line = '';

        if ($bl !== null) {

            $mk = function (float $v) use ($bl): float {
                $day = ['m3' => $v, 'amb' => $bl['mean']['T'] ?? null, 'p' => $bl['mean']['p'] ?? null];
                return (float)self::Predict($bl, $day);
            };

            [$lo, $hi] = $bl['range']['V'];
            $pl = [];

            foreach ([$x0, $lo, $hi, $x1] as $i => $v) {
                $pl[] = number_format(1000.0 * ($v - $x0) / ($x1 - $x0), 1, '.', '') . ','
                    . number_format(300.0 - 300.0 * max(0.0, min($y1, $mk($v)) - $y0) / ($y1 - $y0), 1, '.', '');
            }

            $line = '<polyline points="' . $pl[0] . ' ' . $pl[1] . '" fill="none" stroke="#94a3b8" stroke-width="1.5" stroke-dasharray="3 4" vector-effect="non-scaling-stroke"/>'
                . '<polyline points="' . $pl[1] . ' ' . $pl[2] . '" fill="none" stroke="#54575A" stroke-width="2" vector-effect="non-scaling-stroke"/>'
                . '<polyline points="' . $pl[2] . ' ' . $pl[3] . '" fill="none" stroke="#94a3b8" stroke-width="1.5" stroke-dasharray="3 4" vector-effect="non-scaling-stroke"/>';
        }

        $dot = static function (string $d, string $color): string {
            return $d === '' ? '' : '<path d="' . $d . '" stroke="' . $color . '" stroke-width="7" stroke-linecap="round" vector-effect="non-scaling-stroke" opacity="0.8"/>';
        };

        $svg = '<svg viewBox="0 0 1000 300" preserveAspectRatio="none">'
            . '<line x1="0" y1="299.5" x2="1000" y2="299.5" stroke="#cbd5e1" stroke-width="1" vector-effect="non-scaling-stroke"/>'
            . '<line x1="0.5" y1="0" x2="0.5" y2="300" stroke="#cbd5e1" stroke-width="1" vector-effect="non-scaling-stroke"/>'
            . '<line x1="0" y1="150" x2="1000" y2="150" stroke="#f1f5f9" stroke-width="1" vector-effect="non-scaling-stroke"/>'
            . $dot($groups['pre'], '#cbd5e1') . $dot($groups['base'], '#93c5fd') . $line . $dot($groups['report'], '#16a34a')
            . '</svg>';

        return $head . 'y 0–' . self::N($y1, 0) . ' kWh · x 0–' . self::N($x1, 0) . ' m³</span></div>'
            . '<div class="kc-chart">' . $svg . '</div>'
            . '<div class="kc-legend">'
                . '<span><i style="background:#93c5fd"></i>EnB-Zeitraum</span>'
                . '<span><i style="background:#16a34a"></i>Berichtszeitraum</span>'
                . ($bl !== null ? '<span><i style="background:#54575A"></i>EnB-Modell</span>' : '')
                . '<span><i style="background:#cbd5e1"></i>vor EnB</span>'
            . '</div></section>';
    }


    /** kumulierte Einsparung seit Ende des EnB-Zeitraums */
    private static function EnPICusum(array $series, float $price): string
    {
        $head = '<section class="kc-card kc-chartcard"><div class="kc-h">CUSUM · kumulierte Einsparung <span>';

        if (count($series) < 2) {
            return $head . 'ab dem 2. Tag nach EnB-Ende</span></div><div class="kc-chart"></div></section>';
        }

        $vals = array_column($series, 1);
        $lo = min(0.0, min($vals));
        $hi = max(0.0, max($vals));
        $pad = max(1.0, 0.08 * ($hi - $lo));
        $lo -= $pad;
        $hi += $pad;
        $n = count($series);

        $pts = [];

        foreach ($series as $i => $s) {
            $pts[] = number_format(1000.0 * $i / ($n - 1), 1, '.', '') . ','
                . number_format(300.0 - 300.0 * ($s[1] - $lo) / ($hi - $lo), 1, '.', '');
        }

        $zero = number_format(300.0 - 300.0 * (0 - $lo) / ($hi - $lo), 1, '.', '');
        $last = end($vals);
        $color = $last >= 0 ? '#16a34a' : '#dc2626';

        $svg = '<svg viewBox="0 0 1000 300" preserveAspectRatio="none">'
            . '<line x1="0" y1="' . $zero . '" x2="1000" y2="' . $zero . '" stroke="#94a3b8" stroke-width="1" vector-effect="non-scaling-stroke"/>'
            . '<polygon points="0,' . $zero . ' ' . implode(' ', $pts) . ' 1000,' . $zero . '" fill="' . $color . '" fill-opacity="0.08"/>'
            . '<polyline points="' . implode(' ', $pts) . '" fill="none" stroke="' . $color . '" stroke-width="2" vector-effect="non-scaling-stroke" stroke-linejoin="round"/>'
            . '</svg>';

        return $head . self::N($last, 0) . ' kWh · ' . self::N($last * $price, 0) . ' €</span></div>'
            . '<div class="kc-chart">' . $svg . '</div>'
            . '<div class="kc-chartnote"><span>' . date('d.m.y', strtotime($series[0][0])) . '</span><span>steigend = Einsparung, fallend = Mehrverbrauch</span><span>'
                . date('d.m.y', strtotime(end($series)[0])) . '</span></div>'
            . '</section>';
    }
}
