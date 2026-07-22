<?php

declare(strict_types=1);

/**
 * SpoolmanSync für Creality K2 / K2 Pro (CFS)
 *
 * Pollt den K2-WebSocket (ws://IP:9999, nur get-Requests), ermittelt den
 * Verbrauchszuwachs (usedMaterialLength, mm) pro aktivem CFS-Slot und bucht
 * ihn nach Spoolman:  PUT /api/v1/spool/{id}/use  {"use_length": mm}
 *
 * Slot -> Spool-Zuordnung über Spoolman extra.active_tray
 * (Schlüssel: <printer-ip>-cfs_box_<box>_slot_<slot>_filament bzw. cfs_external).
 *
 * Web-Dashboard unter /hook/spoolman<InstanzID>: Druckerstatus, Live-Kamera
 * (WebRTC), Slot-Zuordnung, Restmengen-Warnung, Archivieren, Buchungs-Log.
 */
class SpoolmanSync extends IPSModule
{
    private const WEBHOOK_GUID = '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}';

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('PrinterIP', '192.168.1.100');
        $this->RegisterPropertyInteger('WSPort', 9999);
        $this->RegisterPropertyString('SpoolmanURL', 'http://192.168.1.101:8000');
        $this->RegisterPropertyInteger('PollInterval', 120);
        $this->RegisterPropertyFloat('MinMM', 5.0);
        $this->RegisterPropertyFloat('FreshMaxMM', 2000.0);
        $this->RegisterPropertyInteger('LowG', 150);
        $this->RegisterPropertyInteger('CritG', 50);
        $this->RegisterPropertyInteger('UIRefresh', 15);

        $this->RegisterVariableBoolean('EnableBooking', 'Buchung aktiv (LIVE)', '~Switch', 10);
        $this->EnableAction('EnableBooking');
        $this->RegisterVariableBoolean('StrictMaterial', 'Material-Check streng', '~Switch', 20);
        $this->EnableAction('StrictMaterial');
        $this->RegisterVariableString('Status', 'Status', '', 30);
        $this->RegisterVariableString('Log', 'Buchungs-Log', '', 40);
        $this->RegisterVariableString('LiveSnapshot', 'Live-Snapshot', '', 50);

        $this->RegisterAttributeString('LastPrintId', '');
        $this->RegisterAttributeFloat('BookedMm', 0.0);
        $this->RegisterAttributeString('SlotKey', '');
        $this->RegisterAttributeString('LastWarn', '');
        $this->RegisterAttributeBoolean('Initialized', false);

        $this->RegisterTimer('Poll', 0, 'SPSYNC_Poll($_IPS[\'TARGET\']);');

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        if (!$this->ReadAttributeBoolean('Initialized')) {
            $this->SetValue('StrictMaterial', true);
            $this->WriteAttributeBoolean('Initialized', true);
        }
        @IPS_SetHidden($this->GetIDForIdent('LiveSnapshot'), true);

        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->RegisterHook('/hook/spoolman' . $this->InstanceID);
        }
        $this->SetTimerInterval('Poll', max(10, $this->ReadPropertyInteger('PollInterval')) * 1000);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message == IPS_KERNELSTARTED) {
            $this->RegisterHook('/hook/spoolman' . $this->InstanceID);
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'EnableBooking':
            case 'StrictMaterial':
                $this->SetValue($Ident, (bool) $Value);
                break;
            default:
                throw new Exception('Invalid ident: ' . $Ident);
        }
    }

    public function GetConfigurationForm()
    {
        $form = @file_get_contents(__DIR__ . '/form.json');
        if ($form === false) {
            return '{}';
        }
        return str_replace('%HOOK%', '/hook/spoolman' . $this->InstanceID, $form);
    }

    /* =====================================================================
       Poll: K2 abfragen, Snapshot ablegen, Verbrauchs-Delta buchen
       ===================================================================== */
    public function Poll()
    {
        $ip       = $this->ReadPropertyString('PrinterIP');
        $port     = $this->ReadPropertyInteger('WSPort');
        $minMm    = $this->ReadPropertyFloat('MinMM');
        $freshMax = $this->ReadPropertyFloat('FreshMaxMM');
        $live     = (bool) $this->GetValue('EnableBooking');
        $strict   = (bool) $this->GetValue('StrictMaterial');

        $f = $this->WsFetch($ip, $port, 4.0);
        if (!$f['ok']) {
            $this->SetValue('Status', 'WS-Fehler: ' . $f['err'] . ' @ ' . date('H:i:s'));
            return;
        }
        $d        = $f['data'];
        $state    = isset($d['state']) ? intval($d['state']) : -1;
        $printId  = isset($d['printId']) ? strval($d['printId']) : '';
        $used     = isset($d['usedMaterialLength']) ? floatval($d['usedMaterialLength']) : 0.0;
        $progress = isset($d['printProgress']) ? intval($d['printProgress']) : -1;
        $file     = isset($d['printFileName']) ? basename(strval($d['printFileName'])) : '';
        $boxs     = isset($d['boxsInfo']) ? $d['boxsInfo'] : null;
        $active   = $this->ActiveSlot($boxs);
        $isPrinting = ($state === 1);
        $errcode  = isset($d['err']['errcode']) ? intval($d['err']['errcode']) : 0;

        $label = 'idle';
        if ($errcode != 0) {
            $label = 'error';
        } elseif ($file !== '') {
            if ($progress >= 100)   $label = 'completed';
            elseif ($state === 5)   $label = 'paused';
            elseif ($state === 4)   $label = 'stopped';
            elseif ($state === 1)   $label = 'printing';
            elseif ($state === 0)   $label = 'processing';
        }

        /* Live-Snapshot + Material-Map pro Slot */
        $slots = [];
        $physMat = [];
        if (is_array($boxs) && isset($boxs['materialBoxs'])) {
            foreach ($boxs['materialBoxs'] as $box) {
                $isExt = (isset($box['type']) && $box['type'] == 1);
                foreach (($box['materials'] ?? []) as $mat) {
                    $key = $isExt ? 'cfs_external' : ('cfs_box_' . $box['id'] . '_slot_' . $mat['id']);
                    $physMat[$key] = $mat['type'] ?? '';
                    $slots[] = [
                        'key' => $key, 'box' => $box['id'], 'slot' => $mat['id'], 'ext' => $isExt,
                        'material' => $mat['type'] ?? '', 'name' => $mat['name'] ?? '', 'color' => $mat['color'] ?? '',
                        'rfid' => $mat['rfid'] ?? '', 'percent' => isset($mat['percent']) ? $mat['percent'] : null,
                        'selected' => !empty($mat['selected'])
                    ];
                }
            }
        }
        $nz = function ($k) use ($d) {
            return isset($d[$k]) && is_numeric($d[$k]) ? round(floatval($d[$k]), 1) : null;
        };
        $this->SetValue('LiveSnapshot', json_encode([
            'ts' => time(), 'state' => $state, 'label' => $label, 'progress' => $progress, 'file' => $file,
            'printing' => $isPrinting, 'activeKey' => $active ? $active['key'] : '', 'used' => round($used),
            'layer' => $d['layer'] ?? null, 'totalLayer' => $d['TotalLayer'] ?? null,
            'jobTime' => $d['printJobTime'] ?? null, 'leftTime' => $d['printLeftTime'] ?? null,
            'nozzle' => $nz('nozzleTemp'), 'nozzleTarget' => $d['targetNozzleTemp'] ?? null,
            'bed' => $nz('bedTemp0'), 'bedTarget' => $d['targetBedTemp0'] ?? null,
            'box' => $d['boxTemp'] ?? null, 'boxTarget' => $d['targetBoxTemp'] ?? null,
            'flow' => $nz('realTimeFlow'), 'speed' => $nz('realTimeSpeed'),
            'feedPct' => $d['curFeedratePct'] ?? null, 'errcode' => $errcode,
            'hostname' => $d['hostname'] ?? '', 'model' => $d['model'] ?? '',
            'cfsConnect' => $d['cfsConnect'] ?? null,
            'slots' => $slots
        ]));

        $lastPrintId = $this->ReadAttributeString('LastPrintId');
        $booked      = $this->ReadAttributeFloat('BookedMm');
        $curSlot     = $this->ReadAttributeString('SlotKey');

        /* Neuer Druck: Zähler-Basis bestimmen.
           usedMaterialLength zählt echte Extrusion inkl. Start-Spülung, daher
           Basis 0 bei frischem Druck. Konservativ (Basis = used) bei Erst-
           aktivierung oder wenn der Zähler schon weit fortgeschritten ist. */
        if ($printId !== '' && $printId !== $lastPrintId) {
            $firstEver  = ($lastPrintId === '');
            $suspicious = ($used > $freshMax);
            if ($firstEver || $suspicious) {
                $base = $used;
                $why  = $firstEver ? 'Erstaktivierung, keine Rückwirkung'
                                   : 'Zähler schon bei ' . round($used) . 'mm - konservativ, keine Doppelbuchung';
            } else {
                $base = 0.0;
                $why  = 'frischer Zähler - Startspülung wird mitgebucht';
            }
            $this->LogMsg("Neuer Druck: '$file' (printId $printId). Basis=" . round($base) . 'mm bei used=' . round($used) . "mm ($why). Slot=" . ($active ? $active['key'] : '-'));
            $this->WriteAttributeString('LastPrintId', $printId);
            $booked = $base;
            $this->WriteAttributeFloat('BookedMm', $base);
            $curSlot = $active ? $active['key'] : '';
            $this->WriteAttributeString('SlotKey', $curSlot);
        }

        if ($isPrinting && $active !== null) {
            if ($curSlot === '') {
                $curSlot = $active['key'];
                $this->WriteAttributeString('SlotKey', $curSlot);
            }
            $delta = $used - $booked;
            if ($active['key'] !== $curSlot) {
                if ($delta < $minMm || $this->BookDelta($curSlot, $delta, $physMat, $live, $strict)) {
                    $booked = $used;
                    $this->WriteAttributeFloat('BookedMm', $used);
                    $curSlot = $active['key'];
                    $this->WriteAttributeString('SlotKey', $curSlot);
                    $this->LogMsg("Slot-Wechsel -> $curSlot");
                }
            } else {
                if ($delta >= $minMm && $this->BookDelta($curSlot, $delta, $physMat, $live, $strict)) {
                    $booked = $used;
                    $this->WriteAttributeFloat('BookedMm', $used);
                }
            }
        } elseif (!$isPrinting) {
            $delta = $used - $booked;
            if ($curSlot !== '' && $delta >= $minMm && $this->BookDelta($curSlot, $delta, $physMat, $live, $strict)) {
                $booked = $used;
                $this->WriteAttributeFloat('BookedMm', $used);
            }
        }

        $slotTxt = $active ? ($active['key'] . ' ' . $active['material']) : '-';
        $this->SetValue('Status', '[' . ($live ? 'LIVE' : 'TEST') . ($strict ? '/STRICT' : '') . '] '
            . date('H:i:s') . " $label prog={$progress}% used=" . round($used) . "mm slot=$slotTxt booked=" . round($booked) . "mm file=$file");
    }

    /* =====================================================================
       Buchungslogik
       true  = gebucht ODER bewusst übersprungen (Zähler darf weiter)
       false = Fehler/Konflikt -> Betrag bleibt offen und wird nachgeholt
       ===================================================================== */
    private function BookDelta(string $slotKey, float $deltaMm, array $physMat, bool $live, bool $strict): bool
    {
        $base = $this->ApiBase();
        if ($slotKey === '') {
            $this->LogMsg('Kein aktiver Slot - ' . round($deltaMm, 1) . 'mm nicht gebucht.');
            return true;
        }
        $find = $this->FindSpool($slotKey);
        if (!$find['ok']) {
            $this->LogMsg('Spoolman nicht erreichbar (' . $find['err'] . ') - ' . round($deltaMm, 1) . 'mm wird nachgeholt.');
            return false;
        }
        if ($find['id'] === null) {
            $this->LogMsg("Kein Spool für Slot $slotKey zugeordnet - " . round($deltaMm, 1) . 'mm übersprungen.');
            return true;
        }

        $pm = isset($physMat[$slotKey]) ? $physMat[$slotKey] : '';
        $sm = $find['material'];
        $pf = $this->MatFamily($pm);
        $sf = $this->MatFamily($sm);
        if ($pf !== '' && $sf !== '' && $pf !== $sf) {
            $sig = 'MISMATCH|' . $slotKey . '|' . $pf . '|' . $sf . '|' . $find['id'];
            if ($this->ReadAttributeString('LastWarn') !== $sig) {
                $this->LogMsg("MATERIAL-KONFLIKT [$slotKey]: Drucker meldet '" . $pm . "' (" . $pf . '), zugeordnete Spule #' . $find['id']
                    . ' (' . $find['name'] . ") ist '" . $sm . "' (" . $sf . ').'
                    . ($strict ? ' Buchung gestoppt - Zuordnung prüfen (Menge wird nachgeholt).' : ' Warnung - es wird trotzdem gebucht.'));
                $this->WriteAttributeString('LastWarn', $sig);
            }
            if ($strict) {
                return false;
            }
        }

        if (!$live) {
            $this->LogMsg('[TEST] Würde buchen: ' . round($deltaMm, 1) . 'mm -> Spool #' . $find['id'] . ' (' . $find['name'] . ') [' . $slotKey . ']');
            return true;
        }
        $body = json_encode(['use_length' => round($deltaMm, 3)]);
        $ctx  = stream_context_create(['http' => ['method' => 'PUT', 'header' => "Content-Type: application/json\r\n", 'content' => $body, 'timeout' => 8, 'ignore_errors' => true]]);
        $res  = @file_get_contents($base . '/spool/' . $find['id'] . '/use', false, $ctx);
        $code = isset($http_response_header[0]) ? $http_response_header[0] : 'no-resp';
        if (strpos($code, '200') !== false) {
            $this->LogMsg('Gebucht: ' . round($deltaMm, 1) . 'mm -> Spool #' . $find['id'] . ' (' . $find['name'] . ') [' . $slotKey . ']');
            if ($this->ReadAttributeString('LastWarn') !== '') {
                $this->WriteAttributeString('LastWarn', '');
            }
            return true;
        }
        $this->LogMsg('BUCHUNG FEHLGESCHLAGEN Spool #' . $find['id'] . ': ' . $code . ' - ' . round($deltaMm, 1) . 'mm wird nachgeholt');
        return false;
    }

    /* =====================================================================
       Helfer
       ===================================================================== */
    private function ApiBase(): string
    {
        return rtrim($this->ReadPropertyString('SpoolmanURL'), '/') . '/api/v1';
    }

    private function LogMsg(string $msg): void
    {
        $line  = date('Y-m-d H:i:s') . '  ' . $msg;
        $old   = (string) $this->GetValue('Log');
        $lines = $old === '' ? [] : explode("\n", $old);
        array_unshift($lines, $line);
        $this->SetValue('Log', implode("\n", array_slice($lines, 0, 120)));
        IPS_LogMessage('SpoolmanSync', $msg);
    }

    private function RegisterHook(string $WebHook): void
    {
        $ids = IPS_GetInstanceListByModuleID(self::WEBHOOK_GUID);
        if (count($ids) > 0) {
            $hooks = json_decode(IPS_GetProperty($ids[0], 'Hooks'), true);
            if (!is_array($hooks)) {
                $hooks = [];
            }
            $found = false;
            foreach ($hooks as $index => $hook) {
                if ($hook['Hook'] == $WebHook) {
                    if ($hook['TargetID'] == $this->InstanceID) {
                        return;
                    }
                    $hooks[$index]['TargetID'] = $this->InstanceID;
                    $found = true;
                }
            }
            if (!$found) {
                $hooks[] = ['Hook' => $WebHook, 'TargetID' => $this->InstanceID];
            }
            IPS_SetProperty($ids[0], 'Hooks', json_encode($hooks));
            IPS_ApplyChanges($ids[0]);
        }
    }

    private function WsFetch(string $ip, int $port, float $readSecs): array
    {
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client("tcp://$ip:$port", $errno, $errstr, 5);
        if (!$fp) {
            return ['ok' => false, 'err' => "connect $errno $errstr"];
        }
        $key = base64_encode(random_bytes(16));
        fwrite($fp, "GET / HTTP/1.1\r\nHost: $ip:$port\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n\r\n");
        stream_set_blocking($fp, true);
        stream_set_timeout($fp, 5);
        $resp = '';
        while (strpos($resp, "\r\n\r\n") === false) {
            $c = fread($fp, 2048);
            if ($c === '' || $c === false) {
                $m = stream_get_meta_data($fp);
                if ($m['timed_out']) {
                    break;
                }
            } else {
                $resp .= $c;
            }
            if (strlen($resp) > 8192) {
                break;
            }
        }
        $parts = explode("\r\n\r\n", $resp, 2);
        if (stripos(strtok($parts[0], "\r\n"), '101') === false) {
            fclose($fp);
            return ['ok' => false, 'err' => 'handshake ' . trim(strtok($parts[0], "\r\n"))];
        }
        $buf = isset($parts[1]) ? $parts[1] : '';
        $send = function ($fp, $data) {
            $len = strlen($data);
            $f = chr(0x81);
            $mask = random_bytes(4);
            if ($len < 126) {
                $f .= chr(0x80 | $len);
            } elseif ($len < 65536) {
                $f .= chr(0x80 | 126) . pack('n', $len);
            } else {
                $f .= chr(0x80 | 127) . pack('J', $len);
            }
            $f .= $mask;
            for ($i = 0; $i < $len; $i++) {
                $f .= $data[$i] ^ $mask[$i % 4];
            }
            fwrite($fp, $f);
        };
        $send($fp, '{"method":"get","params":{"ReqPrinterPara":1}}');
        $send($fp, '{"method":"get","params":{"boxsInfo":1}}');
        stream_set_blocking($fp, false);
        $merged = [];
        $deadline = microtime(true) + $readSecs;
        while (microtime(true) < $deadline) {
            $chunk = fread($fp, 16384);
            if ($chunk !== false && $chunk !== '') {
                $buf .= $chunk;
                while (strlen($buf) >= 2) {
                    $b0 = ord($buf[0]);
                    $b1 = ord($buf[1]);
                    $op = $b0 & 0x0F;
                    $mk = ($b1 & 0x80) != 0;
                    $len = $b1 & 0x7F;
                    $off = 2;
                    if ($len == 126) {
                        if (strlen($buf) < 4) {
                            break;
                        }
                        $len = unpack('n', substr($buf, 2, 2))[1];
                        $off = 4;
                    } elseif ($len == 127) {
                        if (strlen($buf) < 10) {
                            break;
                        }
                        $len = unpack('J', substr($buf, 2, 8))[1];
                        $off = 10;
                    }
                    if ($mk) {
                        $off += 4;
                    }
                    if (strlen($buf) < $off + $len) {
                        break;
                    }
                    $pl = substr($buf, $off, $len);
                    $buf = substr($buf, $off + $len);
                    if ($op == 0x1) {
                        $j = json_decode($pl, true);
                        if (is_array($j)) {
                            $merged = array_merge($merged, $j);
                        }
                    } elseif ($op == 0x8) {
                        break 2;
                    }
                }
                if (array_key_exists('usedMaterialLength', $merged) && array_key_exists('state', $merged) && array_key_exists('boxsInfo', $merged) && array_key_exists('printId', $merged)) {
                    break;
                }
            } else {
                usleep(80000);
            }
        }
        fclose($fp);
        return ['ok' => true, 'data' => $merged];
    }

    private function ActiveSlot($boxsInfo): ?array
    {
        if (!is_array($boxsInfo) || !isset($boxsInfo['materialBoxs'])) {
            return null;
        }
        foreach ($boxsInfo['materialBoxs'] as $box) {
            $isExt = (isset($box['type']) && $box['type'] == 1);
            if (!isset($box['materials'])) {
                continue;
            }
            foreach ($box['materials'] as $mat) {
                if (!empty($mat['selected'])) {
                    $key = $isExt ? 'cfs_external' : ('cfs_box_' . $box['id'] . '_slot_' . $mat['id']);
                    return ['key' => $key, 'material' => isset($mat['type']) ? $mat['type'] : ''];
                }
            }
        }
        return null;
    }

    private function FindSpool(string $slotKey): array
    {
        $ctx = stream_context_create(['http' => ['timeout' => 8, 'ignore_errors' => true]]);
        $json = @file_get_contents($this->ApiBase() . '/spool?allow_archived=false', false, $ctx);
        if ($json === false) {
            return ['ok' => false, 'err' => 'spoolman unreachable'];
        }
        $sp = json_decode($json, true);
        if (!is_array($sp)) {
            return ['ok' => false, 'err' => 'bad json'];
        }
        foreach ($sp as $s) {
            $at = isset($s['extra']['active_tray']) ? $s['extra']['active_tray'] : '';
            if ($at !== '' && strpos($at, $slotKey . '_filament') !== false) {
                return ['ok' => true, 'id' => $s['id'],
                    'name' => isset($s['filament']['name']) ? $s['filament']['name'] : ('#' . $s['id']),
                    'material' => isset($s['filament']['material']) ? $s['filament']['material'] : ''];
            }
        }
        return ['ok' => true, 'id' => null];
    }

    private function MatFamily($m): string
    {
        $s = strtoupper(trim((string) $m));
        if ($s === '') {
            return '';
        }
        $s = preg_replace('/[\s\-_\.\/]/', '', $s);
        $suffixes = ['PLUS', 'PRO', 'BASIC', 'TOUGH', 'SILK', 'MATTE', 'MATT', 'AERO', 'WOOD', 'GLOW',
            'HIGHSPEED', 'HF', 'HS', 'FR', 'CF', 'GF', '95A', '85A', '98A', '+'];
        do {
            $changed = false;
            foreach ($suffixes as $suf) {
                if (strlen($s) > strlen($suf) && substr($s, -strlen($suf)) === $suf) {
                    $s = substr($s, 0, -strlen($suf));
                    $changed = true;
                }
            }
            if (preg_match('/^([A-Z]{2,})\d+$/', $s, $m2)) {
                $s = $m2[1];
                $changed = true;
            }
        } while ($changed);
        $syn = [
            'NYLON' => 'PA', 'PAHT' => 'PA', 'PPA' => 'PA', 'POLYCARBONATE' => 'PC', 'PCABS' => 'PC',
            'ULTEM' => 'PEI', 'POLYPROPYLENE' => 'PP', 'TPE' => 'TPU', 'TPC' => 'TPU', 'FLEX' => 'TPU',
            'PET' => 'PETG', 'PCTG' => 'PETG', 'COPOLYESTER' => 'PETG', 'POLYLACTICACID' => 'PLA',
        ];
        if (isset($syn[$s])) {
            return $syn[$s];
        }
        $known = ['POLYPROPYLENE', 'PEEK', 'HIPS', 'PETG', 'BVOH', 'PCTG', 'PLA', 'ABS', 'ASA', 'TPU', 'PVA', 'PVB', 'PPS', 'PEI', 'PC', 'PA', 'PP'];
        if (!in_array($s, $known, true)) {
            foreach ($known as $k) {
                if (strlen($s) > strlen($k) && substr($s, -strlen($k)) === $k) {
                    return $k;
                }
            }
        }
        return $s;
    }

    /* ---------- UI-Helfer ---------- */

    private function h($s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    private function HttpGetJson(string $url)
    {
        $ctx = stream_context_create(['http' => ['timeout' => 8, 'ignore_errors' => true]]);
        $r = @file_get_contents($url, false, $ctx);
        if ($r === false) {
            return null;
        }
        return json_decode($r, true);
    }

    private function HttpPatchJson(string $url, array $arr): array
    {
        $ctx = stream_context_create(['http' => ['method' => 'PATCH', 'header' => "Content-Type: application/json\r\n", 'content' => json_encode($arr), 'timeout' => 8, 'ignore_errors' => true]]);
        $r = @file_get_contents($url, false, $ctx);
        $code = isset($http_response_header[0]) ? $http_response_header[0] : 'no-resp';
        return ['code' => $code, 'body' => $r];
    }

    private function NormColor($c): string
    {
        $c = trim((string) $c);
        $c = ltrim($c, '#');
        if ($c === '') {
            return '';
        }
        if (strlen($c) > 6) {
            $c = substr($c, -6);
        }
        if (strlen($c) === 3 || strlen($c) === 6) {
            return '#' . $c;
        }
        return '';
    }

    private function SlotLabel($key): string
    {
        if ($key === 'cfs_external') {
            return 'Externer Spulenhalter';
        }
        if (preg_match('/cfs_box_(\d+)_slot_(\d+)/', $key, $m)) {
            return 'CFS Box ' . $m[1] . ' · Slot ' . ($m[2] + 1);
        }
        return (string) $key;
    }

    private function TraySlotKey($s): string
    {
        $at = isset($s['extra']['active_tray']) ? $s['extra']['active_tray'] : '';
        if ($at === '' || $at === '""') {
            return '';
        }
        if (preg_match('/(cfs_box_\d+_slot_\d+|cfs_external)_filament/', $at, $m)) {
            return $m[1];
        }
        return '';
    }

    private function LoadSpools(): array
    {
        $sp = $this->HttpGetJson($this->ApiBase() . '/spool?allow_archived=false');
        return is_array($sp) ? $sp : [];
    }

    private function FmtSecs($s): string
    {
        if (!is_numeric($s) || $s < 0) {
            return '–';
        }
        $s = intval($s);
        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);
        $sec = $s % 60;
        if ($h > 0) {
            return sprintf('%dh %02dm', $h, $m);
        }
        if ($m > 0) {
            return sprintf('%dm %02ds', $m, $sec);
        }
        return $sec . 's';
    }

    private function TempChip($lab, $val, $tgt): void
    {
        if ($val === null) {
            return;
        }
        echo '<div class="temp"><span class="lab">' . $this->h($lab) . '</span><span class="val">' . $this->h((string) $val) . '°';
        if ($tgt !== null && intval($tgt) > 0) {
            echo ' <span class="tgt">→ ' . intval($tgt) . '°</span>';
        }
        echo '</span></div>';
    }

    /* =====================================================================
       Web-Dashboard (WebHook)
       ===================================================================== */
    protected function ProcessHookData()
    {
        $SPOOLMAN = $this->ApiBase();
        $SPOOLWEB = rtrim($this->ReadPropertyString('SpoolmanURL'), '/');
        $PREFIX   = $this->ReadPropertyString('PrinterIP');
        $HOOK     = '/hook/spoolman' . $this->InstanceID;
        $REFRESH_S = max(5, $this->ReadPropertyInteger('UIRefresh'));
        $LOW_G  = $this->ReadPropertyInteger('LowG');
        $CRIT_G = $this->ReadPropertyInteger('CritG');

        /* ---------- WebRTC-Signaling-Proxy (Browser -> IPS -> Drucker) ---------- */
        if (($_GET['action'] ?? '') === 'webrtc') {
            header('Content-Type: text/plain; charset=utf-8');
            $offer = @file_get_contents('php://input');
            if ($offer === false || strpos($offer, 'v=0') !== 0) {
                echo 'ERR bad offer';
                return;
            }
            $origin = 'http://' . $PREFIX . ':8000';
            $payload = base64_encode(json_encode(['type' => 'offer', 'sdp' => $offer]));
            $ctx = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => "Accept: */*\r\nContent-Type: plain/text\r\nDNT: 1\r\nOrigin: $origin\r\nReferer: $origin/\r\n",
                'content' => $payload, 'timeout' => 10, 'ignore_errors' => true]]);
            $r = @file_get_contents($origin . '/call/webrtc_local', false, $ctx);
            if ($r === false) {
                echo 'ERR printer unreachable';
                return;
            }
            $r = trim($r);
            $dec = base64_decode($r, true);
            $sdp = '';
            if ($dec !== false) {
                $j = json_decode($dec, true);
                if (is_array($j) && isset($j['sdp'])) {
                    $sdp = $j['sdp'];
                } elseif (strpos($dec, 'v=0') === 0) {
                    $sdp = $dec;
                }
            }
            if ($sdp === '' && strpos($r, 'v=0') === 0) {
                $sdp = $r;
            }
            echo $sdp !== '' ? $sdp : ('ERR ' . substr($r, 0, 120));
            return;
        }

        $spools = $this->LoadSpools();
        $snap = json_decode((string) $this->GetValue('LiveSnapshot'), true);
        if (!is_array($snap)) {
            $snap = ['slots' => []];
        }
        $logRaw = (string) $this->GetValue('Log');
        $status = (string) $this->GetValue('Status');
        $live = (bool) $this->GetValue('EnableBooking');
        $strict = (bool) $this->GetValue('StrictMaterial');

        $assignBySlot = [];
        foreach ($spools as $s) {
            $k = $this->TraySlotKey($s);
            if ($k !== '') {
                $assignBySlot[$k] = $s;
            }
        }
        $physBySlot = [];
        foreach (($snap['slots'] ?? []) as $ps) {
            $physBySlot[$ps['key']] = $ps;
        }

        /* ---------- Aktion: Zuordnung (Dropdown oder ID) ---------- */
        $flash = '';
        $flashBad = false;
        if (isset($_GET['action']) && $_GET['action'] === 'assign') {
            $slot = preg_replace('/[^a-z0-9_]/', '', $_GET['slot'] ?? '');
            $raw = trim((string) ($_GET['spool'] ?? ''));
            $spoolId = ctype_digit($raw) ? intval($raw) : -1;
            if ($slot === '') {
                $flash = 'Kein Slot angegeben.';
                $flashBad = true;
            } elseif ($raw === '' || $spoolId < 0) {
                $flash = 'Ungültige Spool-ID "' . $raw . '" – bitte eine Zahl eingeben. Nichts geändert.';
                $flashBad = true;
            } else {
                $target = null;
                if ($spoolId > 0) {
                    foreach ($spools as $s) {
                        if (intval($s['id']) === $spoolId) {
                            $target = $s;
                            break;
                        }
                    }
                }
                if ($spoolId > 0 && $target === null) {
                    $flash = 'Spool #' . $spoolId . ' nicht gefunden (existiert nicht oder ist archiviert). Nichts geändert.';
                    $flashBad = true;
                } else {
                    foreach ($spools as $s) {
                        if ($this->TraySlotKey($s) === $slot && intval($s['id']) !== $spoolId) {
                            $extra = isset($s['extra']) && is_array($s['extra']) ? $s['extra'] : [];
                            $extra['active_tray'] = json_encode('');
                            $this->HttpPatchJson($SPOOLMAN . '/spool/' . $s['id'], ['extra' => $extra]);
                        }
                    }
                    if ($target !== null) {
                        $extra = isset($target['extra']) && is_array($target['extra']) ? $target['extra'] : [];
                        $extra['active_tray'] = json_encode($PREFIX . '-' . $slot . '_filament');
                        $res = $this->HttpPatchJson($SPOOLMAN . '/spool/' . $spoolId, ['extra' => $extra]);
                        if (strpos($res['code'], '200') !== false) {
                            $flash = 'Spool #' . $spoolId . ' (' . ($target['filament']['name'] ?? '') . ') → ' . $this->SlotLabel($slot) . ' zugeordnet.';
                            $pf = $this->MatFamily($physBySlot[$slot]['material'] ?? '');
                            $sf = $this->MatFamily($target['filament']['material'] ?? '');
                            if ($pf !== '' && $sf !== '' && $pf !== $sf) {
                                $flash .= ' ⚠ Material-Konflikt: Drucker meldet ' . $pf . ', Spule ist ' . $sf . '!';
                                $flashBad = true;
                            }
                        } else {
                            $flash = 'Fehler bei Zuordnung: ' . $res['code'];
                            $flashBad = true;
                        }
                    } else {
                        $flash = $this->SlotLabel($slot) . ' geleert.';
                    }
                }
            }
            $spools = $this->LoadSpools();
            $assignBySlot = [];
            foreach ($spools as $s) {
                $k = $this->TraySlotKey($s);
                if ($k !== '') {
                    $assignBySlot[$k] = $s;
                }
            }
        }

        /* ---------- Aktion: Spule archivieren (setzt archived + gibt Slot frei) ---------- */
        if (($_GET['action'] ?? '') === 'archive') {
            $raw = trim((string) ($_GET['spool'] ?? ''));
            $spoolId = ctype_digit($raw) ? intval($raw) : 0;
            $target = null;
            if ($spoolId > 0) {
                foreach ($spools as $s) {
                    if (intval($s['id']) === $spoolId) {
                        $target = $s;
                        break;
                    }
                }
            }
            if ($target === null) {
                $flash = 'Spool #' . $raw . ' nicht gefunden (existiert nicht oder ist schon archiviert). Nichts geändert.';
                $flashBad = true;
            } else {
                $extra = isset($target['extra']) && is_array($target['extra']) ? $target['extra'] : [];
                $extra['active_tray'] = json_encode('');
                $res = $this->HttpPatchJson($SPOOLMAN . '/spool/' . $spoolId, ['archived' => true, 'extra' => $extra]);
                if (strpos($res['code'], '200') !== false) {
                    $flash = 'Spool #' . $spoolId . ' (' . ($target['filament']['name'] ?? '') . ', ' . round($target['remaining_weight'] ?? 0) . ' g Rest) archiviert, Slot-Zuordnung entfernt.';
                } else {
                    $flash = 'Archivieren fehlgeschlagen: ' . $res['code'];
                    $flashBad = true;
                }
            }
            $spools = $this->LoadSpools();
            $assignBySlot = [];
            foreach ($spools as $s) {
                $k = $this->TraySlotKey($s);
                if ($k !== '') {
                    $assignBySlot[$k] = $s;
                }
            }
        }

        $defaultSlots = ['cfs_external', 'cfs_box_1_slot_0', 'cfs_box_1_slot_1', 'cfs_box_1_slot_2', 'cfs_box_1_slot_3'];
        $slotKeys = array_values(array_unique(array_merge(array_keys($physBySlot), $defaultSlots)));
        usort($slotKeys, function ($a, $b) {
            $ax = $a === 'cfs_external' ? 0 : 1;
            $bx = $b === 'cfs_external' ? 0 : 1;
            if ($ax !== $bx) {
                return $ax - $bx;
            }
            return strcmp($a, $b);
        });
        usort($spools, function ($a, $b) {
            return $a['id'] - $b['id'];
        });

        $spoolFam = [];
        foreach ($spools as $s) {
            $spoolFam[intval($s['id'])] = $this->MatFamily($s['filament']['material'] ?? '');
        }
        $conflicts = 0;
        $lowCount = 0;
        foreach ($slotKeys as $k) {
            $sp = $assignBySlot[$k] ?? null;
            $ph = $physBySlot[$k] ?? null;
            if ($sp && round($sp['remaining_weight'] ?? 0) < $LOW_G) {
                $lowCount++;
            }
            if (!$sp || !$ph) {
                continue;
            }
            $a = $this->MatFamily($ph['material'] ?? '');
            $b = $this->MatFamily($sp['filament']['material'] ?? '');
            if ($a !== '' && $b !== '' && $a !== $b) {
                $conflicts++;
            }
        }

        /* Live-Verbrauch des laufenden Drucks in Gramm */
        $printG = null;
        if (!empty($snap['printing']) && ($snap['activeKey'] ?? '') !== '' && isset($assignBySlot[$snap['activeKey']])) {
            $asp = $assignBySlot[$snap['activeKey']];
            $dens = floatval($asp['filament']['density'] ?? 1.24);
            $dia = floatval($asp['filament']['diameter'] ?? 1.75);
            $areaMm2 = M_PI * pow($dia / 2, 2);
            $printG = round(floatval($snap['used'] ?? 0) * $areaMm2 / 1000.0 * $dens, 1);
        }

        $snapAge = isset($snap['ts']) ? (time() - $snap['ts']) : null;
        header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html><html lang="de"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>SpoolmanSync · K2</title>
<style>
:root{--bg:#0f1216;--card:#191d24;--card2:#20252e;--line:#2c333f;--tx:#e7ecf3;--mut:#93a0b4;--acc:#4a9eff;--ok:#3fbf7f;--warn:#f0a53d;--bad:#f2555a;}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--tx);font:14px/1.45 system-ui,Segoe UI,Roboto,sans-serif}
.wrap{max-width:1100px;margin:0 auto;padding:16px}
h1{font-size:19px;margin:0 0 2px} .sub{color:var(--mut);font-size:12px;margin-bottom:14px}
.bar{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:14px}
.pill{padding:4px 10px;border-radius:999px;font-size:12px;font-weight:600}
.pill.live{background:rgba(63,191,127,.15);color:var(--ok);border:1px solid rgba(63,191,127,.4)}
.pill.test{background:rgba(240,165,61,.15);color:var(--warn);border:1px solid rgba(240,165,61,.4)}
.pill.info{background:var(--card2);color:var(--mut);border:1px solid var(--line)}
.pill.bad{background:rgba(242,85,90,.15);color:#ff9a9d;border:1px solid rgba(242,85,90,.45)}
.pill.low{background:rgba(240,165,61,.15);color:#ffd28a;border:1px solid rgba(240,165,61,.45)}
.flash{background:rgba(74,158,255,.12);border:1px solid rgba(74,158,255,.4);color:#cfe4ff;padding:8px 12px;border-radius:8px;margin-bottom:12px;font-size:13px}
.flash.bad{background:rgba(242,85,90,.12);border-color:rgba(242,85,90,.45);color:#ffb3b6}
.toprow{display:grid;grid-template-columns:1fr;gap:12px;margin-bottom:14px}
@media(min-width:820px){.toprow.withcam{grid-template-columns:3fr 2fr}}
.status{background:linear-gradient(180deg,#1b2029,#171b22);border:1px solid var(--line);border-radius:14px;padding:15px}
.status.off{opacity:.85}
.st-top{display:flex;justify-content:space-between;align-items:baseline;gap:10px;flex-wrap:wrap}
.st-state{font-size:17px;font-weight:700}
.st-host{font-size:11px;color:var(--mut)}
.st-file{font-size:12.5px;color:var(--tx);margin-top:3px;word-break:break-all}
.pbar{height:10px;border-radius:6px;background:var(--card2);overflow:hidden;margin:10px 0 7px}
.pbar>i{display:block;height:100%;background:linear-gradient(90deg,var(--acc),#7bc0ff)}
.st-row{display:flex;gap:14px;flex-wrap:wrap;font-size:12.5px;color:var(--mut)}
.st-row b{color:var(--tx)}
.temps{display:flex;gap:8px;flex-wrap:wrap;margin-top:11px}
.temp{background:var(--card2);border:1px solid var(--line);border-radius:9px;padding:6px 11px;font-size:12px;min-width:94px}
.temp .lab{color:var(--mut);font-size:10.5px;display:block;margin-bottom:1px}
.temp .val{font-weight:600} .temp .tgt{color:var(--mut);font-weight:400}
.cam{background:#000;border:1px solid var(--line);border-radius:14px;overflow:hidden;position:relative;min-height:210px;display:flex;align-items:center;justify-content:center}
.cam video{width:100%;height:100%;object-fit:contain;display:block;min-height:210px;max-height:340px;background:#000}
.cam .hint{position:absolute;inset:auto 0 0 0;padding:8px;text-align:center;font-size:11.5px;color:var(--mut);background:rgba(10,12,16,.7)}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:12px}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:13px}
.card.conflict{border-color:rgba(242,85,90,.55)}
.card h3{margin:0 0 8px;font-size:13px;color:var(--mut);display:flex;justify-content:space-between;align-items:center;gap:6px}
.badge{font-size:10px;padding:2px 7px;border-radius:999px;background:var(--card2);color:var(--mut);border:1px solid var(--line);white-space:nowrap}
.badge.act{background:rgba(74,158,255,.18);color:#bcd8ff;border-color:rgba(74,158,255,.5)}
.badge.low{background:rgba(240,165,61,.18);color:#ffd28a;border-color:rgba(240,165,61,.5)}
.badge.crit{background:rgba(242,85,90,.18);color:#ff9a9d;border-color:rgba(242,85,90,.5)}
.spool{display:flex;gap:10px;align-items:center;margin:6px 0 10px}
.sw{width:34px;height:34px;border-radius:8px;border:1px solid rgba(255,255,255,.18);flex:0 0 auto}
.sname{font-weight:600} .smeta{color:var(--mut);font-size:12px}
.none{color:var(--mut);font-style:italic;margin:6px 0 10px}
.remain{height:6px;border-radius:4px;background:var(--card2);overflow:hidden;margin-top:5px}
.remain>i{display:block;height:100%;background:linear-gradient(90deg,var(--acc),#7bc0ff)}
.remain>i.low{background:linear-gradient(90deg,#d98f2b,#f0a53d)}
.remain>i.crit{background:linear-gradient(90deg,#c9403f,#f2555a)}
.phys{font-size:11px;color:var(--mut);margin-top:4px}
.warn{background:rgba(242,85,90,.12);border:1px solid rgba(242,85,90,.45);color:#ffb3b6;padding:7px 9px;border-radius:8px;font-size:11.5px;margin:8px 0 4px;line-height:1.4}
form.assign{display:flex;gap:6px;margin-top:8px;align-items:center}
select,button,input[type=number]{font:13px system-ui;border-radius:8px;border:1px solid var(--line);background:var(--card2);color:var(--tx);padding:7px 9px}
select{flex:1;min-width:0}
button{cursor:pointer;background:var(--acc);border-color:var(--acc);color:#03203f;font-weight:600}
button:hover{filter:brightness(1.08)}
form.byid input[type=number]{width:88px}
form.byid button{background:var(--card2);border-color:var(--line);color:var(--tx)}
form.byid .lbl{font-size:11.5px;color:var(--mut);white-space:nowrap}
form.archive{margin-top:6px}
form.archive button{background:transparent;border:1px solid var(--line);color:var(--mut);font-weight:500;font-size:12px;padding:5px 9px}
form.archive button:hover{border-color:rgba(242,85,90,.55);color:#ff9a9d;filter:none}
form.archive button.crit{border-color:rgba(242,85,90,.45);color:#ff9a9d}
.hint{font-size:10.5px;color:var(--mut);margin-top:3px}
table{width:100%;border-collapse:collapse;margin-top:8px}
td{padding:5px 8px;border-bottom:1px solid var(--line);font-size:12.5px;vertical-align:top}
td.t{color:var(--mut);white-space:nowrap;width:1%}
.log .g{color:var(--ok)} .log .te{color:var(--warn)} .log .e{color:var(--bad)} .log .k{color:#ff9a9d;font-weight:600}
.section{margin-top:22px}
a{color:var(--acc);text-decoration:none}
</style></head><body><div class="wrap">
<h1>SpoolmanSync · Creality K2</h1>
<div class="sub">CFS-Slots ↔ Spoolman-Spulen · <span id="statusline"><?=$this->h($status)?></span></div>

<div id="dyn1">
<div class="bar">
  <span class="pill <?=$live ? 'live' : 'test'?>"><?=$live ? '● LIVE – bucht' : '● TEST – bucht nicht'?></span>
  <span class="pill info"><?=$strict ? 'Material-Check: streng' : 'Material-Check: nur Warnung'?></span>
  <?php if ($conflicts > 0): ?><span class="pill bad">⚠ <?=$conflicts?> Material-Konflikt<?=$conflicts > 1 ? 'e' : ''?></span><?php endif; ?>
  <?php if ($lowCount > 0): ?><span class="pill low">⚠ <?=$lowCount?> Spule<?=$lowCount > 1 ? 'n' : ''?> fast leer</span><?php endif; ?>
  <?php if ($snapAge !== null): ?><span class="pill info">Druckerdaten vor <?=$snapAge?>s</span><?php endif; ?>
  <span class="pill info"><?=count($spools)?> Spulen</span>
</div>

<?php if ($flash !== ''): ?><div class="flash<?=$flashBad ? ' bad' : ''?>"><?=$this->h($flash)?></div><?php endif; ?>
</div><!-- /dyn1 -->

<div class="toprow<?=$snapAge !== null ? ' withcam' : ''?>">
  <div id="dyn-status">
<?php if ($snapAge !== null):
    $sl = $snap['label'] ?? 'idle';
    $stMap = ['printing' => ['Druckt', 'var(--acc)'], 'paused' => ['Pausiert', 'var(--warn)'], 'processing' => ['Vorbereiten', 'var(--acc)'], 'completed' => ['Fertig', 'var(--ok)'], 'stopped' => ['Gestoppt', 'var(--bad)'], 'error' => ['Fehler', 'var(--bad)'], 'idle' => ['Bereit', 'var(--mut)']];
    $stTxt = $stMap[$sl][0] ?? $sl;
    $stCol = $stMap[$sl][1] ?? 'var(--mut)';
    $showProg = in_array($sl, ['printing', 'paused', 'processing'], true) && ($snap['file'] ?? '') !== '';
    $eta = ($showProg && is_numeric($snap['leftTime'] ?? null)) ? date('H:i', intval($snap['ts']) + intval($snap['leftTime'])) : null;
?>
  <div class="status<?=empty($snap['printing']) ? ' off' : ''?>">
    <div class="st-top">
      <span class="st-state" style="color:<?=$stCol?>">● <?=$this->h($stTxt)?><?php if ($showProg): ?> · <?=intval($snap['progress'])?> %<?php endif; ?></span>
      <span class="st-host"><?=$this->h($snap['hostname'] ?? 'K2')?><?php if (($snap['cfsConnect'] ?? null) == 1): ?> · CFS verbunden<?php endif; ?><?php if (intval($snap['errcode'] ?? 0) !== 0): ?> · Fehlercode <?=intval($snap['errcode'])?><?php endif; ?></span>
    </div>
    <?php if ($showProg): ?>
      <?php if (($snap['file'] ?? '') !== ''): ?><div class="st-file"><?=$this->h($snap['file'])?></div><?php endif; ?>
      <div class="pbar"><i style="width:<?=max(0, min(100, intval($snap['progress'])))?>%"></i></div>
      <div class="st-row">
        <?php if (($snap['layer'] ?? null) !== null && !empty($snap['totalLayer'])): ?><span>Layer <b><?=intval($snap['layer'])?></b>/<?=intval($snap['totalLayer'])?></span><?php endif; ?>
        <?php if (($snap['jobTime'] ?? null) !== null): ?><span>Verstrichen <b><?=$this->FmtSecs($snap['jobTime'])?></b></span><?php endif; ?>
        <?php if (($snap['leftTime'] ?? null) !== null): ?><span>Restzeit <b><?=$this->FmtSecs($snap['leftTime'])?></b></span><?php endif; ?>
        <?php if ($eta !== null): ?><span>Fertig <b>~<?=$eta?> Uhr</b></span><?php endif; ?>
        <?php if ($printG !== null): ?><span>Verbraucht <b><?=$printG?> g</b></span><?php endif; ?>
      </div>
      <div class="st-row" style="margin-top:5px">
        <?php if (($snap['flow'] ?? null) !== null): ?><span>Fluss <b><?=$this->h($snap['flow'])?></b> mm³/s</span><?php endif; ?>
        <?php if (($snap['speed'] ?? null) !== null): ?><span>Speed <b><?=$this->h($snap['speed'])?></b> mm/s</span><?php endif; ?>
        <?php if (($snap['feedPct'] ?? null) !== null): ?><span>Feedrate <b><?=intval($snap['feedPct'])?> %</b></span><?php endif; ?>
      </div>
    <?php endif; ?>
    <div class="temps">
      <?php
        $this->TempChip('Düse', $snap['nozzle'] ?? null, $snap['nozzleTarget'] ?? null);
        $this->TempChip('Bett', $snap['bed'] ?? null, $snap['bedTarget'] ?? null);
        $this->TempChip('Kammer', $snap['box'] ?? null, $snap['boxTarget'] ?? null);
      ?>
    </div>
  </div>
<?php endif; ?>
  </div><!-- /dyn-status -->

<?php if ($snapAge !== null): ?>
  <div class="cam" id="camwrap">
    <video id="camv" autoplay muted playsinline></video>
    <div class="hint" id="camhint">Kamera wird verbunden …</div>
  </div>
<?php endif; ?>
</div><!-- /toprow -->

<div id="dyn2">
<div class="grid">
<?php foreach ($slotKeys as $key):
    $sp = $assignBySlot[$key] ?? null;
    $phys = $physBySlot[$key] ?? null;
    $isActive = ($snap['activeKey'] ?? '') === $key;
    $slotFam = $this->MatFamily($phys['material'] ?? '');
    $spFam = $sp ? $this->MatFamily($sp['filament']['material'] ?? '') : '';
    $bad = ($sp && $slotFam !== '' && $spFam !== '' && $slotFam !== $spFam);
    $rem = $sp ? round($sp['remaining_weight'] ?? 0) : null;
    $lowCls = ($rem !== null && $rem < $CRIT_G) ? 'crit' : (($rem !== null && $rem < $LOW_G) ? 'low' : '');
?>
  <div class="card<?=$bad ? ' conflict' : ''?>">
    <h3><span><?=$this->h($this->SlotLabel($key))?></span>
      <span>
      <?php if ($lowCls === 'crit'): ?><span class="badge crit">fast leer</span><?php elseif ($lowCls === 'low'): ?><span class="badge low">wenig Rest</span><?php endif; ?>
      <?php if ($isActive): ?><span class="badge act">aktiv im Druck</span><?php elseif ($phys && !empty($phys['material'])): ?><span class="badge">belegt</span><?php else: ?><span class="badge">–</span><?php endif; ?>
      </span>
    </h3>
    <?php if ($sp):
        $col = $this->NormColor($sp['filament']['color_hex'] ?? '');
        $ini = $sp['initial_weight'] ?? 1000;
        $pct = $ini > 0 ? max(0, min(100, round(($sp['remaining_weight'] ?? 0) / $ini * 100))) : 0;
        $fn = $sp['filament']['name'] ?? ('#' . $sp['id']);
        $vd = $sp['filament']['vendor']['name'] ?? '';
    ?>
      <div class="spool">
        <div class="sw" style="background:<?=$col ?: '#333a45'?>"></div>
        <div style="flex:1">
          <div class="sname"><?=$vd !== '' ? $this->h($vd) . ' · ' : ''?><?=$this->h($fn)?></div>
          <div class="smeta">#<?=$sp['id']?> · <?=$this->h($sp['filament']['material'] ?? '')?> · <b><?=$rem?> g</b> Rest</div>
          <div class="remain"><i class="<?=$lowCls?>" style="width:<?=$pct?>%"></i></div>
        </div>
      </div>
    <?php else: ?>
      <div class="none">— keiner Spule zugeordnet —</div>
    <?php endif; ?>
    <?php if ($bad): ?>
      <div class="warn">⚠ <b>Material-Konflikt:</b> Drucker meldet <b><?=$this->h($phys['material'])?></b> (<?=$this->h($slotFam)?>), zugeordnete Spule ist <b><?=$this->h($sp['filament']['material'])?></b> (<?=$this->h($spFam)?>).<br><?=$strict ? 'Es wird <b>nicht</b> gebucht, bis die Zuordnung stimmt (Menge wird nachgeholt).' : 'Es wird trotzdem gebucht.'?></div>
    <?php endif; ?>
    <?php if ($phys && (!empty($phys['material']) || !empty($phys['rfid']))): ?>
      <div class="phys">Drucker meldet: <?=$this->h($phys['material'] ?: '?')?><?php $pc = $this->NormColor($phys['color'] ?? '');
      if ($pc): ?> · <span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:<?=$pc?>;vertical-align:middle"></span><?php endif; ?><?php if (!empty($phys['rfid'])): ?> · RFID <?=$this->h($phys['rfid'])?><?php endif; ?><?php if (isset($phys['percent']) && $phys['percent'] !== null): ?> · <?=intval($phys['percent'])?>%<?php endif; ?></div>
    <?php endif; ?>

    <form class="assign" method="get" data-slotfam="<?=$this->h($slotFam)?>">
      <input type="hidden" name="action" value="assign">
      <input type="hidden" name="slot" value="<?=$this->h($key)?>">
      <select name="spool">
        <option value="0">— nicht zugeordnet —</option>
        <?php foreach ($spools as $s): $selp = ($sp && $sp['id'] === $s['id']);
            $vn = $s['filament']['vendor']['name'] ?? '';
            $sf = $spoolFam[intval($s['id'])] ?? '';
            $optBad = ($slotFam !== '' && $sf !== '' && $sf !== $slotFam);
            $lbl = ($optBad ? '⚠ ' : '') . '#' . $s['id'] . ' · ' . ($vn !== '' ? $vn . ' — ' : '') . ($s['filament']['name'] ?? '') . ' · ' . ($s['filament']['material'] ?? '') . ' · ' . round($s['remaining_weight'] ?? 0) . 'g'; ?>
          <option value="<?=$s['id']?>" <?=$selp ? 'selected' : ''?>><?=$this->h($lbl)?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit">Setzen</button>
    </form>

    <form class="assign byid" method="get" data-slotfam="<?=$this->h($slotFam)?>">
      <input type="hidden" name="action" value="assign">
      <input type="hidden" name="slot" value="<?=$this->h($key)?>">
      <span class="lbl">oder Spool-ID:</span>
      <input type="number" name="spool" min="0" step="1" inputmode="numeric" placeholder="z.B. 14"
             value="<?=$sp ? intval($sp['id']) : ''?>">
      <button type="submit">OK</button>
    </form>
    <div class="hint">ID 0 = Zuordnung entfernen</div>

    <?php if ($sp): ?>
    <form class="archive" method="get"
          data-rem="<?=intval($rem)?>"
          data-name="<?=$this->h(trim(($vd !== '' ? $vd . ' ' : '') . $fn) . ' (#' . $sp['id'] . ')')?>">
      <input type="hidden" name="action" value="archive">
      <input type="hidden" name="spool" value="<?=intval($sp['id'])?>">
      <button type="submit" class="<?=$lowCls === 'crit' ? 'crit' : ''?>">🗄 Spule archivieren</button>
    </form>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
</div>

<div class="section">
  <h1 style="font-size:15px">Buchungs-Log</h1>
  <div class="sub">letzte Verbrauchsbuchungen (Quelle: IPS)</div>
  <table class="log">
  <?php
    $lines = $logRaw === '' ? [] : explode("\n", $logRaw);
    $lines = array_slice($lines, 0, 40);
    foreach ($lines as $ln) {
        if (trim($ln) === '') {
            continue;
        }
        $ts = '';
        $msg = $ln;
        if (preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\s+(.*)$/', $ln, $m)) {
            $ts = $m[1];
            $msg = $m[2];
        }
        $cls = '';
        if (stripos($msg, 'Gebucht:') === 0) {
            $cls = 'g';
        } elseif (strpos($msg, 'MATERIAL-KONFLIKT') !== false) {
            $cls = 'k';
        } elseif (strpos($msg, '[TEST]') !== false) {
            $cls = 'te';
        } elseif (stripos($msg, 'FEHLGESCHLAGEN') !== false || stripos($msg, 'Fehler') !== false || stripos($msg, 'nicht erreichbar') !== false) {
            $cls = 'e';
        }
        echo '<tr><td class="t">' . $this->h($ts) . '</td><td class="' . $cls . '">' . $this->h($msg) . '</td></tr>';
    }
    if (!$lines) {
        echo '<tr><td colspan="2" class="t">noch keine Einträge</td></tr>';
    }
  ?>
  </table>
</div>

<div class="sub" style="margin-top:18px">Spoolman: <a href="<?=$this->h($SPOOLWEB)?>" target="_blank"><?=$this->h($SPOOLWEB)?></a> · Stand <?=date('H:i:s')?> · Live-Aktualisierung alle <?=$REFRESH_S?>s</div>
<script type="application/json" id="famdata"><?=json_encode($spoolFam)?></script>
</div><!-- /dyn2 -->

</div>
<script>
var HOOK_URL = <?=json_encode($HOOK)?>;
var SPOOL_FAM = {};
function loadFam(){
  var el=document.getElementById('famdata');
  if(el){ try{ SPOOL_FAM=JSON.parse(el.textContent); }catch(e){} }
}
loadFam();

/* Zuordnungs-/Archiv-Rueckfragen per Event-Delegation (ueberlebt AJAX-Refresh) */
document.addEventListener('submit', function(e){
  var f=e.target;
  if(!f.classList) return;
  if(f.classList.contains('archive')){
    var rem = parseInt(f.getAttribute('data-rem')||'0',10);
    var name = f.getAttribute('data-name')||'Spule';
    var msg = name + ' wirklich archivieren?\n\nDie Spule verschwindet aus allen Listen (in Spoolman wiederherstellbar), die Slot-Zuordnung wird entfernt.';
    if(rem > 150) msg = '⚠ ACHTUNG: Diese Spule hat noch ' + rem + ' g Rest!\n\n' + msg;
    else if(rem > 0) msg = 'Restmenge: ' + rem + ' g\n\n' + msg;
    if(!confirm(msg)) e.preventDefault();
    return;
  }
  if(!f.classList.contains('assign')) return;
  var slotFam = f.getAttribute('data-slotfam') || '';
  var el = f.querySelector('[name=spool]');
  if(!el) return;
  var id = parseInt(el.value, 10);
  if(!id) return;
  var fam = SPOOL_FAM[id];
  if(fam === undefined){
    if(!confirm('Spool #' + id + ' ist in Spoolman nicht aktiv vorhanden.\n\nTrotzdem absenden?')) e.preventDefault();
    return;
  }
  if(slotFam && fam && slotFam !== fam){
    if(!confirm('Material-Konflikt\n\nSpool #' + id + ' ist ' + fam + ', der Drucker meldet ' + slotFam + ' für diesen Slot.\n\nTrotzdem zuordnen?')) e.preventDefault();
  }
});

/* ---- Sanfte Aktualisierung: nur Inhalte tauschen, kein Seiten-Reload ---- */
var lastAct = 0;
['mousemove','mousedown','keydown','touchstart','wheel'].forEach(function(ev){
  document.addEventListener(ev, function(){ lastAct = Date.now(); }, {passive:true});
});
function userBusy(){
  if(Date.now() - lastAct < 4000) return true;
  var a=document.activeElement;
  return !!(a && (a.tagName==='INPUT' || a.tagName==='SELECT' || a.tagName==='TEXTAREA'));
}
async function softRefresh(){
  if(document.hidden || userBusy()) return;
  try{
    var r = await fetch(HOOK_URL, {cache:'no-store'});
    if(!r.ok) return;
    var txt = await r.text();
    var doc = new DOMParser().parseFromString(txt, 'text/html');
    ['dyn1','dyn-status','dyn2'].forEach(function(id){
      var nu=doc.getElementById(id), cur=document.getElementById(id);
      if(nu && cur) cur.innerHTML = nu.innerHTML;
    });
    var ns=doc.getElementById('statusline'), cs=document.getElementById('statusline');
    if(ns && cs) cs.textContent = ns.textContent;
    loadFam();
  }catch(e){ /* naechster Versuch */ }
}
setInterval(softRefresh, <?=$REFRESH_S * 1000?>);

/* ---- Kamera: WebRTC direkt vom Drucker (Signaling ueber IPS-Proxy) ---- */
var camPC = null, camRetry = null;
async function startCam(){
  var v=document.getElementById('camv');
  var hint=document.getElementById('camhint');
  if(!v) return;
  if(camPC){ try{camPC.close();}catch(e){} camPC=null; }
  try{
    var pc = new RTCPeerConnection();
    camPC = pc;
    pc.addTransceiver('video', {direction:'recvonly'});
    pc.ontrack = function(ev){
      v.srcObject = ev.streams[0];
      if(hint) hint.style.display='none';
    };
    pc.onconnectionstatechange = function(){
      if(['failed','disconnected','closed'].indexOf(pc.connectionState) >= 0){
        if(hint){ hint.textContent='Kamera getrennt – neuer Versuch …'; hint.style.display=''; }
        clearTimeout(camRetry);
        camRetry = setTimeout(startCam, 6000);
      }
    };
    var offer = await pc.createOffer();
    await pc.setLocalDescription(offer);
    await new Promise(function(res){
      if(pc.iceGatheringState==='complete') return res();
      var to=setTimeout(res, 2000);
      pc.addEventListener('icegatheringstatechange', function(){
        if(pc.iceGatheringState==='complete'){ clearTimeout(to); res(); }
      });
    });
    var r = await fetch(HOOK_URL+'?action=webrtc', {method:'POST', body: pc.localDescription.sdp});
    var sdp = await r.text();
    if(sdp.indexOf('v=0') !== 0) throw new Error(sdp.slice(0,90));
    await pc.setRemoteDescription({type:'answer', sdp: sdp});
  }catch(e){
    if(hint){ hint.textContent='Kamera nicht verfügbar ('+e.message+') – neuer Versuch in 10s'; hint.style.display=''; }
    clearTimeout(camRetry);
    camRetry = setTimeout(startCam, 10000);
  }
}
startCam();
</script>
</body></html>
<?php
    }
}
