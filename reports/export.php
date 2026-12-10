<?php
// Admin-only data download: one dataset (CSV or TXT) or everything (one TXT, or a ZIP of CSV files).
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../config/app.php';
require_once __DIR__.'/../includes/exports.php';
require_role(['admin']);

$sets = export_datasets();
$key = (string)($_GET['dataset'] ?? '');
$format = (string)($_GET['format'] ?? 'csv');
$from = export_date($_GET['from'] ?? '');
$to = export_date($_GET['to'] ?? '');
if ($from && $to && $from > $to) { [$from, $to] = [$to, $from]; }
$today = date('Y-m-d');
$range = ($from || $to) ? ' (' . ($from ?: 'start') . ' to ' . ($to ?: 'today') . ')' : '';

function send_headers(string $type, string $filename): void {
    header('Content-Type: ' . $type);
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
}

try {
    if ($key === 'all') {
        if ($format === 'zip') {
            if (!class_exists('ZipArchive')) { http_response_code(501); exit('ZIP is not available on this server. Download the all-data text file instead.'); }
            $tmp = tempnam(sys_get_temp_dir(), 'et');
            $zip = new ZipArchive();
            $zip->open($tmp, ZipArchive::OVERWRITE);
            foreach ($sets as $k => $d) {
                [$h, $rows] = export_run($pdo, $k, $from, $to);
                $fp = fopen('php://temp', 'r+'); fwrite($fp, "\xEF\xBB\xBF"); export_csv($h, $rows, $fp); rewind($fp);
                $zip->addFromString(sprintf('%s/%s.csv', str_replace(' ', '_', strtolower($d['group'])), $k), stream_get_contents($fp));
                fclose($fp);
            }
            $zip->close();
            send_headers('application/zip', "electrotrack_all_data_$today.zip");
            header('Content-Length: ' . filesize($tmp));
            readfile($tmp); unlink($tmp);
            exit;
        }
        send_headers('text/plain; charset=utf-8', "electrotrack_all_data_$today.txt");
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF" . "ELECTROTRACK - ALL DATA\r\nExported $today by " . current_user()['full_name'] . $range . "\r\n\r\n");
        $lastGroup = '';
        foreach ($sets as $k => $d) {
            if ($d['group'] !== $lastGroup) { $lastGroup = $d['group']; fwrite($out, "\r\n########  " . strtoupper($lastGroup) . "  ########\r\n\r\n"); }
            [$h, $rows] = export_run($pdo, $k, $from, $to);
            export_txt($d['title'], $h, $rows, $out);
            fwrite($out, "\r\n");
        }
        exit;
    }

    if (!isset($sets[$key]) || !in_array($format, ['csv', 'txt'], true)) { http_response_code(400); exit('Unknown download.'); }
    [$h, $rows] = export_run($pdo, $key, $from, $to);
    $name = "electrotrack_{$key}_$today";
    if ($format === 'csv') {
        send_headers('text/csv; charset=utf-8', "$name.csv");
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");            // lets Excel read the file as UTF-8
        export_csv($h, $rows, $out);
    } else {
        send_headers('text/plain; charset=utf-8', "$name.txt");
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        export_txt($sets[$key]['title'], $h, $rows, $out, 'exported ' . $today . $range);
    }
} catch (Throwable $e) {
    error_log($e->getMessage());
    if (!headers_sent()) http_response_code(500);
    exit('Could not create the download.');
}
