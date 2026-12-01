<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/Document.php';

while (ob_get_level()) {
    ob_end_clean();
}


if (!isset($_SESSION['user_id']) || !User::isAdmin($_SESSION['user_id'])) {
    header("HTTP/1.1 403 Forbidden"); exit;
}

$rawUserId = $_GET['student_id'] ?? $_GET['user_id'] ?? null;
if (!$rawUserId) {
    header("HTTP/1.1 400 Bad Request"); exit("User ID required");
}

$allowedStatuses = ['all', 'Approved', 'Pending Approval', 'Pending Quality Check', 'Rejected'];
$rawStatus = $_GET['status'] ?? 'all';
$status = in_array($rawStatus, $allowedStatuses, true) ? $rawStatus : 'all';

// Enforce administrative access boundaries by role and department/faculty scope
$current_user = User::getById($_SESSION['user_id']);
$doc_owner = User::getByIdScoped($rawUserId, $current_user);

if (!$doc_owner) {
    header("HTTP/1.1 403 Forbidden");
    exit("Access denied: Target record is outside your administrative scope or does not exist.");
}

$user_id = (int)$doc_owner['id'];

$allDocs = Document::getDocumentsByUserId($user_id);

if ($status === 'all') {
    $docs = $allDocs;
} else {
    $docs = array_filter(
        $allDocs,
        fn($d) => $d['status'] === $status
    );
}

if (empty($docs)) {
    exit("No documents to download.");
}

$zip = new ZipArchive();
$tmpFile = tempnam(sys_get_temp_dir(), 'docs_') . '.zip';
if ($zip->open($tmpFile, ZipArchive::CREATE) !== true) {
    exit("Could not create ZIP archive.");
}

require_once __DIR__ . '/../utils/StoragePathResolver.php';

foreach ($docs as $doc) {
    if (($doc['file_scan_status'] ?? '') !== 'clean' || str_contains($doc['file_path'], '_staging')) {
        continue;
    }
    try {
        $path = StoragePathResolver::resolveAbsolutePath($doc['file_path']);
        if (is_file($path)) {
            $zip->addFile($path, basename($doc['file_name'] ?? $doc['file_path']));
        }
    } catch (Throwable $e) {
        continue;
    }
}

$zip->close();
if ($zip->status !== ZIPARCHIVE::ER_OK) {
    exit("ZIP close failed with status {$zip->status}");
}

$safeStatusSlug = match ($status) {
    'Approved'              => 'Approved',
    'Pending Approval'      => 'Pending_Approval',
    'Pending Quality Check' => 'Pending_Quality_Check',
    'Rejected'              => 'Rejected',
    default                 => 'all',
};
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="student_'
    . (int)$user_id . '_' . $safeStatusSlug . '.zip"');
header('Content-Length: ' . filesize($tmpFile));
header('Pragma: public');
header('Cache-Control: must-revalidate');
header('Expires: 0');

flush();

readfile($tmpFile);
@unlink($tmpFile);
exit;