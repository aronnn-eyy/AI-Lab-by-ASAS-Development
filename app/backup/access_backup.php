<?php
/*
 * AI Lab by ASAS Development: Microsoft Access backup.
 * Copies the MySQL tables (pipeline_runs, agent_trace_logs) and the recent usage log into an Access database.
 *   1. Direct .accdb: built on the server through COM/ADOX. Needs PHP on Windows (XAMPP) with extension=com_dotnet
 *      and the Microsoft Access Database Engine (it is installed with Microsoft Access / Office).
 *   2. Access kit (works on any server, including Linux and phone servers): a ZIP with one CSV per table, a
 *      schema.ini and make-access-backup.vbs. Double-click the .vbs on a Windows PC to create the .accdb.
 */

// Column list per table: [name, Access type, schema.ini type]. The first column is the primary key.
const AB_SCHEMA = [
    'pipeline_runs' => [
        ['id', 'LONG', 'Long'], ['prompt', 'MEMO', 'Memo'], ['frontend_mode', 'TEXT(10)', 'Text Width 10'],
        ['stack', 'TEXT(20)', 'Text Width 20'], ['outage_sim', 'TEXT(10)', 'Text Width 10'], ['status', 'TEXT(10)', 'Text Width 10'],
        ['failover_used', 'LONG', 'Long'], ['created_at', 'DATETIME', 'DateTime'],
    ],
    'agent_trace_logs' => [
        ['id', 'LONG', 'Long'], ['run_id', 'LONG', 'Long'], ['step_no', 'LONG', 'Long'], ['agent', 'TEXT(20)', 'Text Width 20'],
        ['provider_requested', 'TEXT(10)', 'Text Width 10'], ['provider_used', 'TEXT(10)', 'Text Width 10'], ['failover_used', 'LONG', 'Long'],
        ['status', 'TEXT(10)', 'Text Width 10'], ['duration_ms', 'LONG', 'Long'], ['error_message', 'MEMO', 'Memo'],
        ['output', 'MEMO', 'Memo'], ['created_at', 'DATETIME', 'DateTime'],
    ],
    'usage_log' => [
        ['n', 'LONG', 'Long'], ['logged_at', 'DATETIME', 'DateTime'], ['provider', 'TEXT(20)', 'Text Width 20'], ['model', 'TEXT(120)', 'Text Width 120'],
        ['tokens_in', 'LONG', 'Long'], ['tokens_out', 'LONG', 'Long'], ['ms', 'LONG', 'Long'], ['ok', 'LONG', 'Long'], ['http_code', 'LONG', 'Long'],
    ],
];

function ab_com_ok(): bool { return PHP_OS_FAMILY === 'Windows' && class_exists('COM'); }

/** Rows of one table as numeric arrays in AB_SCHEMA column order. */
function ab_rows(string $t): Generator {
    if ($t === 'usage_log') {
        $d = json_decode((string)@file_get_contents(usage_dir() . '/usage.json'), true);
        $n = 0;
        foreach ((is_array($d) ? ($d['log'] ?? []) : []) as $e) {
            if (!is_array($e)) continue;
            yield [++$n, date('Y-m-d H:i:s', (int)($e['t'] ?? 0)), (string)($e['p'] ?? ''), (string)($e['m'] ?? ''),
                   (int)($e['in'] ?? 0), (int)($e['out'] ?? 0), (int)($e['ms'] ?? 0), !empty($e['ok']) ? 1 : 0, (int)($e['code'] ?? 0)];
        }
        return;
    }
    $pdo = db_secure();
    if (!$pdo || !isset(AB_SCHEMA[$t])) return;
    $cols = implode(',', array_map(fn($c) => '`' . $c[0] . '`', AB_SCHEMA[$t]));
    try { $q = $pdo->query("SELECT $cols FROM `$t` ORDER BY 1"); } catch (Throwable $e) { return; }   // table missing: skip it
    $q->setFetchMode(PDO::FETCH_NUM);
    foreach ($q as $r) {   // documents are stored encrypted: the backup you ask for here is written readable, so keep the file safe
        foreach (AB_SCHEMA[$t] as $i => $c) if (in_array($c[0], DB_SEALED[$t] ?? [], true)) $r[$i] = db_open($r[$i], $t . '.' . $c[0]);
        yield $r;
    }
}

function ab_count(string $t): int { $n = 0; foreach (ab_rows($t) as $_) $n++; return $n; }

function ab_status(): array {
    $c = [];
    foreach (array_keys(AB_SCHEMA) as $t) $c[$t] = ab_count($t);
    return ['db' => db() !== null, 'counts' => $c, 'com' => ab_com_ok(), 'zip' => class_exists('ZipArchive'), 'os' => PHP_OS_FAMILY];
}

function ab_ddl(string $t): string {
    $cols = array_map(fn($c) => '[' . $c[0] . '] ' . $c[1], AB_SCHEMA[$t]);
    $cols[0] .= ' NOT NULL';
    $cols[] = 'CONSTRAINT [pk_' . $t . '] PRIMARY KEY ([' . AB_SCHEMA[$t][0][0] . '])';
    return 'CREATE TABLE [' . $t . '] (' . implode(', ', $cols) . ')';
}

function ab_csv(string $t): string {
    $h = fopen('php://temp', 'w+');
    fputcsv($h, array_column(AB_SCHEMA[$t], 0), ',', '"', '');
    foreach (ab_rows($t) as $r) fputcsv($h, array_map(fn($v) => $v === null ? '' : (string)$v, $r), ',', '"', '');
    rewind($h); $s = stream_get_contents($h); fclose($h);
    return $s;
}

function ab_schema_ini(): string {
    $o = '';
    foreach (AB_SCHEMA as $t => $cols) {
        $o .= "[$t.csv]\r\nFormat=CSVDelimited\r\nColNameHeader=True\r\nCharacterSet=65001\r\nDateTimeFormat=yyyy-mm-dd hh:nn:ss\r\n";
        foreach ($cols as $i => $c) $o .= 'Col' . ($i + 1) . '=' . $c[0] . ' ' . $c[2] . "\r\n";
        $o .= "\r\n";
    }
    return $o;
}

function ab_vbs(): string {
    $q = fn($s) => '"' . str_replace('"', '""', $s) . '"';
    $L = [];
    $L[] = "' AI Lab by ASAS Development: builds an Access database from the CSV files in this folder.";
    $L[] = "' Double-click this file on a Windows PC. Needs the Microsoft Access Database Engine (installed with Microsoft Access / Office).";
    $L[] = 'Option Explicit';
    $L[] = 'Dim fso, sh, here, out, provs, p, used, cat, conn, i, t, msg, rs, sql, isMdb, ok, ddl, tables, cols';
    $L[] = 'Set fso = CreateObject("Scripting.FileSystemObject")';
    $L[] = 'Set sh = CreateObject("WScript.Shell")';
    $L[] = 'here = fso.GetParentFolderName(WScript.ScriptFullName)';
    $L[] = 'out = here & "\\AI-Lab-backup.accdb"';
    $L[] = 'If fso.FileExists(out) Then fso.DeleteFile out, True';
    $L[] = 'ok = False : isMdb = False';
    $L[] = 'provs = Array("Microsoft.ACE.OLEDB.16.0", "Microsoft.ACE.OLEDB.12.0")';
    $L[] = 'On Error Resume Next';
    $L[] = 'For Each p In provs';
    $L[] = '  Set cat = CreateObject("ADOX.Catalog")';
    $L[] = '  Err.Clear';
    $L[] = '  cat.Create "Provider=" & p & ";Data Source=" & out & ";"';
    $L[] = '  If Err.Number = 0 Then ok = True : used = p : Exit For';
    $L[] = '  Err.Clear';
    $L[] = 'Next';
    $L[] = 'If Not ok Then';
    $L[] = '  out = here & "\\AI-Lab-backup.mdb"';
    $L[] = '  If fso.FileExists(out) Then fso.DeleteFile out, True';
    $L[] = '  Set cat = CreateObject("ADOX.Catalog")';
    $L[] = '  Err.Clear';
    $L[] = '  cat.Create "Provider=Microsoft.Jet.OLEDB.4.0;Data Source=" & out & ";"';
    $L[] = '  If Err.Number = 0 Then ok = True : used = "Microsoft.Jet.OLEDB.4.0" : isMdb = True';
    $L[] = '  Err.Clear';
    $L[] = 'End If';
    $L[] = 'On Error GoTo 0';
    $L[] = 'If Not ok Then';
    $L[] = '  If WScript.Arguments.Count = 0 Then';
    $L[] = '    sh.Run """" & sh.ExpandEnvironmentStrings("%windir%") & "\\SysWOW64\\wscript.exe"" """ & WScript.ScriptFullName & """ x86", 1, False';
    $L[] = '    WScript.Quit';
    $L[] = '  End If';
    $L[] = '  MsgBox "Could not create an Access database." & vbCrLf & vbCrLf & "Install the free Microsoft Access Database Engine (2016 Redistributable) from microsoft.com, then run this file again.", 48, "AI Lab backup"';
    $L[] = '  WScript.Quit 1';
    $L[] = 'End If';
    $L[] = 'Set conn = CreateObject("ADODB.Connection")';
    $L[] = 'conn.Open "Provider=" & used & ";Data Source=" & out & ";"';
    $names = array_keys(AB_SCHEMA);
    foreach ($names as $t) $L[] = 'conn.Execute ' . $q(ab_ddl($t));
    $L[] = 'msg = ""';
    foreach ($names as $t) {
        $cols = implode(', ', array_map(fn($c) => '[' . $c[0] . ']', AB_SCHEMA[$t]));
        $L[] = 'conn.Execute "INSERT INTO [' . $t . '] (' . $cols . ') SELECT ' . $cols . ' FROM [Text;FMT=Delimited;HDR=Yes;DATABASE=" & here & "].[' . $t . '#csv]"';
        $L[] = 'Set rs = conn.Execute("SELECT COUNT(*) FROM [' . $t . ']")';
        $L[] = 'msg = msg & "' . $t . ': " & rs.Fields(0).Value & " rows" & vbCrLf';
    }
    $L[] = 'conn.Close';
    $L[] = 'MsgBox "Access backup created:" & vbCrLf & out & vbCrLf & vbCrLf & msg, 64, "AI Lab backup"';
    return implode("\r\n", $L) . "\r\n";
}

function ab_readme(array $counts): string {
    $r = "AI Lab by ASAS Development: Access backup kit\r\n\r\n";
    foreach ($counts as $t => $n) $r .= "  $t.csv: $n rows\r\n";
    $r .= "\r\nHow to create the Access database (Windows PC with Microsoft Access, or the free Access Database Engine):\r\n"
        . "1. Unzip this kit into a folder. Keep schema.ini, the .csv files and make-access-backup.vbs together.\r\n"
        . "2. Double-click make-access-backup.vbs.\r\n"
        . "3. AI-Lab-backup.accdb appears in the same folder. Open it in Access: tables pipeline_runs, agent_trace_logs and usage_log.\r\n\r\n"
        . "If it says the provider is missing, install \"Microsoft Access Database Engine 2016 Redistributable\" (use the 32-bit version if your Office is 32-bit), then run the file again.\r\n"
        . "The CSV files are UTF-8 and also open in Excel (Data > From Text/CSV) or can be imported into Access by hand (External Data > New Data Source > Text file).\r\n"
        . "To restore into MySQL instead, use phpMyAdmin > Import on the CSV files, or your own database.sql.\r\n";
    return $r;
}

/** Direct .accdb through COM/ADOX. Returns the path of the temp file. Throws on failure. */
function ab_build_accdb(): string {
    if (!ab_com_ok()) throw new RuntimeException('Direct .accdb needs PHP on Windows with extension=com_dotnet enabled. Use the Access kit instead.');
    $path = sys_get_temp_dir() . '\\ai-lab-backup-' . bin2hex(random_bytes(4)) . '.accdb';
    $path = str_replace('/', '\\', $path);
    $cat = null; $last = '';
    foreach (['Microsoft.ACE.OLEDB.16.0', 'Microsoft.ACE.OLEDB.12.0'] as $prov) {
        try { $cat = new COM('ADOX.Catalog', null, 65001); $cat->Create("Provider=$prov;Data Source=$path;"); $last = ''; break; }
        catch (Throwable $e) { $cat = null; $last = $e->getMessage(); }
    }
    if (!$cat) throw new RuntimeException('The Microsoft Access Database Engine is not installed (or is a different 32/64-bit build than PHP). Use the Access kit instead. ' . $last);
    $conn = $cat->ActiveConnection;
    try {
        foreach (array_keys(AB_SCHEMA) as $t) {
            $conn->Execute(ab_ddl($t));
            $rs = new COM('ADODB.Recordset', null, 65001);
            $rs->Open('SELECT * FROM [' . $t . ']', $conn, 1, 3);
            $names = array_column(AB_SCHEMA[$t], 0);
            foreach (ab_rows($t) as $row) {
                $rs->AddNew();
                foreach ($names as $i => $n) { if ($row[$i] !== null) $rs->Fields->Item($n)->Value = $row[$i]; }
                $rs->Update();
            }
            $rs->Close();
        }
    } finally { try { $conn->Close(); } catch (Throwable $e) {} }
    return $path;
}

function ab_kit_zip(): string {
    if (!class_exists('ZipArchive')) throw new RuntimeException('Enable extension=zip in php.ini to build the Access kit.');
    $tmp = tempnam(sys_get_temp_dir(), 'abk');
    $z = new ZipArchive();
    if ($z->open($tmp, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not create the ZIP file.');
    $counts = [];
    foreach (array_keys(AB_SCHEMA) as $t) { $z->addFromString("$t.csv", ab_csv($t)); $counts[$t] = ab_count($t); }
    $z->addFromString('schema.ini', ab_schema_ini());
    $z->addFromString('make-access-backup.vbs', ab_vbs());
    $z->addFromString('README.txt', ab_readme($counts));
    $z->close();
    return $tmp;
}

/** Sends the backup as a download. mode: accdb | kit. */
function ab_download(string $mode): void {
    set_time_limit(300);
    $stamp = date('Ymd-His');
    try {
        if ($mode === 'accdb') { $f = ab_build_accdb(); $name = "AI-Lab-backup-$stamp.accdb"; $type = 'application/msaccess'; }
        else { $f = ab_kit_zip(); $name = "AI-Lab-access-kit-$stamp.zip"; $type = 'application/zip'; }
    } catch (Throwable $e) {
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(['error' => $e->getMessage()]);
        return;
    }
    header('Content-Type: ' . $type);
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($f));
    header('Cache-Control: no-store');
    readfile($f);
    @unlink($f);
}
