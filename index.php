<?php
/**
 * SDO-MIR - Native PHP API Backend for cPanel (Zero Python Requirement).
 * Handles all REST endpoints natively in PHP with SQLite (PDO).
 */

error_reporting(0);
date_default_timezone_set('Asia/Manila');
ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

if (!function_exists('str_ends_with')) {
    function str_ends_with($haystack, $needle) {
        $len = strlen($needle);
        return $len === 0 || substr($haystack, -$len) === $needle;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle) {
        return strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_contains')) {
    function str_contains($haystack, $needle) {
        return $needle !== '' && mb_strpos($haystack, $needle) !== false;
    }
}

set_exception_handler(function($e) {
    @error_log('[SDO-MIR] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo json_encode(['error' => ['code' => 'server_error', 'message' => 'An unexpected server error occurred.', 'details' => (object)[]]]);
    exit;
});

if (session_status() === PHP_SESSION_NONE) {
    @ini_set('session.cookie_httponly', '1');
    @ini_set('session.use_only_cookies', '1');
    @ini_set('session.cookie_samesite', 'Lax');
    $sessionLifetime = 60 * 60 * 24;   // 24 hours
    $sessionDir = __DIR__ . '/../data/sessions';
    if (!is_dir($sessionDir)) {
        @mkdir($sessionDir, 0700, true);
    }
    if (is_dir($sessionDir) && is_writable($sessionDir)) {
        session_save_path($sessionDir);
    }
    @ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
    @ini_set('session.cookie_lifetime', (string)$sessionLifetime);
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if ($isHttps) {
        @ini_set('session.cookie_secure', '1');
    }
        // GET requests only read the session, so release the lock right away
    // (auth/me may create the CSRF token, so it keeps write access).
    $isReadOnlyRequest = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
        && trim((string)($_GET['endpoint'] ?? ''), '/') !== 'auth/me';
    if ($isReadOnlyRequest) {
        session_start(['read_and_close' => true]);
    } else {
        session_start();
    }
}

$dbPath = __DIR__ . '/../data/mir.sqlite3';
if (!file_exists($dbPath)) {
    http_response_code(500);
    echo json_encode(['error' => ['code' => 'database_missing', 'message' => 'Database file data/mir.sqlite3 not found.', 'details' => []]]);
    exit;
}

try {
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_TIMEOUT => 15]);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA busy_timeout = 15000;');
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA synchronous = NORMAL;');
} catch (Exception $e) {
    http_response_code(500);
    @error_log('[SDO-MIR] DB connect failed: ' . $e->getMessage());
    echo json_encode(['error' => ['code' => 'database_error', 'message' => 'Unable to connect to the database.', 'details' => (object)[]]]);
    exit;
}

// ---------------------------------------------------------------------
// Idempotent schema upgrade for CID Form 2: draft/submitted status + MOV files.
// Existing visits become 'draft'. Safe to run on every request.
// ---------------------------------------------------------------------
// CID Form 1 optional activity end date. Safe/idempotent on existing SQLite databases.
try {
    $rrCols = array_column($pdo->query("PRAGMA table_info(report_rows)")->fetchAll(), 'name');
    if ($rrCols && !in_array('activity_end_date', $rrCols, true)) {
        $pdo->exec("ALTER TABLE report_rows ADD COLUMN activity_end_date TEXT");
    }
} catch (Exception $e) {
    @error_log('[SDO-MIR] activity_end_date schema upgrade failed: ' . $e->getMessage());
}

// CID Form 2 multi-school and dynamic principal-signature support.
// This migration is idempotent and preserves all existing records.
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS visit_schools (id TEXT PRIMARY KEY, visit_id TEXT NOT NULL, school_id TEXT NULL, school_name TEXT NOT NULL DEFAULT '', school_code TEXT NOT NULL DEFAULT '', school_head TEXT NOT NULL DEFAULT '', designation TEXT NOT NULL DEFAULT '', signature_mode TEXT NOT NULL DEFAULT 'electronic', conforme_date TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, FOREIGN KEY (visit_id) REFERENCES visits(id) ON DELETE CASCADE)");
    $vsCols = array_column($pdo->query("PRAGMA table_info(visit_schools)")->fetchAll(), 'name');
    if (!in_array('signature_mode', $vsCols, true)) $pdo->exec("ALTER TABLE visit_schools ADD COLUMN signature_mode TEXT NOT NULL DEFAULT 'electronic'");
    if (!in_array('conforme_date', $vsCols, true)) $pdo->exec("ALTER TABLE visit_schools ADD COLUMN conforme_date TEXT");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_visit_schools_visit ON visit_schools(visit_id, sort_order)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS school_principals (school_code TEXT PRIMARY KEY, school_name TEXT NOT NULL, principal_name TEXT NOT NULL, designation TEXT NOT NULL DEFAULT 'School Principal', signature_key TEXT NULL, signature_updated_at TEXT NULL, updated_by TEXT NULL, updated_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS visit_school_signatures (id TEXT PRIMARY KEY, visit_id TEXT NOT NULL, school_code TEXT NOT NULL, principal_name TEXT NOT NULL, designation TEXT NOT NULL, signature_key TEXT NOT NULL, uploaded_by TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE(visit_id, school_code), FOREIGN KEY (visit_id) REFERENCES visits(id) ON DELETE CASCADE)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_visit_school_signatures_visit ON visit_school_signatures(visit_id)");
    $now = date('c');
    $seed = $pdo->prepare("INSERT OR IGNORE INTO school_principals (school_code,school_name,principal_name,designation,updated_at) VALUES (?,?,?,?,?)");
        $seed->execute(['136908','Alabang Elementary School — Main','Dr. Raul T. Felix','School Principal',$now]);
        $seed->execute(['228502','Filinvest Alabang Elementary School','Ms. Zyra A. Trimidal','School Head Designate',$now]);
        $seed->execute(['305470','Pedro E. Diaz High School','Dr. Antonio B. Rocha','School Principal',$now]);
        $seed->execute(['136899','Bayanan Elementary School — Main','Ms. Marie Ann R. Esmeria','Assistant School Principal II / OIC-School Head',$now]);
        $seed->execute(['136910','Bayanan Elementary School — Unit I','Dr. Jane May C. Valbuena','School Principal',$now]);
        $seed->execute(['136911','Buli Elementary School','Mr. John William B. Cajano','Head Teacher III / OIC-School Head',$now]);
        $seed->execute(['305471','Muntinlupa Business High School','Dr. Louie M. Valdez','Principal I',$now]);
        $seed->execute(['136912','Cupang Elementary School — Main','Ms. Alma O. Bituin','School Head Designate',$now]);
        $seed->execute(['136913','Cupang Elementary School — Annex','Ms. Maricel S. Lumio','School Principal',$now]);
        $seed->execute(['303450','Cupang Senior High School','Ms. Jocelyn A. Morales','Master Teacher II / OIC-School Head',$now]);
        $seed->execute(['136901','Itaas Elementary School','Ms. Maria Hazel B. Hernandez','School Principal',$now]);
        $seed->execute(['136903','Muntinlupa Elementary School','Dr. Shella C. Navarro','School Principal',$now]);
        $seed->execute(['305468','Muntinlupa National High School','Dr. Rosendo E. Sangalang','School Principal',$now]);
        $seed->execute(['228501','Poblacion Elementary School','Dr. Jennifer S. Joson','School Principal',$now]);
        $seed->execute(['320701','Poblacion National High School','Mr. Reynante H. Espeleta','School Principal',$now]);
        $seed->execute(['136904','Putatan Elementary School','Mr. Hilario G. Canasa','School Principal',$now]);
        $seed->execute(['136905',"Soldiers' Hills Elementary School",'Dr. Antonio C. Gagala','School Principal',$now]);
        $seed->execute(['136900','F. De Mesa Elementary School','Ms. Hayde F. Gucor','School Principal',$now]);
        $seed->execute(['500438','Lakeview Integrated School','Mr. Felipe W. Marapao Jr.','School Principal',$now]);
        $seed->execute(['136914','Sucat Elementary School — Main','Mr. Edizer S. Laqueo','School Principal',$now]);
        $seed->execute(['136915','Sucat ES Sitio Pagkakaisa — Annex','Ms. Mary Jane S. Dalugdug','School Principal',$now]);
        $seed->execute(['306389','Sucat Senior High School','Dr. Jay Boy E. Evano','School Principal',$now]);
        $seed->execute(['320702','Muntinlupa Business HS — Sucat Annex','Ms. Jinky DC Santos','School Principal',$now]);
        $seed->execute(['136909','Bagong Silang Elementary School','Mr. Arsenio S. Medenilla','School Head Designate',$now]);
        $seed->execute(['136906','Tunasan Elementary School','Mrs. Olivia G. Elloso','School Principal',$now]);
        $seed->execute(['136907','Victoria Homes Elementary School','Mr. Reynaldo O. Comisario','School Principal',$now]);
        $seed->execute(['305469','Muntinlupa Science High School','Dr. Ador B. Querubin','School Principal',$now]);
        $seed->execute(['320704','Tunasan National High School','Ms. Vilma S. Villoria','School Principal',$now]);
} catch (Exception $e) { @error_log('[SDO-MIR] CID Form 2 signature schema upgrade failed: ' . $e->getMessage()); }

function get_visit_schools(PDO $pdo, string $visitId, array $legacyVisit = []): array {
    $q=$pdo->prepare("SELECT vs.id,vs.school_id,vs.school_name,vs.school_code,COALESCE(NULLIF(vs.school_head,''),sp.principal_name,'') school_head,COALESCE(NULLIF(vs.designation,''),sp.designation,'') designation,vs.signature_mode,vs.conforme_date,vs.sort_order,sp.principal_name,sp.designation principal_designation,CASE WHEN vss.id IS NOT NULL OR sp.signature_key IS NOT NULL THEN 1 ELSE 0 END has_signature FROM visit_schools vs LEFT JOIN school_principals sp ON sp.school_code=vs.school_code LEFT JOIN visit_school_signatures vss ON vss.visit_id=vs.visit_id AND vss.school_code=vs.school_code WHERE vs.visit_id=? ORDER BY vs.sort_order,vs.id");
    $q->execute([$visitId]); $rows=$q->fetchAll();
    if (!$rows && ($legacyVisit['school_name'] ?? '') !== '') $rows[]=['id'=>null,'school_id'=>$legacyVisit['school_id']??null,'school_name'=>$legacyVisit['school_name']??'','school_code'=>$legacyVisit['school_code']??'','school_head'=>$legacyVisit['school_head']??'','designation'=>$legacyVisit['designation']??'','signature_mode'=>'electronic','conforme_date'=>$legacyVisit['conforme_date']??null,'sort_order'=>0,'has_signature'=>0];
    foreach($rows as &$r) $r['has_signature']=(bool)($r['has_signature']??false); unset($r);
    return $rows;
}
function save_visit_schools(PDO $pdo, string $visitId, array $schools): void {
    $incomingCodes=[]; foreach($schools as $x){$c=trim((string)($x['school_code']??''));if($c!=='')$incomingCodes[]=$c;}
    $old=$pdo->prepare("SELECT school_code,signature_key FROM visit_school_signatures WHERE visit_id=?");$old->execute([$visitId]);
    foreach($old->fetchAll() as $sig){
        if(!in_array($sig['school_code'],$incomingCodes,true)){
            $pdo->prepare("DELETE FROM visit_school_signatures WHERE visit_id=? AND school_code=?")->execute([$visitId,$sig['school_code']]);
            $g=$pdo->prepare("SELECT 1 FROM school_principals WHERE signature_key=?");$g->execute([$sig['signature_key']]);
            if(!$g->fetchColumn()){ $fp=__DIR__.'/../data/files/'.$sig['signature_key']; if(is_file($fp)) @unlink($fp); }
        }
    }
    $pdo->prepare("DELETE FROM visit_schools WHERE visit_id=?")->execute([$visitId]);
    $ins=$pdo->prepare("INSERT INTO visit_schools (id,visit_id,school_id,school_name,school_code,school_head,designation,signature_mode,conforme_date,sort_order,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)"); $now=date('c');
    foreach(array_values($schools) as $i=>$x){ $name=trim((string)($x['school_name']??'')); if($name==='') continue; $ins->execute([!empty($x['id'])?$x['id']:generate_uuid(),$visitId,!empty($x['school_id'])?$x['school_id']:null,$name,$x['school_code']??'',$x['school_head']??'',$x['designation']??'',($x['signature_mode']??'electronic')==='physical'?'physical':'electronic',!empty($x['conforme_date'])?$x['conforme_date']:null,$i,$now,$now]); }
}
function require_visit_access(PDO $pdo, string $visitId, array $user): array {
    $st=$pdo->prepare("SELECT id,owner_id,status FROM visits WHERE id=?"); $st->execute([$visitId]); $v=$st->fetch();
    if(!$v) error_response(404,'not_found','Visit not found.');
    if((string)$v['owner_id']!==(string)$user['id'] && !is_admin_role($user['role'])) error_response(403,'forbidden','You do not have permission to access this visit.');
    return $v;
}
function signature_upload_bytes(): array {
    // XHR PUT multipart uploads are not populated into $_FILES by PHP on many shared-hosting setups.
    // Parse the raw multipart body for PUT, while keeping normal $_FILES support for hosts that provide it.
    $bytes=null; $name='signature.png';
    if(!empty($_FILES['file']) && $_FILES['file']['error']===UPLOAD_ERR_OK){
        $name=(string)$_FILES['file']['name']; $bytes=file_get_contents($_FILES['file']['tmp_name']);
    } else {
        $raw=file_get_contents('php://input'); $ct=$_SERVER['CONTENT_TYPE']??'';
        if($raw!=='' && preg_match('/boundary=(?:"([^"]+)"|([^;]+))/i',$ct,$bm)){
            $boundary=$bm[1]!==''?$bm[1]:trim($bm[2]);
            foreach(explode('--'.$boundary,$raw) as $part){
                if(stripos($part,'name="file"')===false) continue;
                if(preg_match('/filename="([^"]*)"/i',$part,$nm)) $name=$nm[1]?:$name;
                $pos=strpos($part,"

"); if($pos===false) continue;
                $bytes=substr($part,$pos+4); $bytes=preg_replace('/
$/','',$bytes); break;
            }
        }
    }
    if($bytes===null || $bytes==='') error_response(422,'validation_failed','Choose a PNG or JPG signature image.',['file'=>'Signature image is required.']);
    if(strlen($bytes)>2*1024*1024) error_response(422,'validation_failed','Signature must be under 2 MB.',['file'=>'File too large.']);
    // Canvas drawings are PNG blobs but their browser-generated filename may not carry an extension.
    $isPng=substr($bytes,0,8)==="\x89PNG\r\n\x1a\n";
    $isJpeg=substr($bytes,0,3)==="\xFF\xD8\xFF";
    if(!$isPng && !$isJpeg) error_response(422,'validation_failed','Signature must be a valid PNG or JPG.',['file'=>'Invalid signature image.']);
    $ext=$isPng?'png':'jpg';
    return [$bytes,$ext];
}

$schemaFlag = __DIR__ . '/../data/.schema_v1';
if (!file_exists($schemaFlag)) try {
    // Soft delete marker for users (audit_logs is append-only, so deleted accounts are kept, hidden and disabled).
    $uCols = array_column($pdo->query("PRAGMA table_info(users)")->fetchAll(), 'name');
    if ($uCols && !in_array('deleted_at', $uCols, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN deleted_at TEXT");
    }
    $rCols = array_column($pdo->query("PRAGMA table_info(report_rows)")->fetchAll(), 'name');
    if ($rCols && !in_array('activity_text', $rCols, true)) {
        $pdo->exec("ALTER TABLE report_rows ADD COLUMN activity_text TEXT");
    }
    $vCols = array_column($pdo->query("PRAGMA table_info(visits)")->fetchAll(), 'name');
    if ($vCols) {
        if (!in_array('status', $vCols, true)) {
            $pdo->exec("ALTER TABLE visits ADD COLUMN status TEXT NOT NULL DEFAULT 'draft'");
        }
        if (!in_array('submitted_at', $vCols, true)) {
            $pdo->exec("ALTER TABLE visits ADD COLUMN submitted_at TEXT");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS visit_mov_files (
            id TEXT PRIMARY KEY,
            visit_id TEXT NOT NULL REFERENCES visits(id) ON DELETE CASCADE,
            original_name TEXT NOT NULL,
            extension TEXT NOT NULL,
            mime_type TEXT NOT NULL,
            size_bytes INTEGER NOT NULL,
            sha256 TEXT NOT NULL,
            storage_key TEXT NOT NULL,
            uploaded_by TEXT,
            created_at TEXT NOT NULL
        )");
        $mCols = array_column($pdo->query("PRAGMA table_info(visit_mov_files)")->fetchAll(), 'name');
        if (!in_array('indicator_id', $mCols, true)) {
            $pdo->exec("ALTER TABLE visit_mov_files ADD COLUMN indicator_id TEXT");
        }
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_visit_mov_files_visit ON visit_mov_files(visit_id)");
    }
    @file_put_contents($schemaFlag, date('c'));
} catch (Exception $e) {
    @error_log('[SDO-MIR] Schema upgrade failed: ' . $e->getMessage());
}

// =====================================================================
// HELPER FUNCTIONS
// =====================================================================

function json_response($data, $meta = null, $status = 200) {
    http_response_code($status);
    $payload = ['data' => $data];
    if ($meta !== null) {
        $payload['meta'] = $meta;
    }
    echo json_encode($payload);
    exit;
}

function error_response($status, $code, $message, $details = []) {
    http_response_code($status);
    echo json_encode(['error' => ['code' => $code, 'message' => $message, 'details' => (object)$details]]);
    exit;
}

function get_json_body() {
    $raw = file_get_contents('php://input');
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function generate_uuid() {
    return sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        random_int(0, 0xffff), random_int(0, 0xffff),
        random_int(0, 0xffff),
        random_int(0, 0x0fff) | 0x4000,
        random_int(0, 0x3fff) | 0x8000,
        random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
    );
}

// Accounts listed here act as DEVELOPER (full access + only ones who can delete users / reset passwords).
// They stay "admin" in the database; the developer role is applied by email.
const DEV_EMAILS = ['eironn3@deped.gov.ph', 'may.borjal002@deped.gov.ph'];

function dev_role($role, $email) {
    return ($role === 'admin' && in_array(strtolower((string)$email), DEV_EMAILS, true)) ? 'developer' : $role;
}

function is_admin_role($role) {
    return in_array($role, ['admin', 'developer'], true);
}

function is_developer_session() {
    return !empty($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'developer';
}

function require_developer() {
    $user = require_auth();
    if ($user['role'] !== 'developer') {
        error_response(403, 'forbidden', 'Only the developer can perform this action.');
    }
    return $user;
}

function temp_password() {
    return 'Deped@' . random_int(100000, 999999);
}

// Matches the UI hint: at least 10 chars with upper, lower and a digit.
function password_error($pw) {
    if (strlen($pw) < 10) return 'Use at least 10 characters.';
    if (!preg_match('/[A-Z]/', $pw) || !preg_match('/[a-z]/', $pw) || !preg_match('/\d/', $pw)) {
        return 'Use upper and lower case letters and at least one number.';
    }
    return null;
}

function get_csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf_token'];
}

function verify_password_hash($password, $stored_hash) {
    if (strpos($stored_hash, '$2y$') === 0 || strpos($stored_hash, '$2a$') === 0 || strpos($stored_hash, '$2b$') === 0) {
        return password_verify($password, $stored_hash);
    }
    if (strpos($stored_hash, 'pbkdf2:sha256:') === 0) {
        $parts = explode('$', $stored_hash);
        if (count($parts) >= 3) {
            $method_parts = explode(':', $parts[0]);
            $iterations = isset($method_parts[2]) ? (int)$method_parts[2] : 600000;
            $salt = $parts[1];
            $expected = $parts[2];
            $computed = hash_pbkdf2('sha256', $password, $salt, $iterations, 0, false);
            return hash_equals($expected, $computed);
        }
    }
    return false;
}

function format_user($row) {
    if (!$row) return null;
    return [
        'id' => $row['id'],
        'email' => $row['email'],
        'full_name' => $row['full_name'],
        'role' => dev_role($row['role'] ?? 'employee', $row['email']),
        'position_id' => $row['position_id'] ?? null,
        'position_name' => $row['position_name'] ?? null,
        'office_id' => $row['office_id'] ?? null,
        'office_name' => $row['office_name'] ?? null,
        'is_active' => (bool)$row['is_active'],
        'must_change_password' => (bool)($row['must_change_password'] ?? 0),
        'has_signature' => (bool)($row['has_signature'] ?? 0),
    ];
}

function format_user_with_activity($row) {
    if (!$row) return null;
    $reports = [
        'draft' => (int)($row['reports_draft'] ?? 0),
        'submitted' => (int)($row['reports_submitted'] ?? 0),
        'noted' => (int)($row['reports_noted'] ?? 0),
        'approved' => (int)($row['reports_approved'] ?? 0),
    ];
    $reportsTotal = array_sum($reports);
    return [
        'id' => $row['id'],
        'email' => $row['email'],
        'full_name' => $row['full_name'],
        'role' => dev_role($row['role'] ?? 'employee', $row['email']),
        'position_id' => $row['position_id'] ?? null,
        'position_name' => $row['position_name'] ?? null,
        'office_id' => $row['office_id'] ?? null,
        'office_name' => $row['office_name'] ?? null,
        'is_active' => (bool)$row['is_active'],
        'must_change_password' => (bool)($row['must_change_password'] ?? 0),
        'has_signature' => (bool)($row['has_signature'] ?? 0),
        'created_at' => $row['created_at'],
        'updated_at' => $row['updated_at'] ?? $row['created_at'],
        'activity' => [
            'reports' => $reports,
            'reports_total' => $reportsTotal,
            'visits_total' => (int)($row['visits_total'] ?? 0),
            'files_total' => (int)($row['files_total'] ?? 0),
            'last_login_at' => $row['last_login_at'] ?? null,
            'last_activity_at' => $row['last_activity_at'] ?? null,
        ]
    ];
}

function get_user_full($userId) {
    global $pdo;
    $stmt = $pdo->prepare("
        SELECT u.id, u.email, u.full_name, u.is_active, u.must_change_password, u.created_at, u.updated_at,
               u.position_id, u.office_id, u.position_title,
               r.code AS role,
               COALESCE(p.name, NULLIF(u.position_title, '')) AS position_name,
               o.name AS office_name,
               EXISTS (SELECT 1 FROM user_signatures s WHERE s.user_id = u.id) AS has_signature,
               (SELECT COUNT(*) FROM reports x WHERE x.owner_id = u.id AND x.status = 'draft') AS reports_draft,
               (SELECT COUNT(*) FROM reports x WHERE x.owner_id = u.id AND x.status = 'submitted') AS reports_submitted,
               (SELECT COUNT(*) FROM reports x WHERE x.owner_id = u.id AND x.status = 'noted') AS reports_noted,
               (SELECT COUNT(*) FROM reports x WHERE x.owner_id = u.id AND x.status = 'approved') AS reports_approved,
               (SELECT COUNT(*) FROM visits v WHERE v.owner_id = u.id) AS visits_total,
               (SELECT COUNT(*) FROM mov_files m WHERE m.uploaded_by = u.id) AS files_total,
               (SELECT MAX(a.created_at) FROM audit_logs a WHERE a.user_id = u.id AND a.action = 'auth.login') AS last_login_at,
               (SELECT MAX(a.created_at) FROM audit_logs a WHERE a.user_id = u.id AND a.action != 'auth.login_failed') AS last_activity_at
        FROM users u
        JOIN roles r ON r.id = u.role_id
        LEFT JOIN positions p ON p.id = u.position_id
        LEFT JOIN offices o ON o.id = u.office_id
        WHERE u.id = ?
    ");
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ? format_user_with_activity($row) : null;
}

function record_audit_log($action, $entityType, $entityId = null, $metadata = null, $userId = null) {
    global $pdo;
    try {
        if ($userId === null && !empty($_SESSION['user']['id'])) {
            $userId = $_SESSION['user']['id'];
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $metaJson = $metadata !== null ? json_encode($metadata) : null;
        $stmt = $pdo->prepare("INSERT INTO audit_logs (id, user_id, action, entity_type, entity_id, metadata, ip_address, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([generate_uuid(), $userId, $action, $entityType, $entityId, $metaJson, $ip, date('c')]);
    } catch (Exception $e) {
        // Silently ignore logging errors
    }
}

function require_auth() {
    global $pdo;
    if (empty($_SESSION['user']['id'])) {
        error_response(401, 'unauthorized', 'Authentication is required.');
    }
    $stmt = $pdo->prepare("
        SELECT u.id, u.email, u.full_name, u.is_active, u.must_change_password,
               u.position_id, u.role_id, u.office_id, u.position_title,
               r.code AS role,
               COALESCE(p.name, NULLIF(u.position_title, '')) AS position_name,
               o.name AS office_name,
               EXISTS (SELECT 1 FROM user_signatures s WHERE s.user_id = u.id) AS has_signature
        FROM users u
        JOIN roles r ON r.id = u.role_id
        LEFT JOIN positions p ON p.id = u.position_id
        LEFT JOIN offices o ON o.id = u.office_id
        WHERE u.id = ?
    ");
    $stmt->execute([$_SESSION['user']['id']]);
    $row = $stmt->fetch();
    if (!$row || !$row['is_active']) {
        unset($_SESSION['user']);
        error_response(401, 'unauthorized', 'Account is deactivated or does not exist.');
    }
    $fresh = format_user($row);
    $_SESSION['user'] = $fresh;
    return $fresh;
}

function require_admin() {
    $user = require_auth();
    if (!is_admin_role($user['role'])) {
        error_response(403, 'forbidden', 'You do not have permission to perform this action.');
    }
    return $user;
}

function verify_csrf() {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) return;
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $known = $_SESSION['csrf_token'] ?? '';
    if ($known === '' || !is_string($sent) || !hash_equals($known, $sent)) {
        error_response(403, 'csrf_failed', 'Your session has expired. Please refresh the page and try again.');
    }
}

function load_report_basic($reportId) {
    global $pdo;
    $st = $pdo->prepare("SELECT id, owner_id, status, version FROM reports WHERE id = ?");
    $st->execute([$reportId]);
    $row = $st->fetch();
    if (!$row) {
        error_response(404, 'not_found', 'Report not found.');
    }
    return $row;
}

// Owner and admin can view everything; reviewer/approver see reports at their stage onwards.
function can_view_report($rep, $user) {
    if ((string)$rep['owner_id'] === (string)$user['id'] || is_admin_role($user['role'])) return true;
    if ($user['role'] === 'reviewer') return in_array($rep['status'], ['submitted', 'noted', 'approved'], true);
    if ($user['role'] === 'approver') return in_array($rep['status'], ['noted', 'approved'], true);
    return false;
}

function require_report_view($rep, $user) {
    if (!can_view_report($rep, $user)) {
        error_response(403, 'forbidden', 'You do not have permission to view this report.');
    }
}

// Only the owner (or admin) may change a report, and only while it is a draft.
function require_report_editable($rep, $user) {
    if ((string)$rep['owner_id'] !== (string)$user['id'] && !is_admin_role($user['role'])) {
        error_response(403, 'forbidden', 'You cannot modify another user\'s report.');
    }
    if ($rep['status'] !== 'draft') {
        error_response(409, 'conflict', 'Only draft reports can be modified. Ask the reviewer to return it first.');
    }
}

function upload_rules() {
    global $pdo;
    $max = 10;
    $defaults = ['pdf', 'png', 'jpg', 'jpeg', 'jfif', 'gif', 'webp', 'bmp', 'heic', 'heif', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'txt', 'zip', 'mp4', 'mov'];
    $allowed = $defaults;
    foreach ($pdo->query("SELECT key, value FROM settings")->fetchAll() as $r) {
        if ($r['key'] === 'max_upload_mb') {
            $v = (int)trim($r['value'], "'\"");
            if ($v > 0) $max = $v;
        } elseif ($r['key'] === 'allowed_extensions') {
            $raw = trim($r['value']);
            $list = json_decode($raw, true);
            if (!is_array($list)) $list = explode(',', trim($raw, "[]'\""));
            $list = array_values(array_filter(array_map(function($x) { return strtolower(trim($x, " .'\"")); }, $list)));
            // Union with the defaults so an old/narrow DB setting never blocks PDF, Word, Excel, etc.
            if ($list) $allowed = array_values(array_unique(array_merge($defaults, $list)));
        }
    }
    // Never allow anything executable / script-capable, whatever the setting says.
    $blocked = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'html', 'htm', 'xhtml', 'svg', 'js', 'mjs', 'exe', 'sh', 'bat', 'cmd', 'htaccess'];
    $allowed = array_values(array_diff($allowed, $blocked));
    return [$max, $allowed];
}

function canonical_mime_for_extension($ext) {
    $map = [
        'pdf'  => 'application/pdf',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'jfif' => 'image/jpeg',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'bmp'  => 'image/bmp',
        'heic' => 'image/heic',
        'heif' => 'image/heif',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'  => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt'  => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'csv'  => 'text/csv',
        'txt'  => 'text/plain',
        'zip'  => 'application/zip',
        'mp4'  => 'video/mp4',
        'mov'  => 'video/quicktime',
    ];
    return $map[$ext] ?? 'application/octet-stream';
}

// Checks the file's real leading bytes against its extension (does not rely on the
// fileinfo extension, which is often missing or inaccurate on shared hosting).
function mime_matches_extension($ext, $mime, $path = null) {
    $head = '';
    if ($path && is_readable($path)) {
        $fh = @fopen($path, 'rb');
        if ($fh) { $head = (string)fread($fh, 16); fclose($fh); }
    }
    if ($head === '') {
        // Cannot inspect bytes: fall back to extension only.
        return true;
    }
    $starts = function($sig) use ($head) { return strncmp($head, $sig, strlen($sig)) === 0; };
    switch ($ext) {
        case 'pdf':
            // Some generators put a few bytes before %PDF; allow it within the first 1 KB.
            if ($starts('%PDF')) return true;
            $fh = @fopen($path, 'rb');
            $chunk = $fh ? (string)fread($fh, 1024) : '';
            if ($fh) fclose($fh);
            return strpos($chunk, '%PDF-') !== false;
        case 'png':  return $starts("\x89PNG");
        case 'jpg':
        case 'jpeg':
        case 'jfif': return $starts("\xFF\xD8\xFF");
        case 'gif':  return $starts('GIF8');
        case 'bmp':  return $starts('BM');
        case 'webp': return $starts('RIFF') && substr($head, 8, 4) === 'WEBP';
        case 'heic':
        case 'heif':
        case 'mp4':
        case 'mov':  return substr($head, 4, 4) === 'ftyp' || substr($head, 4, 4) === 'moov' || substr($head, 4, 4) === 'wide' || substr($head, 4, 4) === 'mdat';
        case 'docx':
        case 'xlsx':
        case 'pptx':
        case 'zip':  return $starts('PK');
        case 'doc':
        case 'xls':
        case 'ppt':  return $starts("\xD0\xCF\x11\xE0") || $starts('PK') || $starts('{\\rtf') || $starts('<?xml');
        default:     return true; // csv, txt and other admin-allowed types: extension check only
    }
}

function upload_error_message($code) {
    switch ($code) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return 'The file is larger than the server upload limit (' . ini_get('upload_max_filesize') . '). Please upload a smaller file.';
        case UPLOAD_ERR_PARTIAL:  return 'The upload was interrupted. Please try again.';
        case UPLOAD_ERR_NO_FILE:  return 'No file was uploaded.';
        case UPLOAD_ERR_NO_TMP_DIR:
        case UPLOAD_ERR_CANT_WRITE:
        case UPLOAD_ERR_EXTENSION: return 'The server could not store the uploaded file. Please contact the administrator.';
        default: return 'Upload failed.';
    }
}

function get_report_signatures($pdo, $reportId, $version, $reportOwnerName, $reportPositionName) {
    $sigStmt = $pdo->prepare("SELECT role, signer_name, signer_position, signed_at, id AS signature_id FROM report_signatures WHERE report_id = ? AND report_version = ?");
    $sigStmt->execute([$reportId, $version]);
    $signed = [];
    foreach ($sigStmt->fetchAll() as $s) {
        $signed[$s['role']] = $s;
    }

    $roles = ['prepared', 'noted', 'approved'];
    $signatures = [];
    foreach ($roles as $r) {
        if (isset($signed[$r])) {
            $item = $signed[$r];
            $signatures[$r] = [
                'signed' => true,
                'name' => $item['signer_name'],
                'position' => $item['signer_position'] ?: null,
                'signed_at' => $item['signed_at'],
                'signature_id' => $item['signature_id'] ?: null,
            ];
        } else {
            $name = null;
            $pos = null;
            if ($r === 'prepared') {
                $name = $reportOwnerName;
                $pos = $reportPositionName;
                // Allow the report view to show the owner's uploaded e-signature even before submission.
                $ownerStmt = $pdo->prepare("SELECT owner_id FROM reports WHERE id = ?");
                $ownerStmt->execute([$reportId]);
                $ownerId = $ownerStmt->fetchColumn();
                $ownerSigStmt = $pdo->prepare("SELECT storage_key FROM user_signatures WHERE user_id = ?");
                $ownerSigStmt->execute([$ownerId]);
                $ownerSigKey = $ownerSigStmt->fetchColumn();
            } elseif ($r === 'noted') {
                $name = 'Violeta M. Gonzales, CESO VI';
                $pos = 'Schools Division Superintendent (SDS)';
                $rev = $pdo->query("SELECT u.full_name, COALESCE(p.name, u.position_title) AS position_name FROM users u JOIN roles ro ON ro.id = u.role_id LEFT JOIN positions p ON p.id = u.position_id WHERE ro.code = 'reviewer' AND u.is_active = 1 LIMIT 1")->fetch();
                if ($rev && empty($name)) { $name=$rev['full_name']; $pos=$rev['position_name']; }
            } elseif ($r === 'approved') {
                $name = 'Florante C. Marmeto, EdD';
                $pos = 'Chief Education Supervisor - CID';
                $app = $pdo->query("SELECT u.full_name, COALESCE(p.name, u.position_title) AS position_name FROM users u JOIN roles ro ON ro.id = u.role_id LEFT JOIN positions p ON p.id = u.position_id WHERE ro.code = 'approver' AND u.is_active = 1 LIMIT 1")->fetch();
                if ($app && empty($name)) { $name=$app['full_name']; $pos=$app['position_name']; }
            }
            $signatures[$r] = [
                'signed' => false,
                'name' => $name,
                'position' => $pos,
                'signed_at' => null,
                'signature_id' => null,
                'signature_url' => ($r === 'prepared' && !empty($ownerSigKey)) ? 'me/signature' : null,
            ];
        }
    }
    return (object)$signatures;
}

function present_visit($row, $cert = null) {
    return [
        'id' => $row['id'],
        'owner_id' => $row['owner_id'],
        'owner_name' => $row['owner_name'] ?? '',
        'school_id' => $row['school_id'] ?? null,
        'school_name' => $row['school_name'] ?? '',
        'school_code' => $row['school_code'] ?? '',
        'visit_date' => $row['visit_date'],
        'school_head' => $row['school_head'] ?? '',
        'designation' => $row['designation'] ?? '',
        'visitor_name' => $row['visitor_name'] ?? '',
        'visitor_position' => $row['visitor_position'] ?? '',
        'term_focus' => $row['term_focus'] ?? null,
        'term_phase' => $row['term_phase'] ?? null,
        'key_stages' => is_string($row['key_stages']) ? (json_decode($row['key_stages'], true) ?: []) : ($row['key_stages'] ?: []),
        'areas_of_concern' => is_string($row['areas_of_concern']) ? (json_decode($row['areas_of_concern'], true) ?: []) : ($row['areas_of_concern'] ?: []),
        'mandated_reforms' => is_string($row['mandated_reforms']) ? (json_decode($row['mandated_reforms'], true) ?: []) : ($row['mandated_reforms'] ?: []),
        'other_concerns' => $row['other_concerns'] ?? '',
        'observations' => $row['observations'] ?? '',
        'ta_provided' => $row['ta_provided'] ?? '',
        'action_plan' => $row['action_plan'] ?? '',
        'prepared_date' => $cert['prepared_date'] ?? null,
        'conforme_date' => $cert['conforme_date'] ?? null,
        'status' => $row['status'] ?? 'draft',
        'submitted_at' => $row['submitted_at'] ?? null,
        'lock_version' => (int)($row['lock_version'] ?? 1),
        'created_at' => $row['created_at'],
        'updated_at' => $row['updated_at'],
    ];
}

function visit_mov_list($pdo, $visitId) {
    $st = $pdo->prepare("SELECT id, indicator_id, original_name, extension, mime_type, size_bytes, created_at, 1 AS previewable FROM visit_mov_files WHERE visit_id = ? ORDER BY created_at");
    $st->execute([$visitId]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['size_bytes'] = (int)$r['size_bytes'];
        $r['previewable'] = true;
    }
    unset($r);
    return $rows;
}

function get_visit_components_and_responses($pdo, $visitId) {
    $compRows = $pdo->query("SELECT code, name, subtitle, objective FROM visit_components ORDER BY sort_order")->fetchAll();
    $indRows = $pdo->query("SELECT id, component_code, code, text, is_active FROM visit_indicators ORDER BY component_code, sort_order")->fetchAll();
    
    $responses = [];
    if ($visitId) {
        $respStmt = $pdo->prepare("SELECT indicator_id, status, remarks FROM visit_responses WHERE visit_id = ?");
        $respStmt->execute([$visitId]);
        $responses = $respStmt->fetchAll();
    }
    $answered = array_flip(array_column($responses, 'indicator_id'));

    $components = [];
    foreach ($compRows as $c) {
        $cIndicators = [];
        foreach ($indRows as $ind) {
            if ($ind['component_code'] === $c['code'] && (!empty($ind['is_active']) || isset($answered[$ind['id']]))) {
                $cIndicators[] = [
                    'id' => $ind['id'],
                    'code' => $ind['code'],
                    'text' => $ind['text']
                ];
            }
        }
        $components[] = [
            'code' => $c['code'],
            'name' => $c['name'],
            'subtitle' => $c['subtitle'],
            'objective' => $c['objective'],
            'indicators' => $cIndicators
        ];
    }

    $formattedResponses = [];
    foreach ($responses as $r) {
        $formattedResponses[] = [
            'indicator_id' => $r['indicator_id'],
            'status' => $r['status'],
            'remarks' => $r['remarks'] ?? ''
        ];
    }

    return [$components, $formattedResponses];
}

// Determine endpoint and method
$method = $_SERVER['REQUEST_METHOD'];
$endpoint = '';

if (isset($_GET['endpoint'])) {
    $endpoint = trim($_GET['endpoint'], '/');
} else {
    $uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $endpoint = preg_replace('#^.*?/api/v1/#', '', $uri);
    $endpoint = trim($endpoint, '/');
}

// CSRF: every state-changing request (except the pre-login ones) must carry the session token.
if (!in_array($endpoint, ['auth/login', 'auth/register'], true)) {
    verify_csrf();
}

// =====================================================================
// AUTHENTICATION & PROFILE
// =====================================================================

if ($method === 'GET' && $endpoint === 'auth/me') {
    $user = null;
    if (!empty($_SESSION['user']['id'])) {
        $uStmt = $pdo->prepare("
            SELECT u.id, u.email, u.full_name, u.is_active, u.must_change_password,
                   u.position_id, u.role_id, u.office_id, u.position_title,
                   r.code AS role,
                   COALESCE(p.name, NULLIF(u.position_title, '')) AS position_name,
                   o.name AS office_name,
                   EXISTS (SELECT 1 FROM user_signatures s WHERE s.user_id = u.id) AS has_signature
            FROM users u
            JOIN roles r ON r.id = u.role_id
            LEFT JOIN positions p ON p.id = u.position_id
            LEFT JOIN offices o ON o.id = u.office_id
            WHERE u.id = ?
        ");
        $uStmt->execute([$_SESSION['user']['id']]);
        $uRow = $uStmt->fetch();
        if ($uRow && $uRow['is_active']) {
            $user = format_user($uRow);
            $_SESSION['user'] = $user;
        } else {
            unset($_SESSION['user']);
        }
    }
    json_response(['user' => $user, 'csrf_token' => get_csrf_token()]);
}

if ($method === 'GET' && $endpoint === 'auth/offices') {
    $stmt = $pdo->query("SELECT id, name FROM offices WHERE is_active = 1 ORDER BY sort_order, name");
    json_response($stmt->fetchAll());
}

if ($method === 'POST' && $endpoint === 'auth/login') {
    $body = get_json_body();
    $email = strtolower(trim($body['email'] ?? ''));
    $password = (string)($body['password'] ?? '');

    if (!$email || !$password) {
        error_response(422, 'validation_failed', 'Email and password are required.', ['email' => 'Required', 'password' => 'Required']);
    }

    $stmt = $pdo->prepare("
        SELECT u.id, u.email, u.full_name, u.password_hash, u.is_active, u.must_change_password,
               u.position_id, u.role_id, u.office_id, u.position_title,
               r.code AS role,
               COALESCE(p.name, NULLIF(u.position_title, '')) AS position_name,
               o.name AS office_name,
               EXISTS (SELECT 1 FROM user_signatures s WHERE s.user_id = u.id) AS has_signature
        FROM users u
        JOIN roles r ON r.id = u.role_id
        LEFT JOIN positions p ON p.id = u.position_id
        LEFT JOIN offices o ON o.id = u.office_id
        WHERE LOWER(u.email) = ?
    ");
    $stmt->execute([$email]);
    $userRow = $stmt->fetch();

    if (!$userRow || !verify_password_hash($password, $userRow['password_hash']) || !$userRow['is_active']) {
        record_audit_log('auth.login_failed', 'user', null, ['email' => $email]);
        error_response(401, 'unauthorized', 'Incorrect email or password.');
    }

    $formatted = format_user($userRow);
    session_regenerate_id(true);
    $_SESSION['user'] = $formatted;
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
    $csrf = get_csrf_token();

    record_audit_log('auth.login', 'user', $userRow['id'], ['email' => $email], $userRow['id']);

    json_response(['user' => $formatted, 'csrf_token' => $csrf]);
}

if ($method === 'POST' && $endpoint === 'auth/logout') {
    if (!empty($_SESSION['user']['id'])) {
        record_audit_log('auth.logout', 'user', $_SESSION['user']['id'], [], $_SESSION['user']['id']);
    }
    unset($_SESSION['user']);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
    json_response(['csrf_token' => $_SESSION['csrf_token']]);
}

// Set to true to open public sign-up again.
const REGISTRATION_ENABLED = false;

if ($method === 'POST' && $endpoint === 'auth/register') {
    if (!REGISTRATION_ENABLED) {
        error_response(403, 'registration_disabled', 'Account creation is disabled. Please contact Ma\'am May or Eironn (OJT) to create your account.');
    }
    $body = get_json_body();
    $fullName = trim($body['full_name'] ?? '');
    $email = strtolower(trim($body['email'] ?? ''));
    $officeId = trim($body['office_id'] ?? '');
    $position = trim($body['position'] ?? '');
    $password = (string)($body['password'] ?? '');

    $regErrors = [];
    if (!str_ends_with($email, '@deped.gov.ph') || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $regErrors['email'] = 'Use your @deped.gov.ph email address.';
    }
    if (strlen($fullName) < 2 || strlen($fullName) > 120) {
        $regErrors['full_name'] = 'Full name must be between 2 and 120 characters.';
    }
    if (strlen($position) > 120) {
        $regErrors['position'] = 'Position is too long.';
    }
    if ($pwErr = password_error($password)) {
        $regErrors['password'] = $pwErr;
    }
    $officeCheck = $pdo->prepare("SELECT 1 FROM offices WHERE id = ? AND is_active = 1");
    $officeCheck->execute([$officeId]);
    if (!$officeCheck->fetch()) {
        $regErrors['office_id'] = 'Select a valid office.';
    }
    if ($regErrors) {
        error_response(422, 'validation_failed', 'Please correct the highlighted fields.', $regErrors);
    }

    $exists = $pdo->prepare("SELECT 1 FROM users WHERE LOWER(email) = ?");
    $exists->execute([$email]);
    if ($exists->fetch()) {
        error_response(409, 'conflict', 'An account with this email address already exists.');
    }

    $roleRow = $pdo->query("SELECT id FROM roles WHERE code = 'employee'")->fetch();
    $roleId = $roleRow['id'] ?? null;

    $userId = generate_uuid();
    $now = date('c');
    $pwHash = password_hash($password, PASSWORD_BCRYPT);

    $stmt = $pdo->prepare("
        INSERT INTO users (id, email, full_name, password_hash, role_id, office_id, position_title, is_active, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
    ");
    $stmt->execute([$userId, $email, $fullName, $pwHash, $roleId, $officeId, $position, $now, $now]);

    record_audit_log('user.registered', 'user', $userId, ['email' => $email], $userId);

    $newUser = [
        'id' => $userId,
        'email' => $email,
        'full_name' => $fullName,
        'role' => 'employee',
        'position_id' => null,
        'position_name' => $position,
        'office_id' => $officeId,
        'office_name' => null,
        'is_active' => true,
        'must_change_password' => false,
        'has_signature' => false,
    ];
    session_regenerate_id(true);
    $_SESSION['user'] = $newUser;
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
    json_response(['user' => $newUser, 'csrf_token' => get_csrf_token()], null, 201);
}

if ($method === 'POST' && $endpoint === 'auth/change-password') {
    $user = require_auth();
    $body = get_json_body();
    $current = (string)($body['current_password'] ?? '');
    $new = (string)($body['new_password'] ?? '');

    $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
    $stmt->execute([$user['id']]);
    $row = $stmt->fetch();

    if (!$row || !verify_password_hash($current, $row['password_hash'])) {
        error_response(422, 'validation_failed', 'The current password is incorrect.', ['current_password' => 'The current password is incorrect.']);
    }

    if ($pwErr = password_error($new)) {
        error_response(422, 'validation_failed', $pwErr, ['new_password' => $pwErr]);
    }

    $newHash = password_hash($new, PASSWORD_BCRYPT);
    $now = date('c');
    $upd = $pdo->prepare("UPDATE users SET password_hash = ?, must_change_password = 0, updated_at = ? WHERE id = ?");
    $upd->execute([$newHash, $now, $user['id']]);

    record_audit_log('user.password_changed', 'user', $user['id']);

    $_SESSION['user']['must_change_password'] = false;
    json_response(['success' => true]);
}

// User Signature Endpoints
if ($method === 'GET' && $endpoint === 'me/signature') {
    $user = require_auth();
    $stmt = $pdo->prepare("SELECT storage_key FROM user_signatures WHERE user_id = ?");
    $stmt->execute([$user['id']]);
    $key = $stmt->fetchColumn();
    if (!$key) {
        error_response(404, 'not_found', 'No signature on file.');
    }
    $path = __DIR__ . '/../data/files/' . $key;
    if (!file_exists($path)) {
        error_response(404, 'not_found', 'Signature file not found.');
    }
    header('Content-Type: image/png');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    readfile($path);
    exit;
}

if ($method === 'PUT' && $endpoint === 'me/signature') {
    $user = require_auth();
    $fileContent = null;
    if (!empty($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
        $fileContent = file_get_contents($_FILES['file']['tmp_name']);
    } else {
        $raw = file_get_contents('php://input');
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (preg_match('/boundary=(.*)$/', $contentType, $matches)) {
            $boundary = trim($matches[1], '"');
            $parts = explode('--' . $boundary, $raw);
            foreach ($parts as $part) {
                if (strpos($part, 'name="file"') !== false) {
                    $sub = explode("\r\n\r\n", $part, 2);
                    if (count($sub) === 2) {
                        $fileContent = substr($sub[1], 0, -2);
                        break;
                    }
                }
            }
        }
        if ($fileContent === null && !empty($raw) && strlen($raw) > 8) {
            $fileContent = $raw;
        }
    }

    if (empty($fileContent)) {
        error_response(422, 'validation_failed', 'Provide a signature image.', ['file' => 'Provide a signature image.']);
    }

    if (strlen($fileContent) > 1024 * 1024) {
        error_response(422, 'validation_failed', 'Signature must be under 1MB.', ['file' => 'File too large.']);
    }

    if (substr($fileContent, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        error_response(422, 'validation_failed', 'Signature must be a PNG image.', ['file' => 'Only PNG images are accepted.']);
    }

    $storageDir = __DIR__ . '/../data/files/signatures';
    if (!is_dir($storageDir)) {
        @mkdir($storageDir, 0755, true);
    }

    // Delete previous signature file on disk if exists
    $oldKeyStmt = $pdo->prepare("SELECT storage_key FROM user_signatures WHERE user_id = ?");
    $oldKeyStmt->execute([$user['id']]);
    $oldKey = $oldKeyStmt->fetchColumn();
    if ($oldKey && file_exists(__DIR__ . '/../data/files/' . $oldKey)) {
        @unlink(__DIR__ . '/../data/files/' . $oldKey);
    }

    $key = 'signatures/' . $user['id'] . '.' . generate_uuid() . '.png';
    $targetPath = __DIR__ . '/../data/files/' . $key;
    file_put_contents($targetPath, $fileContent);

    $now = date('c');
    $stmt = $pdo->prepare("INSERT OR REPLACE INTO user_signatures (user_id, storage_key, updated_at) VALUES (?, ?, ?)");
    $stmt->execute([$user['id'], $key, $now]);

    record_audit_log('user.signature_saved', 'user', $user['id']);
    $_SESSION['user']['has_signature'] = true;
    json_response(['has_signature' => true]);
}

if ($method === 'DELETE' && $endpoint === 'me/signature') {
    $user = require_auth();
    $stmt = $pdo->prepare("SELECT storage_key FROM user_signatures WHERE user_id = ?");
    $stmt->execute([$user['id']]);
    $key = $stmt->fetchColumn();
    if ($key) {
        $path = __DIR__ . '/../data/files/' . $key;
        if (file_exists($path)) @unlink($path);
        $del = $pdo->prepare("DELETE FROM user_signatures WHERE user_id = ?");
        $del->execute([$user['id']]);
    }
    record_audit_log('user.signature_removed', 'user', $user['id']);
    $_SESSION['user']['has_signature'] = false;
    json_response(['has_signature' => false]);
}

// =====================================================================
// DASHBOARD & CATALOG
// =====================================================================

if ($method === 'GET' && $endpoint === 'dashboard/stats') {
    $user = require_auth();
    $userId = $user['id'];
    // Dashboard scope: admins/developers see division-wide counts; other roles see their own records.
    $isWide = is_admin_role($user['role']);
    $scoped = function ($table, $cond = '1=1') use ($pdo, $userId, $isWide) {
        $sql = "SELECT COUNT(*) FROM $table WHERE $cond" . ($isWide ? '' : " AND owner_id = ?");
        $st = $pdo->prepare($sql);
        $st->execute($isWide ? [] : [$userId]);
        return (int)$st->fetchColumn();
    };

    // CID Form 1 only.
    $form1Total = $scoped('reports');
    $form1Draft = $scoped('reports', "status = 'draft'");
    $form1Submitted = $scoped('reports', "status = 'submitted'");
    $form1Noted = $scoped('reports', "status = 'noted'");
    $form1Approved = $scoped('reports', "status = 'approved'");

    // CID Form 2 only.
    $form2Total = $scoped('visits');
    $form2Draft = $scoped('visits', "status = 'draft'");
    $form2Submitted = $scoped('visits', "status = 'submitted'");

    // Overall cards = CID Form 1 + CID Form 2.
    $overallDraft = $form1Draft + $form2Draft;
    $overallSubmitted = $form1Submitted + $form2Submitted;
    $overallNoted = $form1Noted;        // Form 2 has no Noted stage.
    $overallApproved = $form1Approved;  // Form 2 currently ends at Submitted.
    $overallTotal = $form1Total + $form2Total;

    json_response([
        'form1_total' => $form1Total,
        'form1_draft' => $form1Draft,
        'form1_submitted' => $form1Submitted,
        'form1_noted' => $form1Noted,
        'form1_approved' => $form1Approved,
        'form2_total' => $form2Total,
        'form2_draft' => $form2Draft,
        'form2_submitted' => $form2Submitted,
        'overall_total' => $overallTotal,
        'draft' => $overallDraft,
        'submitted' => $overallSubmitted,
        'in_review' => $overallSubmitted,
        'for_noting' => $form1Submitted,
        'for_approval' => $form1Noted,
        'approved' => $overallApproved,
        'draft_count' => $overallDraft,
        'submitted_count' => $overallSubmitted,
        'noted_count' => $overallNoted,
        'approved_count' => $overallApproved,
        'visits_count' => $form2Total,
    ]);
}
if ($method === 'GET' && $endpoint === 'catalog') {
    $positions = $pdo->query("SELECT id, name, is_reportable, is_active FROM positions WHERE is_active = 1 ORDER BY name COLLATE NOCASE")->fetchAll();
    $schools = $pdo->query("SELECT id, name, school_code, category, is_active FROM schools WHERE is_active = 1 ORDER BY name COLLATE NOCASE")->fetchAll();
    $principalRows = $pdo->query("SELECT school_code, principal_name, designation FROM school_principals")->fetchAll();
    $principalByCode = [];
    foreach ($principalRows as $pr) $principalByCode[(string)$pr['school_code']] = $pr;
    foreach ($schools as &$school) {
        $pr = $principalByCode[(string)($school['school_code'] ?? '')] ?? null;
        $school['principal_name'] = $pr['principal_name'] ?? null;
        $school['principal_designation'] = $pr['designation'] ?? null;
    }
    unset($school);
    $periods = $pdo->query("SELECT id, label, start_date, end_date, is_active FROM reporting_periods WHERE is_active = 1 ORDER BY start_date DESC")->fetchAll();
    $categories = $pdo->query("SELECT id, code, title, sort_order, is_active FROM kr_categories WHERE is_active = 1 ORDER BY sort_order, created_at")->fetchAll();
    $activities = $pdo->query("SELECT id, kr_category_id, description, output_template, mov_guidance, sort_order, is_active FROM activities WHERE is_active = 1 ORDER BY sort_order")->fetchAll();
    $qFields = $pdo->query("SELECT id, activity_id, label, sort_order, is_active FROM activity_quantity_fields WHERE is_active = 1 ORDER BY sort_order")->fetchAll();

    $fieldsByAct = [];
    foreach ($qFields as $f) {
        $fieldsByAct[$f['activity_id']][] = [
            'id' => $f['id'],
            'activity_id' => $f['activity_id'],
            'label' => $f['label'],
            'sort_order' => (int)$f['sort_order'],
            'is_active' => (bool)$f['is_active']
        ];
    }

    foreach ($activities as &$act) {
        $act['quantity_fields'] = $fieldsByAct[$act['id']] ?? [];
        $act['sort_order'] = (int)$act['sort_order'];
        $act['is_active'] = (bool)$act['is_active'];
    }
    unset($act);

    $actsByKr = [];
    foreach ($activities as $act) {
        $actsByKr[$act['kr_category_id']][] = $act;
    }

    $settingsRows = $pdo->query("SELECT key, value FROM settings")->fetchAll();
    $catSettings = [
        'division_name' => 'SDO Muntinlupa',
        'max_upload_mb' => 10,
        'require_mov_on_submit' => true,
        'allowed_extensions' => ['pdf', 'png', 'jpg', 'jpeg', 'docx', 'xlsx']
    ];
    foreach ($settingsRows as $sr) {
        if ($sr['key'] === 'max_upload_mb') {
            $catSettings['max_upload_mb'] = (int)trim($sr['value'], "'\"");
        } elseif ($sr['key'] === 'require_mov_on_submit') {
            $catSettings['require_mov_on_submit'] = trim($sr['value']) === 'true' || trim($sr['value']) === '1';
        } else {
            $catSettings[$sr['key']] = $sr['value'];
        }
    }
    // Always give the client a plain array (and the real max), matching what the upload endpoint enforces.
    list($effMax, $effAllowed) = upload_rules();
    $catSettings['allowed_extensions'] = $effAllowed;
    $catSettings['max_upload_mb'] = $effMax;

    json_response([
        'positions' => array_map(function($p) { return ['id' => $p['id'], 'name' => $p['name'], 'is_reportable' => (bool)$p['is_reportable'], 'is_active' => (bool)$p['is_active']]; }, $positions),
        'schools' => array_map(function($s) { return ['id' => $s['id'], 'name' => $s['name'], 'school_code' => $s['school_code'], 'category' => $s['category'], 'is_active' => (bool)$s['is_active'], 'principal_name' => $s['principal_name'] ?? null, 'principal_designation' => $s['principal_designation'] ?? null]; }, $schools),
        'reporting_periods' => array_map(function($rp) { return ['id' => $rp['id'], 'label' => $rp['label'], 'start_date' => $rp['start_date'], 'end_date' => $rp['end_date'], 'is_active' => (bool)$rp['is_active']]; }, $periods),
        'kr_categories' => array_map(function($kr) use ($actsByKr) {
            return [
                'id' => $kr['id'],
                'code' => $kr['code'],
                'title' => $kr['title'],
                'sort_order' => (int)$kr['sort_order'],
                'is_active' => (bool)$kr['is_active'],
                'activities' => $actsByKr[$kr['id']] ?? []
            ];
        }, $categories),
        'settings' => $catSettings
    ]);
}

if ($method === 'POST' && $endpoint === 'venues') {
    require_auth();
    $body = get_json_body();
    $name = trim($body['name'] ?? '');
    if (!$name) {
        error_response(422, 'validation_failed', 'Venue name is required.', ['name' => 'Venue name is required.']);
    }
    $exists = $pdo->prepare("SELECT * FROM schools WHERE LOWER(name) = ?");
    $exists->execute([strtolower($name)]);
    $row = $exists->fetch();
    if ($row) {
        json_response([
            'id' => $row['id'],
            'name' => $row['name'],
            'school_code' => $row['school_code'],
            'category' => $row['category'],
            'is_active' => (bool)$row['is_active']
        ], null, 200);
    }
    $id = generate_uuid();
    $now = date('c');
    $ins = $pdo->prepare("INSERT INTO schools (id, name, school_code, category, is_active, created_at, updated_at) VALUES (?, ?, NULL, 'venue', 1, ?, ?)");
    $ins->execute([$id, $name, $now, $now]);
    record_audit_log('venue.created', 'schools', $id, ['name' => $name]);
    json_response(['id' => $id, 'name' => $name, 'category' => 'venue', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now], null, 201);
}

// =====================================================================
// REPORTS (CID Form 1)
// =====================================================================

if ($method === 'GET' && $endpoint === 'reports') {
    $user = require_auth();
    $page = max(1, (int)($_GET['page'] ?? 1));
    $pageSize = max(1, min(100, (int)($_GET['page_size'] ?? 10)));
    $offset = ($page - 1) * $pageSize;

    $where = [];
    $params = [];

    if ($user['role'] === 'employee') {
        $where[] = "r.owner_id = ?";
        $params[] = $user['id'];
    } elseif ($user['role'] === 'reviewer') {
        $where[] = "(r.owner_id = ? OR r.status IN ('submitted', 'noted', 'approved'))";
        $params[] = $user['id'];
    } elseif ($user['role'] === 'approver') {
        $where[] = "(r.owner_id = ? OR r.status IN ('noted', 'approved'))";
        $params[] = $user['id'];
    }
    // Admin and developer see all

    if (!empty($_GET['status'])) {
        $where[] = "r.status = ?";
        $params[] = $_GET['status'];
    }
    if (!empty($_GET['position_id'])) {
        $where[] = "r.position_id = ?";
        $params[] = $_GET['position_id'];
    }
    if (!empty($_GET['period_from'])) {
        $where[] = "r.period_end >= ?";
        $params[] = $_GET['period_from'];
    }
    if (!empty($_GET['period_to'])) {
        $where[] = "r.period_start <= ?";
        $params[] = $_GET['period_to'];
    }
    if (!empty($_GET['q'])) {
        $where[] = "(u.full_name LIKE ? OR p.name LIKE ?)";
        $like = '%' . $_GET['q'] . '%';
        $params[] = $like;
        $params[] = $like;
    }

    $whereSql = count($where) ? 'WHERE ' . implode(' AND ', $where) : '';

    $cStmt = $pdo->prepare("SELECT COUNT(*) FROM reports r JOIN users u ON u.id = r.owner_id LEFT JOIN positions p ON p.id = r.position_id $whereSql");
    $cStmt->execute($params);
    $total = (int)$cStmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT r.id, r.owner_id, r.position_id, r.division_office, r.period_start, r.period_end, r.status, r.version, r.created_at, r.updated_at,
               u.full_name AS owner_name, COALESCE(p.name, u.position_title) AS position_name,
               (SELECT COUNT(*) FROM report_rows rw WHERE rw.report_id = r.id) AS row_count,
               (SELECT COUNT(*) FROM mov_files m JOIN report_rows rw ON rw.id = m.row_id WHERE rw.report_id = r.id) AS file_count
        FROM reports r
        JOIN users u ON u.id = r.owner_id
        LEFT JOIN positions p ON p.id = r.position_id
        $whereSql
        ORDER BY r.period_start DESC, r.rowid DESC
        LIMIT $pageSize OFFSET $offset
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    json_response($rows, ['total' => $total, 'page' => $page, 'page_size' => $pageSize]);
}

if ($method === 'POST' && $endpoint === 'reports') {
    $user = require_auth();
    $body = get_json_body();
    $pStart = $body['period_start'] ?? date('Y-m-d');
    $pEnd = $body['period_end'] ?? date('Y-m-d');
    $posId = !empty($body['position_id']) ? $body['position_id'] : $user['position_id'];

    if (empty($posId)) {
        $posId = $pdo->query("SELECT id FROM positions WHERE is_active = 1 AND is_reportable = 1 LIMIT 1")->fetchColumn();
        if (!$posId) {
            $posId = $pdo->query("SELECT id FROM positions WHERE is_active = 1 LIMIT 1")->fetchColumn();
        }
    }

    $reportId = generate_uuid();
    $now = date('c');

    $stmt = $pdo->prepare("
        INSERT INTO reports (id, owner_id, position_id, division_office, period_start, period_end, status, version, lock_version, created_at, updated_at)
        VALUES (?, ?, ?, 'SDO Muntinlupa', ?, ?, 'draft', 1, 1, ?, ?)
    ");
    $stmt->execute([$reportId, $user['id'], $posId, $pStart, $pEnd, $now, $now]);

    record_audit_log('report.created', 'reports', $reportId, ['period_start' => $pStart, 'period_end' => $pEnd]);

    $getRep = $pdo->prepare("
        SELECT r.id, r.owner_id, r.position_id, r.division_office, r.period_start, r.period_end, r.status, r.version, r.lock_version, r.created_at, r.updated_at,
               u.full_name AS owner_name, COALESCE(p.name, u.position_title) AS position_name
        FROM reports r
        JOIN users u ON u.id = r.owner_id
        LEFT JOIN positions p ON p.id = r.position_id
        WHERE r.id = ?
    ");
    $getRep->execute([$reportId]);
    $repData = $getRep->fetch();
    $repData['version'] = (int)$repData['version'];
    $repData['lock_version'] = (int)$repData['lock_version'];

    $signatures = get_report_signatures($pdo, $reportId, 1, $repData['owner_name'], $repData['position_name']);

    json_response([
        'report' => $repData,
        'rows' => [],
        'signatures' => $signatures,
        'history' => []
    ], null, 201);
}

if ($method === 'GET' && preg_match('#^reports/([0-9a-f-]{36})$#', $endpoint, $m)) {
    $user = require_auth();
    $reportId = $m[1];
    require_report_view(load_report_basic($reportId), $user);
    $stmt = $pdo->prepare("
        SELECT r.id, r.owner_id, r.position_id, r.division_office, r.period_start, r.period_end, r.status, r.version, r.lock_version, r.created_at, r.updated_at,
               u.full_name AS owner_name, COALESCE(p.name, u.position_title) AS position_name
        FROM reports r
        JOIN users u ON u.id = r.owner_id
        LEFT JOIN positions p ON p.id = r.position_id
        WHERE r.id = ?
    ");
    $stmt->execute([$reportId]);
    $report = $stmt->fetch();
    if (!$report) {
        error_response(404, 'not_found', 'Report not found.');
    }
    $report['version'] = (int)$report['version'];
    $report['lock_version'] = (int)$report['lock_version'];

    $rowStmt = $pdo->prepare("SELECT * FROM report_rows WHERE report_id = ? ORDER BY sort_order");
    $rowStmt->execute([$reportId]);
    $rows = $rowStmt->fetchAll();

    foreach ($rows as &$r) {
        $aStmt = $pdo->prepare("SELECT description FROM activities WHERE id = ?");
        $aStmt->execute([$r['activity_id']]);
        $fromCatalog = $aStmt->fetchColumn();
        $r['activity_text'] = $fromCatalog ?: ($r['activity_text'] ?? '');

        $vStmt = $pdo->prepare("SELECT s.id, s.name FROM report_row_venues rv JOIN schools s ON s.id = rv.school_id WHERE rv.row_id = ? ORDER BY rv.sort_order");
        $vStmt->execute([$r['id']]);
        $r['venues'] = $vStmt->fetchAll();

        $qStmt = $pdo->prepare("SELECT qf.id AS field_id, qf.label, rq.value FROM report_row_quantities rq JOIN activity_quantity_fields qf ON qf.id = rq.quantity_field_id WHERE rq.row_id = ?");
        $qStmt->execute([$r['id']]);
        $qList = $qStmt->fetchAll();
        foreach ($qList as &$qItem) {
            $qItem['value'] = (int)$qItem['value'];
        }
        unset($qItem);
        $r['quantities'] = $qList;

        $fStmt = $pdo->prepare("SELECT id, original_name, extension, mime_type, size_bytes, created_at, 1 AS previewable FROM mov_files WHERE row_id = ?");
        $fStmt->execute([$r['id']]);
        $fList = $fStmt->fetchAll();
        foreach ($fList as &$fItem) {
            $fItem['size_bytes'] = (int)$fItem['size_bytes'];
            $fItem['previewable'] = true;
        }
        unset($fItem);
        $r['mov_files'] = $fList;
    }
    unset($r);

    $signatures = get_report_signatures($pdo, $reportId, $report['version'], $report['owner_name'], $report['position_name']);

    $histStmt = $pdo->prepare("
        SELECT h.id, h.report_version, h.from_status, h.to_status, h.remarks, h.created_at,
               u.full_name AS actor_name
        FROM report_status_history h
        JOIN users u ON u.id = h.actor_id
        WHERE h.report_id = ?
        ORDER BY h.created_at ASC
    ");
    $histStmt->execute([$reportId]);
    $history = $histStmt->fetchAll();
    foreach ($history as &$hItem) {
        $hItem['report_version'] = (int)$hItem['report_version'];
    }
    unset($hItem);

    json_response([
        'report' => $report,
        'rows' => $rows,
        'signatures' => $signatures,
        'history' => $history
    ]);
}

if ($method === 'PUT' && preg_match('#^reports/([0-9a-f-]{36})/content$#', $endpoint, $m)) {
    $user = require_auth();
    $reportId = $m[1];
    $body = get_json_body();

    $cur = $pdo->prepare("SELECT lock_version, owner_id, position_id, status FROM reports WHERE id = ?");
    $cur->execute([$reportId]);
    $curr = $cur->fetch();
    if (!$curr) {
        error_response(404, 'not_found', 'Report not found.');
    }
    require_report_editable($curr, $user);

    $lockVersion = (int)$curr['lock_version'];
    $newLock = $lockVersion + 1;
    $now = date('c');

    $posId = !empty($body['position_id']) ? $body['position_id'] : $curr['position_id'];

    // Make the whole save atomic so a failure midway never leaves a half-saved report.
    $pdo->beginTransaction();
    try {

    $upd = $pdo->prepare("
        UPDATE reports SET
            position_id = ?, division_office = ?, period_start = ?, period_end = ?, lock_version = ?, updated_at = ?
        WHERE id = ?
    ");
    $upd->execute([
        $posId,
        $body['division_office'] ?? 'SDO Muntinlupa',
        $body['period_start'] ?? date('Y-m-d'),
        $body['period_end'] ?? date('Y-m-d'),
        $newLock,
        $now,
        $reportId
    ]);

    // Sync rows
    if (isset($body['rows']) && is_array($body['rows'])) {
        $incomingIds = [];
        $sortOrder = 0;
        foreach ($body['rows'] as $r) {
            $rowId = !empty($r['id']) ? $r['id'] : generate_uuid();
            $incomingIds[] = $rowId;
            $krCatId = $r['kr_category_id'] ?? null;
            $actId = !empty($r['activity_id']) ? $r['activity_id'] : null;
            $actDate = !empty($r['activity_date']) ? $r['activity_date'] : null;
            $actEndDate = !empty($r['activity_end_date']) ? $r['activity_end_date'] : null;
            if ($actDate && $actEndDate && $actEndDate < $actDate) {
                error_response(422, 'validation_failed', 'Activity end date cannot be earlier than the start date.', ['activity_end_date' => 'End date cannot be earlier than the start date.']);
            }
            $outText = $r['output_text'] ?? '';
            $actText = trim((string)($r['activity_text'] ?? ''));
            if ($actText === '' && $actId) {
    // Kunin ang description ng napiling activity para hindi NULL ang activity_text
    $descStmt = $pdo->prepare("SELECT description FROM activities WHERE id = ?");
    $descStmt->execute([$actId]);
    $actText = trim((string)$descStmt->fetchColumn());
}
$actText = mb_substr($actText, 0, 1000);

            if (!preg_match('/^[0-9a-f-]{36}$/', (string)$rowId)) {
                error_response(422, 'validation_failed', 'Invalid row id.');
            }
            $checkRow = $pdo->prepare("SELECT report_id FROM report_rows WHERE id = ?");
            $checkRow->execute([$rowId]);
            $existingRow = $checkRow->fetch();
            if ($existingRow && $existingRow['report_id'] !== $reportId) {
                error_response(403, 'forbidden', 'A row does not belong to this report.');
            }
            if ($existingRow) {
                $updRow = $pdo->prepare("
                    UPDATE report_rows SET
                        kr_category_id = ?, activity_id = ?, activity_text = ?, activity_date = ?, activity_end_date = ?, output_text = ?, sort_order = ?, updated_at = ?
                    WHERE id = ?
                ");
                $updRow->execute([$krCatId, $actId, $actText, $actDate, $actEndDate, $outText, $sortOrder, $now, $rowId]);
            } else {
                $insRow = $pdo->prepare("
                    INSERT INTO report_rows (id, report_id, kr_category_id, activity_id, activity_text, activity_date, activity_end_date, output_text, sort_order, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $insRow->execute([$rowId, $reportId, $krCatId, $actId, $actText, $actDate, $actEndDate, $outText, $sortOrder, $now, $now]);
            }
            $sortOrder++;

            // Venues
            $delVenues = $pdo->prepare("DELETE FROM report_row_venues WHERE row_id = ?");
            $delVenues->execute([$rowId]);
            if (!empty($r['school_ids']) && is_array($r['school_ids'])) {
                $insVenue = $pdo->prepare("INSERT INTO report_row_venues (row_id, school_id, sort_order) VALUES (?, ?, ?)");
                foreach ($r['school_ids'] as $vIdx => $sId) {
                    $insVenue->execute([$rowId, $sId, $vIdx]);
                }
            }

            // Quantities
            $delQuantities = $pdo->prepare("DELETE FROM report_row_quantities WHERE row_id = ?");
            $delQuantities->execute([$rowId]);
            if (!empty($r['quantities']) && is_array($r['quantities'])) {
                $insQty = $pdo->prepare("INSERT INTO report_row_quantities (row_id, quantity_field_id, value) VALUES (?, ?, ?)");
                foreach ($r['quantities'] as $qKey => $q) {
                    // Client sends a map {field_id: value}; also accept a list of {field_id, value}.
                    if (is_array($q)) {
                        $fieldId = $q['field_id'] ?? null;
                        $qVal = $q['value'] ?? 0;
                    } else {
                        $fieldId = $qKey;
                        $qVal = $q;
                    }
                    if ($fieldId !== null && $fieldId !== '') {
                        $insQty->execute([$rowId, (string)$fieldId, (int)$qVal]);
                    }
                }
            }
        }

        if ($incomingIds) {
            $inClause = implode(',', array_fill(0, count($incomingIds), '?'));
            $delOld = $pdo->prepare("DELETE FROM report_rows WHERE report_id = ? AND id NOT IN ($inClause)");
            $delOld->execute(array_merge([$reportId], $incomingIds));
        }
    }

    $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    record_audit_log('report.updated', 'reports', $reportId);
    json_response(['lock_version' => $newLock]);
}

if ($method === 'DELETE' && preg_match('#^reports/([0-9a-f-]{36})$#', $endpoint, $m)) {
    $user = require_auth();
    $reportId = $m[1];
    $rep = load_report_basic($reportId);
    require_report_editable($rep, $user);
    $del = $pdo->prepare("DELETE FROM reports WHERE id = ? AND status = 'draft'");
    $del->execute([$reportId]);
    record_audit_log('report.deleted', 'reports', $reportId);
    json_response(['deleted' => true]);
}

if ($method === 'POST' && preg_match('#^reports/([0-9a-f-]{36})/(submit|note|approve|return)$#', $endpoint, $m)) {
    $user = require_auth();
    $reportId = $m[1];
    $action = $m[2];
    $body = get_json_body();
    $now = date('c');

    $reportRow = load_report_basic($reportId);

    $fromStatus = $reportRow['status'];
    $version = (int)$reportRow['version'];
    $isOwner = (string)$reportRow['owner_id'] === (string)$user['id'];
    $role = $user['role'];
    $statusMap = ['submit' => 'submitted', 'note' => 'noted', 'approve' => 'approved', 'return' => 'draft'];
    $newStatus = $statusMap[$action];
    $remarks = $action === 'return' ? trim((string)($body['remarks'] ?? '')) : null;
    if ($remarks !== null && strlen($remarks) > 2000) {
        error_response(422, 'validation_failed', 'Remarks are too long.', ['remarks' => 'Maximum 2000 characters.']);
    }

    $deny = function ($msg) { error_response(403, 'forbidden', $msg); };
    $badState = function ($msg) { error_response(409, 'conflict', $msg); };

    if ($action === 'submit') {
        if (!$isOwner) $deny('Only the report owner can submit it.');
        if ($fromStatus !== 'draft') $badState('Only draft reports can be submitted.');
    } elseif ($action === 'note') {
        if (!in_array($role, ['reviewer', 'admin', 'developer'], true)) $deny('Only the reviewer can note a report.');
        if ($isOwner && !is_admin_role($role)) $deny('You cannot note your own report.');
        if ($fromStatus !== 'submitted') $badState('Only submitted reports can be noted.');
    } elseif ($action === 'approve') {
        if (!in_array($role, ['approver', 'admin', 'developer'], true)) $deny('Only the approver can approve a report.');
        if ($isOwner && !is_admin_role($role)) $deny('You cannot approve your own report.');
        if ($fromStatus !== 'noted') $badState('Only noted reports can be approved.');
    } else { // return
        if ($fromStatus === 'submitted') {
            if (!in_array($role, ['reviewer', 'admin', 'developer'], true)) $deny('Only the reviewer can return a submitted report.');
        } elseif ($fromStatus === 'noted') {
            if (!in_array($role, ['approver', 'admin', 'developer'], true)) $deny('Only the approver can return a noted report.');
        } elseif ($fromStatus === 'approved') {
            if (!is_admin_role($role)) $deny('Only the CID Chief can reopen an approved report.');
        } else {
            $badState('Draft reports cannot be returned.');
        }
        if ($isOwner && !is_admin_role($role)) $deny('You cannot return your own report.');
    }

    // Compare-and-set so two simultaneous actions cannot both succeed.
    $upd = $pdo->prepare("UPDATE reports SET status = ?, updated_at = ? WHERE id = ? AND status = ?");
    $upd->execute([$newStatus, $now, $reportId, $fromStatus]);
    if ($upd->rowCount() !== 1) {
        $badState('This report was just changed by someone else. Reload and try again.');
    }

    // Signatures
    $sigRoleMap = ['submit' => 'prepared', 'note' => 'noted', 'approve' => 'approved'];
    if (isset($sigRoleMap[$action])) {
        $sigRole = $sigRoleMap[$action];
        $sigStmt = $pdo->prepare("
            INSERT OR REPLACE INTO report_signatures (id, report_id, report_version, role, signer_id, signer_name, signer_position, signature_key, content_hash, signed_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, (SELECT storage_key FROM user_signatures WHERE user_id = ?), 'sha256', ?)
        ");
        $sigStmt->execute([generate_uuid(), $reportId, $version, $sigRole, $user['id'], $user['full_name'], $user['position_name'] ?? 'Staff', $user['id'], $now]);
    }

    $hist = $pdo->prepare("
        INSERT INTO report_status_history (id, report_id, report_version, from_status, to_status, actor_id, remarks, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $hist->execute([generate_uuid(), $reportId, $version, $fromStatus, $newStatus, $user['id'], $remarks, $now]);

    record_audit_log("report.$action", 'reports', $reportId, ['from' => $fromStatus, 'to' => $newStatus]);
    json_response(['status' => $newStatus]);
}

// Submit a visit (or send it back to draft). Owner only.
if ($method === 'POST' && preg_match('#^visits/([0-9a-f-]{36})/status$#', $endpoint, $m)) {
    $user = require_auth();
    $visitId = $m[1];
    $body = get_json_body();
    $newStatus = $body['status'] ?? '';
    if (!in_array($newStatus, ['draft', 'submitted'], true)) {
        error_response(422, 'validation_failed', 'Status must be draft or submitted.', ['status' => 'Invalid status.']);
    }
    $stmt = $pdo->prepare("SELECT owner_id, school_id, school_name, school_code, school_head, designation, visit_date, status FROM visits WHERE id = ?");
    $stmt->execute([$visitId]);
    $v = $stmt->fetch();
    if (!$v) {
        error_response(404, 'not_found', 'Visit not found.');
    }
    if ((string)$v['owner_id'] !== (string)$user['id']) {
        error_response(403, 'forbidden', 'Only the owner can change the status of this visit.');
    }
    if ($newStatus === 'submitted') {
        if (trim((string)$v['school_name']) === '') {
            error_response(422, 'validation_failed', 'Select the school before submitting this visit.', ['school_name' => 'School is required.']);
        }
        if (empty($v['visit_date'])) {
            error_response(422, 'validation_failed', 'Set the date of visit before submitting.', ['visit_date' => 'Date of visit is required.']);
        }
        $visitSchools = get_visit_schools($pdo, $visitId, $v);
        foreach ($visitSchools as $school) {
            if (($school['signature_mode'] ?? 'electronic') === 'physical') continue;
            $sigCheck=$pdo->prepare("SELECT 1 FROM visit_school_signatures WHERE visit_id=? AND school_code=? UNION SELECT 1 FROM school_principals WHERE school_code=? AND signature_key IS NOT NULL LIMIT 1");
            $sigCheck->execute([$visitId,$school['school_code'],$school['school_code']]);
            if(!$sigCheck->fetchColumn()) error_response(422,'signature_required','Provide the electronic signature for '.$school['school_name'].' or select physical signing.',['school_signature'=>'Signature required.']);
        }
    }
    $now = date('c');
    $upd = $pdo->prepare("UPDATE visits SET status = ?, submitted_at = ?, updated_at = ? WHERE id = ?");
    $upd->execute([$newStatus, $newStatus === 'submitted' ? $now : null, $now, $visitId]);
    record_audit_log('visit.' . ($newStatus === 'submitted' ? 'submitted' : 'reopened'), 'visits', $visitId, ['from' => $v['status'], 'to' => $newStatus]);
    json_response(['status' => $newStatus, 'submitted_at' => $newStatus === 'submitted' ? $now : null]);
}

// MOV files attached to a visit (CID Form 2).
if ($method === 'POST' && preg_match('#^visits/([0-9a-f-]{36})/mov$#', $endpoint, $m)) {
    $user = require_auth();
    $visitId = $m[1];
    $stmt = $pdo->prepare("SELECT owner_id FROM visits WHERE id = ?");
    $stmt->execute([$visitId]);
    $v = $stmt->fetch();
    if (!$v) {
        error_response(404, 'not_found', 'Visit not found.');
    }
    if ((string)$v['owner_id'] !== (string)$user['id']) {
        error_response(403, 'forbidden', 'Only the owner can upload files to this visit.');
    }
    // MOV is attached to a monitoring indicator (Section II row).
    $indicatorId = trim((string)($_GET['indicator_id'] ?? ''));
    $indChk = $pdo->prepare("SELECT 1 FROM visit_indicators WHERE id = ?");
    $indChk->execute([$indicatorId]);
    if ($indicatorId === '' || !$indChk->fetch()) {
        error_response(422, 'validation_failed', 'Choose the indicator this file belongs to.', ['file' => 'Indicator is required.']);
    }
    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM visit_mov_files WHERE visit_id = ? AND indicator_id = ?");
    $cntStmt->execute([$visitId, $indicatorId]);
    if ((int)$cntStmt->fetchColumn() >= 10) {
        error_response(422, 'validation_failed', 'Each indicator can have at most 10 files.', ['file' => 'Too many files.']);
    }

    if (empty($_FILES['file'])) {
        // PHP drops the whole body when it exceeds post_max_size, so $_FILES is empty.
        error_response(422, 'validation_failed', 'The file is too large for the server (limit ' . ini_get('post_max_size') . ') or no file was selected.', ['file' => 'File is required.']);
    }
    if ($_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $upMsg = upload_error_message($_FILES['file']['error']);
        error_response(422, 'validation_failed', $upMsg, ['file' => $upMsg]);
    }
    if (!is_uploaded_file($_FILES['file']['tmp_name'])) {
        error_response(422, 'validation_failed', 'Select a file to upload.', ['file' => 'File is required.']);
    }

    list($maxMb, $allowedExt) = upload_rules();
    $origName = preg_replace('/[\x00-\x1f\x7f"\\\\\/]/', '_', basename($_FILES['file']['name']));
    $origName = mb_substr($origName, 0, 200);
    $tmpName = $_FILES['file']['tmp_name'];
    $size = filesize($tmpName);
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if ($ext === '' || !in_array($ext, $allowedExt, true)) {
        error_response(422, 'validation_failed', 'This file type is not allowed. Allowed: ' . implode(', ', $allowedExt) . '.', ['file' => 'File type not allowed.']);
    }
    if ($size > $maxMb * 1024 * 1024) {
        error_response(422, 'validation_failed', "File exceeds the {$maxMb} MB limit.", ['file' => 'File too large.']);
    }
    $mime = canonical_mime_for_extension($ext);
    if (!mime_matches_extension($ext, $mime, $tmpName)) {
        error_response(422, 'validation_failed', 'The file content does not match its extension.', ['file' => 'File content does not match its type.']);
    }
    $sha256 = hash_file('sha256', $tmpName);

    $storageDir = __DIR__ . '/../data/files/mov/' . substr($sha256, 0, 2);
    if (!is_dir($storageDir)) {
        @mkdir($storageDir, 0755, true);
    }
    $fileId = generate_uuid();
    $storageKey = 'mov/' . substr($sha256, 0, 2) . '/' . $fileId . '.' . $ext;
    $targetPath = __DIR__ . '/../data/files/' . $storageKey;
    if (!move_uploaded_file($tmpName, $targetPath)) {
        error_response(500, 'server_error', 'Could not store the uploaded file.');
    }
    @chmod($targetPath, 0644);

    $now = date('c');
    $ins = $pdo->prepare("
        INSERT INTO visit_mov_files (id, visit_id, indicator_id, original_name, extension, mime_type, size_bytes, sha256, storage_key, uploaded_by, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $ins->execute([$fileId, $visitId, $indicatorId, $origName, $ext, $mime, $size, $sha256, $storageKey, $user['id'], $now]);
    record_audit_log('mov.uploaded', 'visit_mov_files', $fileId, ['original_name' => $origName, 'visit_id' => $visitId, 'indicator_id' => $indicatorId]);

    json_response([
        'id' => $fileId,
        'indicator_id' => $indicatorId,
        'original_name' => $origName,
        'extension' => $ext,
        'mime_type' => $mime,
        'size_bytes' => $size,
        'created_at' => $now,
        'previewable' => true
    ], null, 201);
}

// Visit MOV download/preview. Uses the same /mov/{id}/file URL as CID Form 1;
// falls through to the Form 1 handler when the id is not a visit file.
if ($method === 'GET' && preg_match('#^mov/([0-9a-f-]{36})/file$#', $endpoint, $m)) {
    $user = require_auth();
    $stmt = $pdo->prepare("
        SELECT f.*, v.owner_id AS visit_owner_id
        FROM visit_mov_files f JOIN visits v ON v.id = f.visit_id
        WHERE f.id = ?
    ");
    $stmt->execute([$m[1]]);
    $vf = $stmt->fetch();
    if ($vf) {
        if ((string)$vf['visit_owner_id'] !== (string)$user['id'] && !is_admin_role($user['role'])) {
            error_response(403, 'forbidden', 'You do not have permission to view this file.');
        }
        $path = __DIR__ . '/../data/files/' . $vf['storage_key'];
        if (!file_exists($path)) {
            error_response(404, 'not_found', 'Stored file missing on disk.');
        }
        $inline = isset($_GET['download']) && $_GET['download'] === '1' ? false : in_array($vf['extension'], ['pdf', 'png', 'jpg', 'jpeg', 'jfif'], true);
        header('Content-Type: ' . canonical_mime_for_extension($vf['extension']));
        header('X-Content-Type-Options: nosniff');
        // The CSP "sandbox" directive blocks Chrome's built-in PDF viewer, so skip it for inline PDFs only.
        if (!($inline && $vf['extension'] === 'pdf')) {
            header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox");
        }
        header('Cache-Control: private, no-store');
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . rawurlencode($vf['original_name']) . '"; filename*=UTF-8\'\'' . rawurlencode($vf['original_name']));
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
}

if ($method === 'DELETE' && preg_match('#^mov/([0-9a-f-]{36})$#', $endpoint, $m)) {
    $user = require_auth();
    $stmt = $pdo->prepare("
        SELECT f.*, v.owner_id AS visit_owner_id
        FROM visit_mov_files f JOIN visits v ON v.id = f.visit_id
        WHERE f.id = ?
    ");
    $stmt->execute([$m[1]]);
    $vf = $stmt->fetch();
    if ($vf) {
        if ((string)$vf['visit_owner_id'] !== (string)$user['id']) {
            error_response(403, 'forbidden', 'Only the owner can remove files from this visit.');
        }
        $path = __DIR__ . '/../data/files/' . $vf['storage_key'];
        if (file_exists($path)) @unlink($path);
        $pdo->prepare("DELETE FROM visit_mov_files WHERE id = ?")->execute([$m[1]]);
        record_audit_log('mov.deleted', 'visit_mov_files', $m[1], ['visit_id' => $vf['visit_id']]);
        json_response(['deleted' => true]);
    }
}

// MOV Upload / Download / Delete
if ($method === 'POST' && preg_match('#^reports/([0-9a-f-]{36})/rows/([0-9a-f-]{36})/mov$#', $endpoint, $m)) {
    $user = require_auth();
    $reportId = $m[1];
    $rowId = $m[2];

    require_report_editable(load_report_basic($reportId), $user);
    $rowChk = $pdo->prepare("SELECT 1 FROM report_rows WHERE id = ? AND report_id = ?");
    $rowChk->execute([$rowId, $reportId]);
    if (!$rowChk->fetch()) {
        error_response(404, 'not_found', 'Report row not found. Save the report first, then upload.');
    }

    if (empty($_FILES['file'])) {
        // PHP drops the whole body when it exceeds post_max_size, so $_FILES is empty.
        error_response(422, 'validation_failed', 'The file is too large for the server (limit ' . ini_get('post_max_size') . ') or no file was selected.', ['file' => 'File is required.']);
    }
    if ($_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $upMsg = upload_error_message($_FILES['file']['error']);
        error_response(422, 'validation_failed', $upMsg, ['file' => $upMsg]);
    }
    if (!is_uploaded_file($_FILES['file']['tmp_name'])) {
        error_response(422, 'validation_failed', 'Select a file to upload.', ['file' => 'File is required.']);
    }

    list($maxMb, $allowedExt) = upload_rules();
    $origName = preg_replace('/[\x00-\x1f\x7f"\\\\\/]/', '_', basename($_FILES['file']['name']));
    $origName = mb_substr($origName, 0, 200);
    $tmpName = $_FILES['file']['tmp_name'];
    $size = filesize($tmpName);
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if ($ext === '' || !in_array($ext, $allowedExt, true)) {
        error_response(422, 'validation_failed', 'This file type is not allowed. Allowed: ' . implode(', ', $allowedExt) . '.', ['file' => 'File type not allowed.']);
    }
    if ($size > $maxMb * 1024 * 1024) {
        error_response(422, 'validation_failed', "File exceeds the {$maxMb} MB limit.", ['file' => 'File too large.']);
    }
    $mime = canonical_mime_for_extension($ext);
    if (!mime_matches_extension($ext, $mime, $tmpName)) {
        error_response(422, 'validation_failed', 'The file content does not match its extension.', ['file' => 'File content does not match its type.']);
    }
    $sha256 = hash_file('sha256', $tmpName);

    $storageDir = __DIR__ . '/../data/files/mov/' . substr($sha256, 0, 2);
    if (!is_dir($storageDir)) {
        @mkdir($storageDir, 0755, true);
    }
    $fileId = generate_uuid();
    $storageKey = 'mov/' . substr($sha256, 0, 2) . '/' . $fileId . '.' . $ext;
    $targetPath = __DIR__ . '/../data/files/' . $storageKey;
    if (!move_uploaded_file($tmpName, $targetPath)) {
        error_response(500, 'server_error', 'Could not store the uploaded file.');
    }
    @chmod($targetPath, 0644);

    $now = date('c');
    $stmt = $pdo->prepare("
        INSERT INTO mov_files (id, row_id, original_name, extension, mime_type, size_bytes, sha256, storage_key, uploaded_by, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([$fileId, $rowId, $origName, $ext, $mime, $size, $sha256, $storageKey, $user['id'], $now]);

    record_audit_log('mov.uploaded', 'mov_files', $fileId, ['original_name' => $origName, 'report_id' => $reportId]);

    json_response([
        'id' => $fileId,
        'original_name' => $origName,
        'extension' => $ext,
        'mime_type' => $mime,
        'size_bytes' => $size,
        'created_at' => $now,
        'previewable' => true
    ], null, 201);
}

if ($method === 'GET' && preg_match('#^mov/([0-9a-f-]{36})/file$#', $endpoint, $m)) {
    $user = require_auth();
    $movId = $m[1];
    $stmt = $pdo->prepare("
        SELECT f.*, r.owner_id AS report_owner_id, r.status AS report_status
        FROM mov_files f
        JOIN report_rows rr ON rr.id = f.row_id
        JOIN reports r ON r.id = rr.report_id
        WHERE f.id = ?
    ");
    $stmt->execute([$movId]);
    $mov = $stmt->fetch();
    if (!$mov) {
        error_response(404, 'not_found', 'File not found.');
    }
    require_report_view(['owner_id' => $mov['report_owner_id'], 'status' => $mov['report_status']], $user);
    $path = __DIR__ . '/../data/files/' . $mov['storage_key'];
    if (!file_exists($path)) {
        error_response(404, 'not_found', 'Stored file missing on disk.');
    }
    $inline = isset($_GET['download']) && $_GET['download'] === '1' ? false : in_array($mov['extension'], ['pdf', 'png', 'jpg', 'jpeg', 'jfif'], true);
    header('Content-Type: ' . canonical_mime_for_extension($mov['extension']));
    header('X-Content-Type-Options: nosniff');
    if (!($inline && $mov['extension'] === 'pdf')) {
        header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox");
    }
    header('Cache-Control: private, no-store');
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . rawurlencode($mov['original_name']) . '"; filename*=UTF-8\'\'' . rawurlencode($mov['original_name']));
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

if ($method === 'DELETE' && preg_match('#^mov/([0-9a-f-]{36})$#', $endpoint, $m)) {
    $user = require_auth();
    $movId = $m[1];
    $stmt = $pdo->prepare("
        SELECT f.*, r.owner_id AS report_owner_id, r.status AS report_status
        FROM mov_files f
        JOIN report_rows rr ON rr.id = f.row_id
        JOIN reports r ON r.id = rr.report_id
        WHERE f.id = ?
    ");
    $stmt->execute([$movId]);
    $mov = $stmt->fetch();
    if ($mov) {
        require_report_editable(['owner_id' => $mov['report_owner_id'], 'status' => $mov['report_status']], $user);
        $path = __DIR__ . '/../data/files/' . $mov['storage_key'];
        if (file_exists($path)) @unlink($path);
        $del = $pdo->prepare("DELETE FROM mov_files WHERE id = ?");
        $del->execute([$movId]);
    }
    json_response(['deleted' => true]);
}

if ($method === 'GET' && preg_match('#^report-signatures/([0-9a-f-]{36})/image$#', $endpoint, $m)) {
    $user = require_auth();
    $sigId = $m[1];
    $stmt = $pdo->prepare("
        SELECT s.signature_key, s.signer_id,
               (SELECT us.storage_key FROM user_signatures us WHERE us.user_id = s.signer_id) AS current_signature_key,
               r.owner_id, r.status
        FROM report_signatures s JOIN reports r ON r.id = s.report_id
        WHERE s.id = ?
    ");
    $stmt->execute([$sigId]);
    $sigRow = $stmt->fetch();
    if (!$sigRow) {
        error_response(404, 'not_found', 'No signature image.');
    }
    require_report_view($sigRow, $user);
    // Prefer the frozen signature key saved with the report. If that old file was
    // replaced/removed later from My Profile, fall back to the signer's current
    // uploaded e-signature instead of returning a broken image.
    $key = $sigRow['signature_key'] ?: $sigRow['current_signature_key'];
    $path = $key ? (__DIR__ . '/../data/files/' . $key) : '';
    if (!$key || !is_file($path)) {
        $key = $sigRow['current_signature_key'];
        $path = $key ? (__DIR__ . '/../data/files/' . $key) : '';
    }
    if (!$key || !is_file($path)) {
        error_response(404, 'not_found', 'Signature file not found. Please upload the signer signature again in My Profile.');
    }
    header('Content-Type: image/png');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    readfile($path);
    exit;
}

// CID Form 2 principal signature image / upload / removal.
if ($method === 'GET' && preg_match('#^visits/([0-9a-f-]{36})/schools/([^/]+)/signature$#', $endpoint, $m)) {
    $user=require_auth(); $visitId=$m[1]; $schoolCode=rawurldecode($m[2]); require_visit_access($pdo,$visitId,$user);
    $st=$pdo->prepare("SELECT signature_key FROM visit_school_signatures WHERE visit_id=? AND school_code=?"); $st->execute([$visitId,$schoolCode]); $key=$st->fetchColumn();
    if(!$key){$st=$pdo->prepare("SELECT signature_key FROM school_principals WHERE school_code=?");$st->execute([$schoolCode]);$key=$st->fetchColumn();}
    $path=$key?__DIR__.'/../data/files/'.$key:''; if(!$key||!is_file($path)) error_response(404,'not_found','No principal signature saved.');
    $ext=strtolower(pathinfo($path,PATHINFO_EXTENSION)); header('Content-Type: '.canonical_mime_for_extension($ext)); header('Cache-Control: private, no-store'); readfile($path); exit;
}
if ($method === 'PUT' && preg_match('#^visits/([0-9a-f-]{36})/schools/([^/]+)/signature$#', $endpoint, $m)) {
    $user=require_auth(); $visitId=$m[1]; $schoolCode=rawurldecode($m[2]); $v=require_visit_access($pdo,$visitId,$user);
    if($v['status']!=='draft' && !is_admin_role($user['role'])) error_response(409,'conflict','Move the visit back to draft before changing signatures.');
    $school=$pdo->prepare("SELECT vs.school_name,COALESCE(NULLIF(vs.school_head,''),sp.principal_name,'') principal_name,COALESCE(NULLIF(vs.designation,''),sp.designation,'School Principal') designation FROM visit_schools vs LEFT JOIN school_principals sp ON sp.school_code=vs.school_code WHERE vs.visit_id=? AND vs.school_code=?"); $school->execute([$visitId,$schoolCode]); $sr=$school->fetch();
    if(!$sr) error_response(404,'not_found','Selected school is not attached to this visit. Save the form first.');
    [$bytes,$ext]=signature_upload_bytes(); $dir=__DIR__.'/../data/files/visit-signatures'; if(!is_dir($dir) && !@mkdir($dir,0755,true) && !is_dir($dir)) error_response(500,'storage_unavailable','Cannot create the visit-signatures folder. Check data/files permissions.'); if(!is_writable($dir)) error_response(500,'storage_unavailable','The visit-signatures folder is not writable. Check hosting permissions.'); $key='visit-signatures/'.generate_uuid().'.'.$ext; $target=__DIR__.'/../data/files/'.$key; if(@file_put_contents($target,$bytes)===false) error_response(500,'storage_unavailable','Could not save the signature image. Check data/files permissions.'); $now=date('c');
    $old=$pdo->prepare("SELECT signature_key FROM visit_school_signatures WHERE visit_id=? AND school_code=?");$old->execute([$visitId,$schoolCode]);$oldKey=$old->fetchColumn();
    // Compatible with older SQLite builds: update first, then insert when no row exists.
    // Do not use UPSERT ... ON CONFLICT because the production host rejects that syntax.
    try {
        $up=$pdo->prepare("UPDATE visit_school_signatures SET principal_name=?,designation=?,signature_key=?,uploaded_by=?,updated_at=? WHERE visit_id=? AND school_code=?");
        $up->execute([$sr['principal_name'],$sr['designation'],$key,$user['id'],$now,$visitId,$schoolCode]);
        if($up->rowCount()===0){
            $ins=$pdo->prepare("INSERT INTO visit_school_signatures(id,visit_id,school_code,principal_name,designation,signature_key,uploaded_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)");
            $ins->execute([generate_uuid(),$visitId,$schoolCode,$sr['principal_name'],$sr['designation'],$key,$user['id'],$now,$now]);
        }
    } catch (Exception $dbErr) { @unlink($target); @error_log('[SDO-MIR] principal signature DB save failed: '.$dbErr->getMessage()); error_response(500,'signature_save_failed','Signature image was received but could not be recorded in the database.'); }
    $globalRef=$pdo->prepare("SELECT 1 FROM school_principals WHERE signature_key=?");$globalRef->execute([$oldKey]); if($oldKey && $oldKey!==$key && !$globalRef->fetchColumn() && is_file(__DIR__.'/../data/files/'.$oldKey)) @unlink(__DIR__.'/../data/files/'.$oldKey);
    // Administrators may establish/update the reusable directory signature for this school.
    if(is_admin_role($user['role'])){$g=$pdo->prepare("UPDATE school_principals SET signature_key=?,signature_updated_at=?,updated_by=?,updated_at=? WHERE school_code=?");$g->execute([$key,$now,$user['id'],$now,$schoolCode]);}
    record_audit_log('visit.principal_signature_saved','visits',$visitId,['school_code'=>$schoolCode]); json_response(['saved'=>true]);
}
if ($method === 'DELETE' && preg_match('#^visits/([0-9a-f-]{36})/schools/([^/]+)/signature$#', $endpoint, $m)) {
    $user=require_auth(); $visitId=$m[1]; $schoolCode=rawurldecode($m[2]); $v=require_visit_access($pdo,$visitId,$user);
    if($v['status']!=='draft' && !is_admin_role($user['role'])) error_response(409,'conflict','Move the visit back to draft before changing signatures.');
    $st=$pdo->prepare("SELECT signature_key FROM visit_school_signatures WHERE visit_id=? AND school_code=?");$st->execute([$visitId,$schoolCode]);$key=$st->fetchColumn();
    $pdo->prepare("DELETE FROM visit_school_signatures WHERE visit_id=? AND school_code=?")->execute([$visitId,$schoolCode]);
    $globalRef=$pdo->prepare("SELECT 1 FROM school_principals WHERE signature_key=?");$globalRef->execute([$key]); if($key && !$globalRef->fetchColumn() && is_file(__DIR__.'/../data/files/'.$key)) @unlink(__DIR__.'/../data/files/'.$key);
    record_audit_log('visit.principal_signature_removed','visits',$visitId,['school_code'=>$schoolCode]); json_response(['deleted'=>true]);
}

// =====================================================================
// VISITS (CID Form 2)
// =====================================================================

if ($method === 'GET' && $endpoint === 'visits') {
    $user = require_auth();
    $page = max(1, (int)($_GET['page'] ?? 1));
    $pageSize = max(1, min(100, (int)($_GET['page_size'] ?? 10)));
    $offset = ($page - 1) * $pageSize;

    $where = [];
    $params = [];

    if (!is_admin_role($user['role'])) {
        $where[] = "v.owner_id = ?";
        $params[] = $user['id'];
    }

    if (!empty($_GET['status']) && in_array($_GET['status'], ['draft', 'submitted'], true)) {
        $where[] = "v.status = ?";
        $params[] = $_GET['status'];
    }
    if (!empty($_GET['q'])) {
        $where[] = "(v.school_name LIKE ? OR v.school_head LIKE ? OR v.visitor_name LIKE ?)";
        $params[] = '%' . $_GET['q'] . '%';
        $params[] = '%' . $_GET['q'] . '%';
        $params[] = '%' . $_GET['q'] . '%';
    }
    if (!empty($_GET['date_from'])) {
        $where[] = "v.visit_date >= ?";
        $params[] = $_GET['date_from'];
    }
    if (!empty($_GET['date_to'])) {
        $where[] = "v.visit_date <= ?";
        $params[] = $_GET['date_to'];
    }

    $whereSql = count($where) ? 'WHERE ' . implode(' AND ', $where) : '';

    $cStmt = $pdo->prepare("SELECT COUNT(*) FROM visits v $whereSql");
    $cStmt->execute($params);
    $total = (int)$cStmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT v.id, v.owner_id, v.school_id, v.school_name, v.school_code, v.visit_date, v.school_head,
               v.designation, v.visitor_name, v.visitor_position, v.created_at, v.updated_at,
               v.status, v.submitted_at,
               (SELECT COUNT(*) FROM visit_mov_files vm WHERE vm.visit_id = v.id AND vm.indicator_id IS NOT NULL) AS mov_count,
               u.full_name AS owner_name
        FROM visits v
        JOIN users u ON u.id = v.owner_id
        $whereSql
        ORDER BY v.visit_date DESC, v.rowid DESC
        LIMIT $pageSize OFFSET $offset
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    json_response($rows, ['total' => $total, 'page' => $page, 'page_size' => $pageSize]);
}

if ($method === 'POST' && $endpoint === 'visits') {
    $user = require_auth();
    $body = get_json_body();
    $vDate = $body['visit_date'] ?? date('Y-m-d');
    $schoolId = !empty($body['school_id']) ? $body['school_id'] : null;

    $schoolName = '';
    $schoolCode = '';
    if ($schoolId) {
        $sStmt = $pdo->prepare("SELECT name, school_code FROM schools WHERE id = ?");
        $sStmt->execute([$schoolId]);
        $sRow = $sStmt->fetch();
        if ($sRow) {
            $schoolName = $sRow['name'];
            $schoolCode = $sRow['school_code'] ?? '';
        }
    }

    $visitId = generate_uuid();
    $now = date('c');

    $stmt = $pdo->prepare("
        INSERT INTO visits (id, owner_id, school_id, school_name, school_code, visit_date, visitor_name, visitor_position, lock_version, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
    ");
    $stmt->execute([$visitId, $user['id'], $schoolId, $schoolName, $schoolCode, $vDate, $user['full_name'], $user['position_name'] ?? '', $now, $now]);

    record_audit_log('visit.created', 'visits', $visitId, ['school_name' => $schoolName, 'visit_date' => $vDate]);

    $getV = $pdo->prepare("SELECT v.*, u.full_name AS owner_name FROM visits v JOIN users u ON u.id = v.owner_id WHERE v.id = ?");
    $getV->execute([$visitId]);
    $newVisitRow = $getV->fetch();

    list($components, $responses) = get_visit_components_and_responses($pdo, $visitId);

    json_response([
        'visit' => array_merge(present_visit($newVisitRow), ['schools' => get_visit_schools($pdo, $visitId, $newVisitRow)]),
        'components' => $components,
        'responses' => [],
        'mov_files' => []
    ], null, 201);
}

if ($method === 'GET' && preg_match('#^visits/([0-9a-f-]{36})$#', $endpoint, $m)) {
    $user = require_auth();
    $visitId = $m[1];
    $stmt = $pdo->prepare("SELECT v.*, u.full_name AS owner_name FROM visits v JOIN users u ON u.id = v.owner_id WHERE v.id = ?");
    $stmt->execute([$visitId]);
    $visit = $stmt->fetch();
    if (!$visit) {
        error_response(404, 'not_found', 'Visit not found.');
    }
    if ((string)$visit['owner_id'] !== (string)$user['id'] && !is_admin_role($user['role'])) {
        error_response(403, 'forbidden', 'You do not have permission to view this visit.');
    }

    $certStmt = $pdo->prepare("SELECT prepared_date, conforme_date FROM visit_certifications WHERE visit_id = ?");
    $certStmt->execute([$visitId]);
    $cert = $certStmt->fetch() ?: null;

    list($components, $responses) = get_visit_components_and_responses($pdo, $visitId);
    $visitSchools = get_visit_schools($pdo, $visitId, $visit);

    json_response([
        'visit' => array_merge(present_visit($visit, $cert), ['schools' => $visitSchools]),
        'components' => $components,
        'responses' => $responses,
        'mov_files' => visit_mov_list($pdo, $visitId)
    ]);
}

if ($method === 'PUT' && preg_match('#^visits/([0-9a-f-]{36})/content$#', $endpoint, $m)) {
    $user = require_auth();
    $visitId = $m[1];
    $body = get_json_body();

    $stmt = $pdo->prepare("SELECT lock_version, owner_id FROM visits WHERE id = ?");
    $stmt->execute([$visitId]);
    $curr = $stmt->fetch();
    if (!$curr) {
        error_response(404, 'not_found', 'Visit not found.');
    }
    if ((string)$curr['owner_id'] !== (string)$user['id']) {
        error_response(403, 'forbidden', 'Only the owner can edit this visit.');
    }

    $lockVersion = (int)$curr['lock_version'];
    $newLock = $lockVersion + 1;
    $now = date('c');

    $upd = $pdo->prepare("
        UPDATE visits SET
            school_id = ?, school_name = ?, school_code = ?, visit_date = ?,
            school_head = ?, designation = ?, visitor_name = ?, visitor_position = ?,
            term_focus = ?, term_phase = ?, key_stages = ?, areas_of_concern = ?,
            mandated_reforms = ?, other_concerns = ?, observations = ?, ta_provided = ?,
            action_plan = ?, lock_version = ?, updated_at = ?
        WHERE id = ?
    ");
    $upd->execute([
        !empty($body['school_id']) ? $body['school_id'] : null,
        $body['school_name'] ?? '',
        $body['school_code'] ?? '',
        $body['visit_date'] ?? date('Y-m-d'),
        $body['school_head'] ?? '',
        $body['designation'] ?? '',
        $body['visitor_name'] ?? '',
        $body['visitor_position'] ?? '',
        !empty($body['term_focus']) ? $body['term_focus'] : null,
        !empty($body['term_phase']) ? $body['term_phase'] : null,
        isset($body['key_stages']) ? (is_string($body['key_stages']) ? $body['key_stages'] : json_encode($body['key_stages'])) : '[]',
        isset($body['areas_of_concern']) ? (is_string($body['areas_of_concern']) ? $body['areas_of_concern'] : json_encode($body['areas_of_concern'])) : '[]',
        isset($body['mandated_reforms']) ? (is_string($body['mandated_reforms']) ? $body['mandated_reforms'] : json_encode($body['mandated_reforms'])) : '[]',
        $body['other_concerns'] ?? '',
        $body['observations'] ?? '',
        $body['ta_provided'] ?? '',
        $body['action_plan'] ?? '',
        $newLock,
        $now,
        $visitId
    ]);

    // Replace the schools attached to this visit. Legacy single-school fields above retain School 1.
    if (isset($body['schools']) && is_array($body['schools'])) {
        save_visit_schools($pdo, $visitId, $body['schools']);
    } else {
        save_visit_schools($pdo, $visitId, [[
            'school_id'=>$body['school_id']??null,'school_name'=>$body['school_name']??'','school_code'=>$body['school_code']??'',
            'school_head'=>$body['school_head']??'','designation'=>$body['designation']??''
        ]]);
    }

    // Update certifications
    $certStmt = $pdo->prepare("INSERT OR REPLACE INTO visit_certifications (visit_id, prepared_date, conforme_date) VALUES (?, ?, ?)");
    $firstSchoolDate = !empty($body['schools'][0]['conforme_date']) ? $body['schools'][0]['conforme_date'] : ($body['conforme_date'] ?? null);
    $certStmt->execute([$visitId, $body['prepared_date'] ?? null, $firstSchoolDate]);

    // Update responses
    if (isset($body['responses']) && is_array($body['responses'])) {
        $delResp = $pdo->prepare("DELETE FROM visit_responses WHERE visit_id = ?");
        $delResp->execute([$visitId]);
        $insResp = $pdo->prepare("INSERT INTO visit_responses (visit_id, indicator_id, status, remarks) VALUES (?, ?, ?, ?)");
        foreach ($body['responses'] as $resp) {
            if (!empty($resp['indicator_id'])) {
                $insResp->execute([$visitId, $resp['indicator_id'], $resp['status'] ?? null, $resp['remarks'] ?? '']);
            }
        }
    }

    record_audit_log('visit.updated', 'visits', $visitId);
    json_response(['lock_version' => $newLock]);
}

if ($method === 'DELETE' && preg_match('#^visits/([0-9a-f-]{36})$#', $endpoint, $m)) {
    $user = require_auth();
    $visitId = $m[1];
    $keyStmt = $pdo->prepare("SELECT m.storage_key FROM visit_mov_files m JOIN visits v ON v.id = m.visit_id WHERE m.visit_id = ? AND v.owner_id = ?");
    $keyStmt->execute([$visitId, $user['id']]);
    $movKeys = array_column($keyStmt->fetchAll(), 'storage_key');
    $del = $pdo->prepare("DELETE FROM visits WHERE id = ? AND owner_id = ?");
    $del->execute([$visitId, $user['id']]);
    if ($del->rowCount() > 0) {
        foreach ($movKeys as $k) {
            $fp = __DIR__ . '/../data/files/' . $k;
            if (file_exists($fp)) @unlink($fp);
        }
    }
    record_audit_log('visit.deleted', 'visits', $visitId);
    json_response(['deleted' => true]);
}

// =====================================================================
// USERS MANAGEMENT
// =====================================================================

if ($method === 'GET' && $endpoint === 'users') {
    require_admin();
    $stmt = $pdo->query("
        SELECT u.id, u.email, u.full_name, u.is_active, u.must_change_password, u.created_at, u.updated_at,
               u.position_id, u.office_id, u.position_title,
               r.code AS role,
               COALESCE(p.name, NULLIF(u.position_title, '')) AS position_name,
               o.name AS office_name,
               EXISTS (SELECT 1 FROM user_signatures s WHERE s.user_id = u.id) AS has_signature,
               (SELECT COUNT(*) FROM reports x WHERE x.owner_id = u.id AND x.status = 'draft') AS reports_draft,
               (SELECT COUNT(*) FROM reports x WHERE x.owner_id = u.id AND x.status = 'submitted') AS reports_submitted,
               (SELECT COUNT(*) FROM reports x WHERE x.owner_id = u.id AND x.status = 'noted') AS reports_noted,
               (SELECT COUNT(*) FROM reports x WHERE x.owner_id = u.id AND x.status = 'approved') AS reports_approved,
               (SELECT COUNT(*) FROM visits v WHERE v.owner_id = u.id) AS visits_total,
               (SELECT COUNT(*) FROM mov_files m WHERE m.uploaded_by = u.id) AS files_total,
               (SELECT MAX(a.created_at) FROM audit_logs a WHERE a.user_id = u.id AND a.action = 'auth.login') AS last_login_at,
               (SELECT MAX(a.created_at) FROM audit_logs a WHERE a.user_id = u.id AND a.action != 'auth.login_failed') AS last_activity_at
        FROM users u
        JOIN roles r ON r.id = u.role_id
        LEFT JOIN positions p ON p.id = u.position_id
        LEFT JOIN offices o ON o.id = u.office_id
        WHERE u.deleted_at IS NULL
        ORDER BY u.full_name COLLATE NOCASE
    ");
    $list = [];
    while ($row = $stmt->fetch()) {
        $list[] = format_user_with_activity($row);
    }
    json_response($list);
}

if ($method === 'POST' && $endpoint === 'users') {
    require_admin();
    $body = get_json_body();
    $fullName = trim($body['full_name'] ?? '');
    $email = strtolower(trim($body['email'] ?? ''));
    $roleCode = trim($body['role'] ?? 'employee');
    $positionId = !empty($body['position_id']) ? trim($body['position_id']) : null;
    $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;
    $password = (string)($body['password'] ?? '');

    $errors = [];
    if (strlen($fullName) < 2 || strlen($fullName) > 120) {
        $errors['full_name'] = 'Full name must be between 2 and 120 characters.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter a valid email address.';
    }
    if ($password !== '' && ($pwErr = password_error($password))) {
        $errors['password'] = $pwErr;
    }
    if ($errors) {
        error_response(422, 'validation_failed', 'Validation failed.', $errors);
    }

    if ($roleCode === 'developer') {
        if (!is_developer_session()) {
            error_response(403, 'forbidden', 'Only the developer can assign the developer role.');
        }
        if (!in_array($email, DEV_EMAILS, true)) {
            error_response(422, 'validation_failed', 'The Developer role is reserved.', ['role' => 'The Developer role is reserved.']);
        }
        $roleCode = 'admin';
    }
    $rStmt = $pdo->prepare("SELECT id FROM roles WHERE code = ?");
    $rStmt->execute([$roleCode]);
    $roleId = $rStmt->fetchColumn();
    if ($roleCode === 'developer' && !is_developer_session()) {
        error_response(403, 'forbidden', 'Only the developer can assign the developer role.');
    }
    if (!$roleId) {
        error_response(422, 'validation_failed', 'Invalid role selected.', ['role' => 'Select a valid role.']);
    }

    if ($positionId) {
        $pStmt = $pdo->prepare("SELECT id FROM positions WHERE id = ?");
        $pStmt->execute([$positionId]);
        if (!$pStmt->fetchColumn()) {
            error_response(422, 'validation_failed', 'Invalid position selected.', ['position_id' => 'Select a valid position.']);
        }
    }

    $exists = $pdo->prepare("SELECT 1 FROM users WHERE LOWER(email) = ?");
    $exists->execute([$email]);
    if ($exists->fetch()) {
        error_response(409, 'conflict', 'A user with this email already exists.');
    }

    $tempPassword = null;
    $mustChangePassword = 0;
    if ($password !== '') {
        $hash = password_hash($password, PASSWORD_BCRYPT);
    } else {
        $tempPassword = temp_password();
        $hash = password_hash($tempPassword, PASSWORD_BCRYPT);
        $mustChangePassword = 1;
    }

    $userId = generate_uuid();
    $now = date('c');

    try {
        $ins = $pdo->prepare("
            INSERT INTO users (id, email, full_name, password_hash, role_id, position_id, is_active, must_change_password, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $ins->execute([$userId, $email, $fullName, $hash, $roleId, $positionId, $isActive, $mustChangePassword, $now, $now]);
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'UNIQUE') !== false || $e->getCode() == 23000) {
            error_response(409, 'conflict', 'A user with this email already exists.');
        }
        @error_log('[SDO-MIR] user insert failed: ' . $e->getMessage());
        error_response(500, 'database_error', 'A database error occurred.');
    }

    record_audit_log('user.created', 'user', $userId, ['email' => $email, 'role' => $roleCode]);

    $createdUser = get_user_full($userId);
    json_response([
        'user' => $createdUser,
        'temporary_password' => $tempPassword
    ], null, 201);
}

if ($method === 'PUT' && preg_match('#^users/([0-9a-f-]{36})$#', $endpoint, $m)) {
    $admin = require_admin();
    $userId = $m[1];

    $trq = $pdo->prepare("SELECT LOWER(email) FROM users WHERE id = ?");
    $trq->execute([$userId]);
    if (in_array($trq->fetchColumn(), DEV_EMAILS, true) && !is_developer_session()) {
        error_response(403, 'forbidden', 'You cannot modify the developer account.');
    }
    $uStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $uStmt->execute([$userId]);
    $target = $uStmt->fetch();
    if (!$target) {
        error_response(404, 'not_found', 'User not found.');
    }

    $body = get_json_body();
    $fullName = trim($body['full_name'] ?? '');
    $email = strtolower(trim($body['email'] ?? ''));
    $roleCode = trim($body['role'] ?? 'employee');
    $positionId = !empty($body['position_id']) ? trim($body['position_id']) : null;
    $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;

    $errors = [];
    if (strlen($fullName) < 2 || strlen($fullName) > 120) {
        $errors['full_name'] = 'Full name must be between 2 and 120 characters.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter a valid email address.';
    }
    if ($errors) {
        error_response(422, 'validation_failed', 'Validation failed.', $errors);
    }

    if ($roleCode === 'developer') {
        if (!is_developer_session()) {
            error_response(403, 'forbidden', 'Only the developer can assign the developer role.');
        }
        if (!in_array($email, DEV_EMAILS, true)) {
            error_response(422, 'validation_failed', 'The Developer role is reserved.', ['role' => 'The Developer role is reserved.']);
        }
        $roleCode = 'admin';
    }
    $rStmt = $pdo->prepare("SELECT id FROM roles WHERE code = ?");
    $rStmt->execute([$roleCode]);
    $roleId = $rStmt->fetchColumn();
    if ($roleCode === 'developer' && !is_developer_session()) {
        error_response(403, 'forbidden', 'Only the developer can assign the developer role.');
    }
    if (!$roleId) {
        error_response(422, 'validation_failed', 'Invalid role selected.', ['role' => 'Select a valid role.']);
    }

    if ($positionId) {
        $pStmt = $pdo->prepare("SELECT id FROM positions WHERE id = ?");
        $pStmt->execute([$positionId]);
        if (!$pStmt->fetchColumn()) {
            error_response(422, 'validation_failed', 'Invalid position selected.', ['position_id' => 'Select a valid position.']);
        }
    }

    if ($target['id'] === $admin['id'] && ($roleCode !== (is_developer_session() ? 'admin' : $admin['role']) || !$isActive)) {
        error_response(403, 'forbidden', 'You cannot remove your own administrator access.');
    }

    $collision = $pdo->prepare("SELECT 1 FROM users WHERE LOWER(email) = ? AND id != ?");
    $collision->execute([$email, $userId]);
    if ($collision->fetch()) {
        error_response(409, 'conflict', 'A user with this email already exists.');
    }

    $now = date('c');
    try {
        $upd = $pdo->prepare("
            UPDATE users
            SET email = ?, full_name = ?, role_id = ?, position_id = ?, is_active = ?, updated_at = ?
            WHERE id = ?
        ");
        $upd->execute([$email, $fullName, $roleId, $positionId, $isActive, $now, $userId]);
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'UNIQUE') !== false || $e->getCode() == 23000) {
            error_response(409, 'conflict', 'A user with this email already exists.');
        }
        @error_log('[SDO-MIR] user insert failed: ' . $e->getMessage());
        error_response(500, 'database_error', 'A database error occurred.');
    }

    record_audit_log('user.updated', 'user', $userId, ['role' => $roleCode, 'is_active' => (bool)$isActive]);

    $updatedUser = get_user_full($userId);
    json_response($updatedUser);
}

// Delete a user (DEVELOPER only).
// audit_logs is append-only (database triggers block UPDATE/DELETE), so the account row has to stay for the
// audit trail to keep pointing at it. "Delete" therefore hides and disables the account: it disappears from the
// Users list, can no longer sign in, and its email address is freed for reuse. The draft reports, school visits
// and uploaded MOV files it owns are removed. Refused when it owns reports already in the approval workflow.
if ($method === 'DELETE' && preg_match('#^users/([0-9a-f-]{36})$#', $endpoint, $m)) {
    $admin = require_admin();
    $userId = $m[1];
    require_developer();

    $uStmt = $pdo->prepare("SELECT id, email, full_name, deleted_at FROM users WHERE id = ?");
    $uStmt->execute([$userId]);
    $target = $uStmt->fetch();
    if (!$target || $target['deleted_at'] !== null) {
        error_response(404, 'not_found', 'User not found.');
    }
    if ((string)$target['id'] === (string)$admin['id']) {
        error_response(403, 'forbidden', 'You cannot delete your own account.');
    }

    $wf = $pdo->prepare("SELECT COUNT(*) FROM reports WHERE owner_id = ? AND status <> 'draft'");
    $wf->execute([$userId]);
    $inWorkflow = (int)$wf->fetchColumn();
    if ($inWorkflow > 0) {
        error_response(409, 'conflict', "This user has $inWorkflow report" . ($inWorkflow === 1 ? ' that was' : 's that were') . " already submitted, noted or approved, so the account cannot be deleted. Deactivate it instead (Edit, then untick Active).");
    }

    $col = function ($sql) use ($pdo, $userId) {
        $st = $pdo->prepare($sql);
        $st->execute([$userId]);
        return array_column($st->fetchAll(), 'k');
    };
    $fileKeys = array_merge(
        $col("SELECT f.storage_key AS k FROM mov_files f JOIN report_rows rr ON rr.id = f.row_id JOIN reports r ON r.id = rr.report_id WHERE r.owner_id = ?"),
        $col("SELECT f.storage_key AS k FROM visit_mov_files f JOIN visits v ON v.id = f.visit_id WHERE v.owner_id = ?")
    );

    $reportIds = "(SELECT id FROM reports WHERE owner_id = ?)";
    $rowIds = "(SELECT id FROM report_rows WHERE report_id IN $reportIds)";
    $visitIds = "(SELECT id FROM visits WHERE owner_id = ?)";
    $steps = [
        "DELETE FROM mov_files WHERE row_id IN $rowIds",
        "DELETE FROM report_row_venues WHERE row_id IN $rowIds",
        "DELETE FROM report_row_quantities WHERE row_id IN $rowIds",
        "DELETE FROM report_rows WHERE report_id IN $reportIds",
        "DELETE FROM report_signatures WHERE report_id IN $reportIds",
        "DELETE FROM report_status_history WHERE report_id IN $reportIds",
        "DELETE FROM reports WHERE owner_id = ?",
        "DELETE FROM visit_mov_files WHERE visit_id IN $visitIds",
        "DELETE FROM visit_responses WHERE visit_id IN $visitIds",
        "DELETE FROM visit_certifications WHERE visit_id IN $visitIds",
        "DELETE FROM visits WHERE owner_id = ?",
    ];

    try {
        $pdo->beginTransaction();
        foreach ($steps as $sql) {
            try {
                $st = $pdo->prepare($sql);
                $st->execute([$userId]);
            } catch (PDOException $e) {
                // Optional tables that do not exist in this database are skipped.
                if (stripos($e->getMessage(), 'no such table') === false) {
                    throw $e;
                }
            }
        }
        $now = date('c');
        $mark = $pdo->prepare("UPDATE users SET deleted_at = ?, is_active = 0, email = ?, updated_at = ? WHERE id = ?");
        $mark->execute([$now, 'deleted-' . $userId . '@deleted.invalid', $now, $userId]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        @error_log('[SDO-MIR] user delete failed: ' . $e->getMessage());
        error_response(500, 'server_error', 'The user could not be deleted. Nothing was changed.');
    }

    foreach (array_unique($fileKeys) as $k) {
        if (!$k) continue;
        $fp = __DIR__ . '/../data/files/' . $k;
        if (is_file($fp)) @unlink($fp);
    }
    record_audit_log('user.deleted', 'user', $userId, ['email' => $target['email'], 'full_name' => $target['full_name']]);
    json_response(['deleted' => true]);
}

if ($method === 'POST' && preg_match('#^users/([0-9a-f-]{36})/reset-password$#', $endpoint, $m)) {
    require_admin();
    $userId = $m[1];
    require_developer();
    $exStmt = $pdo->prepare("SELECT 1 FROM users WHERE id = ? AND deleted_at IS NULL");
    $exStmt->execute([$userId]);
    if (!$exStmt->fetch()) {
        error_response(404, 'not_found', 'User not found.');
    }
    $tempPw = temp_password();
    $hash = password_hash($tempPw, PASSWORD_BCRYPT);
    $upd = $pdo->prepare("UPDATE users SET password_hash = ?, must_change_password = 1, updated_at = ? WHERE id = ?");
    $upd->execute([$hash, date('c'), $userId]);
    record_audit_log('user.password_reset', 'user', $userId);
    json_response(['temporary_password' => $tempPw]);
}

if ($method === 'GET' && preg_match('#^admin/users/([0-9a-f-]{36})/profile$#', $endpoint, $m)) {
    require_admin();
    $userId = $m[1];
    $user = get_user_full($userId);
    $userId = $m[1];
    $user = get_user_full($userId);
    if (!$user) {
        error_response(404, 'not_found', 'User not found.');
    }

    $since = date('c', strtotime('-30 days'));
    $loginsStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE user_id = ? AND action = 'auth.login' AND created_at >= ?");
    $loginsStmt->execute([$userId, $since]);
    $logins30d = (int)$loginsStmt->fetchColumn();

    $failedLoginsStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE user_id = ? AND action = 'auth.login_failed' AND created_at >= ?");
    $failedLoginsStmt->execute([$userId, $since]);
    $failedLogins30d = (int)$failedLoginsStmt->fetchColumn();

    $filesBytesStmt = $pdo->prepare("SELECT COALESCE(SUM(size_bytes), 0) FROM mov_files WHERE uploaded_by = ?");
    $filesBytesStmt->execute([$userId]);
    $filesBytes = (int)$filesBytesStmt->fetchColumn();

    $reportsStmt = $pdo->prepare("
        SELECT r.id, r.owner_id, r.period_start, r.period_end, r.status, r.version, r.created_at, r.updated_at,
               u.full_name AS owner_name, COALESCE(p.name, u.position_title) AS position_name,
               (SELECT COUNT(*) FROM report_rows w WHERE w.report_id = r.id) AS row_count,
               (SELECT COUNT(*) FROM mov_files m JOIN report_rows w ON w.id = m.row_id WHERE w.report_id = r.id) AS file_count,
               (SELECT MAX(h.created_at) FROM report_status_history h WHERE h.report_id = r.id AND h.to_status = 'submitted') AS submitted_at
        FROM reports r
        JOIN users u ON u.id = r.owner_id
        LEFT JOIN positions p ON p.id = r.position_id
        WHERE r.owner_id = ?
        ORDER BY r.period_start DESC, r.rowid DESC
        LIMIT 200
    ");
    $reportsStmt->execute([$userId]);
    $reportsRaw = $reportsStmt->fetchAll();
    $reports = [];
    foreach ($reportsRaw as $rep) {
        $rep['version'] = (int)$rep['version'];
        $rep['row_count'] = (int)$rep['row_count'];
        $rep['file_count'] = (int)$rep['file_count'];
        $reports[] = $rep;
    }

    $visitsStmt = $pdo->prepare("
        SELECT v.id, v.school_name, v.visit_date, v.created_at, v.updated_at
        FROM visits v
        WHERE v.owner_id = ?
        ORDER BY v.visit_date DESC, v.rowid DESC
        LIMIT 200
    ");
    $visitsStmt->execute([$userId]);
    $visits = $visitsStmt->fetchAll();

    $filesStmt = $pdo->prepare("
        SELECT m.id, m.original_name, m.extension, m.size_bytes, m.created_at, r.report_id,
               rep.status AS report_status, rep.period_start, rep.period_end
        FROM mov_files m
        JOIN report_rows r ON r.id = m.row_id
        JOIN reports rep ON rep.id = r.report_id
        WHERE m.uploaded_by = ?
        ORDER BY m.created_at DESC, m.rowid DESC
        LIMIT 200
    ");
    $filesStmt->execute([$userId]);
    $filesRaw = $filesStmt->fetchAll();
    $files = [];
    $openable = ['draft', 'submitted', 'noted', 'approved', 'returned'];
    foreach ($filesRaw as $f) {
        $f['size_bytes'] = (int)$f['size_bytes'];
        $f['can_open'] = in_array($f['report_status'], $openable, true);
        $files[] = $f;
    }

    $activity = $user['activity'];
    $activity['files_bytes'] = $filesBytes;
    $activity['logins_30d'] = $logins30d;
    $activity['failed_logins_30d'] = $failedLogins30d;

    json_response([
        'user' => $user,
        'activity' => $activity,
        'reports' => $reports,
        'visits' => $visits,
        'files' => $files,
    ]);
}

// =====================================================================
// ADMINISTRATION MONITORING & REFERENCE DATA
// =====================================================================

if ($method === 'GET' && $endpoint === 'admin/summary') {
    require_admin();
    $usersTotal = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE deleted_at IS NULL")->fetchColumn();
    $usersActive = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE is_active = 1 AND deleted_at IS NULL")->fetchColumn();

    $rDraft = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status = 'draft'")->fetchColumn();
    $rSub = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status = 'submitted'")->fetchColumn();
    $rNoted = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status = 'noted'")->fetchColumn();
    $rApp = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status = 'approved'")->fetchColumn();

    $visits = (int)$pdo->query("SELECT COUNT(*) FROM visits")->fetchColumn();
    $filesCount = (int)$pdo->query("SELECT COUNT(*) FROM mov_files")->fetchColumn();
    $filesBytes = (int)$pdo->query("SELECT COALESCE(SUM(size_bytes), 0) FROM mov_files")->fetchColumn();

    $daily = [];
    for ($i = 13; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i days"));
        $dSt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE created_at LIKE ?");
        $dSt->execute([$d . '%']);
        $cnt = (int)$dSt->fetchColumn();
        $daily[] = ['date' => $d, 'events' => $cnt];
    }

    $weekAgo = date('c', strtotime('-7 days'));
    $wq = function ($sql) use ($pdo, $weekAgo) {
        $st = $pdo->prepare($sql);
        $st->execute([$weekAgo]);
        return (int)$st->fetchColumn();
    };
    $wEvents = $wq("SELECT COUNT(*) FROM audit_logs WHERE created_at >= ?");
    $wActiveUsers = $wq("SELECT COUNT(DISTINCT user_id) FROM audit_logs WHERE user_id IS NOT NULL AND created_at >= ?");
    $wLogins = $wq("SELECT COUNT(*) FROM audit_logs WHERE action = 'auth.login' AND created_at >= ?");
    $wFailed = $wq("SELECT COUNT(*) FROM audit_logs WHERE action = 'auth.login_failed' AND created_at >= ?");

    $recentStmt = $pdo->query("
        SELECT a.id, a.user_id, a.action, a.entity_type, a.entity_id, a.metadata, a.ip_address, a.created_at,
               u.full_name AS user_name
        FROM audit_logs a
        LEFT JOIN users u ON u.id = a.user_id
        ORDER BY a.created_at DESC
        LIMIT 10
    ");
    $recent = $recentStmt->fetchAll();

    json_response([
        'users' => ['total' => $usersTotal, 'active' => $usersActive],
        'reports' => ['draft' => $rDraft, 'submitted' => $rSub, 'noted' => $rNoted, 'approved' => $rApp, 'total' => $rDraft + $rSub + $rNoted + $rApp],
        'visits' => $visits,
        'files' => ['total' => $filesCount, 'bytes' => $filesBytes],
        'week' => ['events' => $wEvents, 'active_users' => max(1, $wActiveUsers), 'logins' => $wLogins, 'failed_logins' => $wFailed],
        'daily' => $daily,
        'recent' => $recent
    ]);
}

if ($method === 'GET' && $endpoint === 'admin/reports-overview') {
    require_admin();
    $page = max(1, (int)($_GET['page'] ?? 1));
    $pageSize = max(1, min(100, (int)($_GET['page_size'] ?? 10)));
    $offset = ($page - 1) * $pageSize;

    $where = [];
    $params = [];

    if (!empty($_GET['status'])) {
        $where[] = "r.status = ?";
        $params[] = $_GET['status'];
    }
    if (!empty($_GET['owner_id'])) {
        $where[] = "r.owner_id = ?";
        $params[] = $_GET['owner_id'];
    }
    if (!empty($_GET['period_from'])) {
        $where[] = "r.period_end >= ?";
        $params[] = $_GET['period_from'];
    }
    if (!empty($_GET['period_to'])) {
        $where[] = "r.period_start <= ?";
        $params[] = $_GET['period_to'];
    }

    $whereSql = count($where) ? 'WHERE ' . implode(' AND ', $where) : '';
    $sortKey = $_GET['sort'] ?? 'updated';
    $sortDir = (($_GET['order'] ?? 'desc') === 'asc') ? 'ASC' : 'DESC';
    $statusExpr = "CASE WHEN r.status = 'draft' THEN r.updated_at ELSE COALESCE((SELECT MAX(hx.created_at) FROM report_status_history hx WHERE hx.report_id=r.id AND hx.to_status=r.status),r.updated_at) END";
    $sortSql = [
        'updated' => $statusExpr,
        'submitted' => "COALESCE((SELECT MAX(hs.created_at) FROM report_status_history hs WHERE hs.report_id=r.id AND hs.to_status='submitted'),r.updated_at)",
        'period' => 'r.period_start',
        'owner' => 'u.full_name COLLATE NOCASE',
        'status' => 'r.status'
    ][$sortKey] ?? $statusExpr;

    $cStmt = $pdo->prepare("SELECT COUNT(*) FROM reports r $whereSql");
    $cStmt->execute($params);
    $total = (int)$cStmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT r.id, r.owner_id, r.position_id, r.division_office, r.period_start, r.period_end, r.status, r.version, r.created_at, r.updated_at,
               u.full_name AS owner_name, COALESCE(p.name, u.position_title) AS position_name,
               (SELECT COUNT(*) FROM report_rows rw WHERE rw.report_id = r.id) AS row_count,
               (SELECT COUNT(*) FROM mov_files m JOIN report_rows rw ON rw.id = m.row_id WHERE rw.report_id = r.id) AS file_count,
               (SELECT MAX(h.created_at) FROM report_status_history h WHERE h.report_id = r.id AND h.to_status = 'submitted') AS submitted_at,
               CASE WHEN r.status = 'draft' THEN r.updated_at ELSE COALESCE((SELECT MAX(h2.created_at) FROM report_status_history h2 WHERE h2.report_id=r.id AND h2.to_status=r.status),r.updated_at) END AS status_date_at
        FROM reports r
        JOIN users u ON u.id = r.owner_id
        LEFT JOIN positions p ON p.id = r.position_id
        $whereSql
        ORDER BY $sortSql $sortDir, r.rowid DESC
        LIMIT $pageSize OFFSET $offset
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$rep) {
        $rep['version'] = (int)$rep['version'];
        $rep['row_count'] = (int)$rep['row_count'];
        $rep['file_count'] = (int)$rep['file_count'];
        $rep['updated_at'] = $rep['status_date_at'] ?? $rep['updated_at'];
    }
    unset($rep);

    json_response($rows, ['total' => $total, 'page' => $page, 'page_size' => $pageSize]);
}

if ($method === 'GET' && $endpoint === 'admin/audit-logs') {
    require_admin();
    $page = max(1, (int)($_GET['page'] ?? 1));
    $pageSize = max(1, min(100, (int)($_GET['page_size'] ?? 10)));
    $offset = ($page - 1) * $pageSize;

    $where = [];
    $params = [];

    if (!empty($_GET['user_id'])) {
        $where[] = "(a.user_id = ? OR (a.entity_type = 'user' AND a.entity_id = ?))";
        $params[] = $_GET['user_id'];
        $params[] = $_GET['user_id'];
    }
    if (!empty($_GET['action'])) {
        $where[] = "a.action = ?";
        $params[] = $_GET['action'];
    }
    if (!empty($_GET['entity_type'])) {
        $where[] = "a.entity_type = ?";
        $params[] = $_GET['entity_type'];
    }
    if (!empty($_GET['date_from'])) {
        $where[] = "a.created_at >= ?";
        $params[] = $_GET['date_from'];
    }
    if (!empty($_GET['date_to'])) {
        $where[] = "a.created_at <= ?";
        $params[] = $_GET['date_to'] . 'T23:59:59';
    }
    if (!empty($_GET['q'])) {
        $where[] = "(a.action LIKE ? OR u.full_name LIKE ? OR a.metadata LIKE ?)";
        $like = '%' . $_GET['q'] . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $orderDir = (isset($_GET['order']) && $_GET['order'] === 'oldest') ? 'ASC' : 'DESC';

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT a.id, a.user_id, a.action, a.entity_type, a.entity_id, a.metadata, a.ip_address, a.created_at,
               u.full_name AS user_name
        FROM audit_logs a
        LEFT JOIN users u ON u.id = a.user_id
        $whereSql
        ORDER BY a.created_at $orderDir
        LIMIT $pageSize OFFSET $offset
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    json_response($rows, ['total' => $total, 'page' => $page, 'page_size' => $pageSize]);
}

if ($method === 'GET' && $endpoint === 'admin/settings') {
    require_admin();
    $rows = $pdo->query("SELECT key, value FROM settings")->fetchAll();
    $settings = [
        'division_name' => 'SDO Muntinlupa',
        'max_upload_mb' => 10,
        'require_mov_on_submit' => true
    ];
    foreach ($rows as $r) {
        if ($r['key'] === 'max_upload_mb') {
            $settings['max_upload_mb'] = (int)trim($r['value'], "'\"");
        } elseif ($r['key'] === 'require_mov_on_submit') {
            $settings['require_mov_on_submit'] = trim($r['value']) === 'true' || trim($r['value']) === '1';
        } else {
            $settings[$r['key']] = $r['value'];
        }
    }
    json_response($settings);
}

if ($method === 'PUT' && $endpoint === 'admin/settings') {
    require_admin();
    $body = get_json_body();
    $now = date('c');
    foreach ($body as $k => $v) {
        $valStr = is_bool($v) ? ($v ? 'true' : 'false') : (string)$v;
        $upd = $pdo->prepare("INSERT OR REPLACE INTO settings (key, value, updated_at) VALUES (?, ?, ?)");
        $upd->execute([$k, $valStr, $now]);
    }
    record_audit_log('settings.updated', 'settings', null, $body);
    json_response($body);
}

// Admin Activities CRUD
if ($method === 'GET' && $endpoint === 'admin/activities') {
    require_admin();
    $acts = $pdo->query("SELECT * FROM activities ORDER BY sort_order")->fetchAll();
    $qStmt = $pdo->query("SELECT id, activity_id, label, sort_order FROM activity_quantity_fields WHERE is_active = 1 ORDER BY sort_order");
    $qFields = [];
    while ($q = $qStmt->fetch()) {
        $qFields[$q['activity_id']][] = [
            'id' => $q['id'],
            'label' => $q['label'],
            'sort_order' => (int)$q['sort_order'],
        ];
    }
    foreach ($acts as &$act) {
        $act['sort_order'] = (int)$act['sort_order'];
        $act['is_active'] = (bool)$act['is_active'];
        $act['quantity_fields'] = $qFields[$act['id']] ?? [];
    }
    unset($act);
    json_response($acts);
}

if ($method === 'POST' && $endpoint === 'admin/activities') {
    require_admin();
    $body = get_json_body();
    $krCatId = $body['kr_category_id'] ?? '';
    $desc = trim($body['description'] ?? '');
    $outTpl = trim($body['output_template'] ?? '');
    $movGuid = trim($body['mov_guidance'] ?? '');
    $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;

    $catChk = $pdo->prepare("SELECT 1 FROM kr_categories WHERE id = ?");
    $catChk->execute([$krCatId]);
    if (!$catChk->fetch()) {
        error_response(422, 'validation_failed', 'Select a valid KR category.', ['kr_category_id' => 'Select a valid KR category.']);
    }
    $maxStmt = $pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) FROM activities WHERE kr_category_id = ?");
    $maxStmt->execute([$krCatId]);
    $maxSort = (int)$maxStmt->fetchColumn();
    $actId = generate_uuid();
    $now = date('c');

    $ins = $pdo->prepare("
        INSERT INTO activities (id, kr_category_id, description, output_template, mov_guidance, sort_order, is_active, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $ins->execute([$actId, $krCatId, $desc, $outTpl, $movGuid, $maxSort + 1, $isActive, $now, $now]);

    $savedFields = [];
    if (!empty($body['quantity_fields']) && is_array($body['quantity_fields'])) {
        $insQ = $pdo->prepare("INSERT INTO activity_quantity_fields (id, activity_id, label, sort_order, is_active) VALUES (?, ?, ?, ?, 1)");
        foreach ($body['quantity_fields'] as $qIdx => $qItem) {
            $label = is_array($qItem) ? ($qItem['label'] ?? '') : (string)$qItem;
            if ($label) {
                $qId = generate_uuid();
                $insQ->execute([$qId, $actId, $label, $qIdx + 1]);
                $savedFields[] = ['id' => $qId, 'label' => $label, 'sort_order' => $qIdx + 1];
            }
        }
    }

    record_audit_log('activity.created', 'activities', $actId, ['description' => $desc]);

    json_response([
        'id' => $actId,
        'kr_category_id' => $krCatId,
        'description' => $desc,
        'output_template' => $outTpl,
        'mov_guidance' => $movGuid,
        'sort_order' => $maxSort + 1,
        'is_active' => (bool)$isActive,
        'quantity_fields' => $savedFields
    ], null, 201);
}

if ($method === 'PUT' && preg_match('#^admin/activities/([0-9a-f-]{36})$#', $endpoint, $m)) {
    require_admin();
    $actId = $m[1];
    $body = get_json_body();
    $krCatId = $body['kr_category_id'] ?? '';
    $desc = trim($body['description'] ?? '');
    $outTpl = trim($body['output_template'] ?? '');
    $movGuid = trim($body['mov_guidance'] ?? '');
    $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;
    $now = date('c');

    $upd = $pdo->prepare("
        UPDATE activities SET
            kr_category_id = ?, description = ?, output_template = ?, mov_guidance = ?, is_active = ?, updated_at = ?
        WHERE id = ?
    ");
    $upd->execute([$krCatId, $desc, $outTpl, $movGuid, $isActive, $now, $actId]);

    // Sync quantity fields
    if (isset($body['quantity_fields']) && is_array($body['quantity_fields'])) {
        $delQ = $pdo->prepare("DELETE FROM activity_quantity_fields WHERE activity_id = ?");
        $delQ->execute([$actId]);
        $insQ = $pdo->prepare("INSERT INTO activity_quantity_fields (id, activity_id, label, sort_order, is_active) VALUES (?, ?, ?, ?, 1)");
        $savedFields = [];
        foreach ($body['quantity_fields'] as $qIdx => $qItem) {
            $label = is_array($qItem) ? ($qItem['label'] ?? '') : (string)$qItem;
            if ($label) {
                $qId = (is_array($qItem) && !empty($qItem['id'])) ? $qItem['id'] : generate_uuid();
                $insQ->execute([$qId, $actId, $label, $qIdx + 1]);
                $savedFields[] = ['id' => $qId, 'label' => $label, 'sort_order' => $qIdx + 1];
            }
        }
    }

    record_audit_log('activity.updated', 'activities', $actId, ['description' => $desc]);

    $curAct = $pdo->prepare("SELECT * FROM activities WHERE id = ?");
    $curAct->execute([$actId]);
    $actRow = $curAct->fetch();
    $actRow['sort_order'] = (int)$actRow['sort_order'];
    $actRow['is_active'] = (bool)$actRow['is_active'];
    $actRow['quantity_fields'] = $savedFields ?? [];
    json_response($actRow);
}

if ($method === 'PUT' && $endpoint === 'admin/activities-order') {
    require_admin();
    $body = get_json_body();
    if (!empty($body['ids']) && is_array($body['ids'])) {
        $upd = $pdo->prepare("UPDATE activities SET sort_order = ? WHERE id = ?");
        foreach ($body['ids'] as $idx => $id) {
            $upd->execute([$idx + 1, $id]);
        }
    }
    json_response(['ordered' => true]);
}

// Generic Admin Reference Tables: positions, schools, kr-categories, reporting-periods
$tableMap = [
    'positions' => 'positions',
    'schools' => 'schools',
    'kr-categories' => 'kr_categories',
    'reporting-periods' => 'reporting_periods'
];

if ($method === 'GET' && preg_match('#^admin/([a-z0-9_-]+)$#', $endpoint, $m)) {
    require_admin();
    $res = $m[1];
    if (isset($tableMap[$res])) {
        $table = $tableMap[$res];
        $order = ($table === 'kr_categories') ? 'sort_order' : (($table === 'reporting_periods') ? 'start_date DESC' : 'name COLLATE NOCASE');
        $rows = $pdo->query("SELECT * FROM $table ORDER BY $order")->fetchAll();
        foreach ($rows as &$r) {
            if (isset($r['is_active'])) $r['is_active'] = (bool)$r['is_active'];
            if (isset($r['is_reportable'])) $r['is_reportable'] = (bool)$r['is_reportable'];
            if (isset($r['sort_order'])) $r['sort_order'] = (int)$r['sort_order'];
        }
        unset($r);
        json_response($rows);
    }
}

if ($method === 'POST' && preg_match('#^admin/([a-z0-9_-]+)$#', $endpoint, $m)) {
    require_admin();
    $res = $m[1];
    if (isset($tableMap[$res])) {
        $table = $tableMap[$res];
        $body = get_json_body();
        $id = generate_uuid();
        $now = date('c');

        if ($table === 'positions') {
            $name = trim($body['name'] ?? '');
            $isReportable = isset($body['is_reportable']) ? (int)(bool)$body['is_reportable'] : 0;
            $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;
            $ins = $pdo->prepare("INSERT INTO positions (id, name, is_reportable, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)");
            $ins->execute([$id, $name, $isReportable, $isActive, $now, $now]);
        } elseif ($table === 'schools') {
            $name = trim($body['name'] ?? '');
            $code = !empty($body['school_code']) ? trim($body['school_code']) : null;
            $category = $body['category'] ?? 'school';
            $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;
            $ins = $pdo->prepare("INSERT INTO schools (id, name, school_code, category, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $ins->execute([$id, $name, $code, $category, $isActive, $now, $now]);
        } elseif ($table === 'kr_categories') {
            $code = trim($body['code'] ?? '');
            $title = trim($body['title'] ?? '');
            $maxSort = (int)$pdo->query("SELECT COALESCE(MAX(sort_order), 0) FROM kr_categories")->fetchColumn();
            $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;
            $ins = $pdo->prepare("INSERT INTO kr_categories (id, code, title, sort_order, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $ins->execute([$id, $code, $title, $maxSort + 1, $isActive, $now, $now]);
        } elseif ($table === 'reporting_periods') {
            $label = trim($body['label'] ?? '');
            $startDate = trim($body['start_date'] ?? '');
            $endDate = trim($body['end_date'] ?? '');
            $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;
            $ins = $pdo->prepare("INSERT INTO reporting_periods (id, label, start_date, end_date, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $ins->execute([$id, $label, $startDate, $endDate, $isActive, $now, $now]);
        }

        record_audit_log("$res.created", $table, $id, $body);

        $rowStmt = $pdo->prepare("SELECT * FROM $table WHERE id = ?");
        $rowStmt->execute([$id]);
        $row = $rowStmt->fetch();
        if (isset($row['is_active'])) $row['is_active'] = (bool)$row['is_active'];
        if (isset($row['is_reportable'])) $row['is_reportable'] = (bool)$row['is_reportable'];
        if (isset($row['sort_order'])) $row['sort_order'] = (int)$row['sort_order'];
        json_response($row, null, 201);
    }
}

if ($method === 'PUT' && preg_match('#^admin/([a-z0-9_-]+)/([0-9a-f-]{36})$#', $endpoint, $m)) {
    require_admin();
    $res = $m[1];
    $recId = $m[2];
    if (isset($tableMap[$res])) {
        $table = $tableMap[$res];
        $body = get_json_body();
        $now = date('c');

        if ($table === 'positions') {
            $name = trim($body['name'] ?? '');
            $isReportable = isset($body['is_reportable']) ? (int)(bool)$body['is_reportable'] : 0;
            $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;
            $upd = $pdo->prepare("UPDATE positions SET name = ?, is_reportable = ?, is_active = ?, updated_at = ? WHERE id = ?");
            $upd->execute([$name, $isReportable, $isActive, $now, $recId]);
        } elseif ($table === 'schools') {
            $name = trim($body['name'] ?? '');
            $code = !empty($body['school_code']) ? trim($body['school_code']) : null;
            $category = $body['category'] ?? 'school';
            $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;
            $upd = $pdo->prepare("UPDATE schools SET name = ?, school_code = ?, category = ?, is_active = ?, updated_at = ? WHERE id = ?");
            $upd->execute([$name, $code, $category, $isActive, $now, $recId]);
        } elseif ($table === 'kr_categories') {
            $code = trim($body['code'] ?? '');
            $title = trim($body['title'] ?? '');
            $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;
            $upd = $pdo->prepare("UPDATE kr_categories SET code = ?, title = ?, is_active = ?, updated_at = ? WHERE id = ?");
            $upd->execute([$code, $title, $isActive, $now, $recId]);
        } elseif ($table === 'reporting_periods') {
            $label = trim($body['label'] ?? '');
            $startDate = trim($body['start_date'] ?? '');
            $endDate = trim($body['end_date'] ?? '');
            $isActive = isset($body['is_active']) ? (int)(bool)$body['is_active'] : 1;
            $upd = $pdo->prepare("UPDATE reporting_periods SET label = ?, start_date = ?, end_date = ?, is_active = ?, updated_at = ? WHERE id = ?");
            $upd->execute([$label, $startDate, $endDate, $isActive, $now, $recId]);
        }

        record_audit_log("$res.updated", $table, $recId, $body);

        $rowStmt = $pdo->prepare("SELECT * FROM $table WHERE id = ?");
        $rowStmt->execute([$recId]);
        $row = $rowStmt->fetch();
        if (isset($row['is_active'])) $row['is_active'] = (bool)$row['is_active'];
        if (isset($row['is_reportable'])) $row['is_reportable'] = (bool)$row['is_reportable'];
        if (isset($row['sort_order'])) $row['sort_order'] = (int)$row['sort_order'];
        json_response($row);
    }
}

if ($method === 'PUT' && preg_match('#^admin/([a-z0-9_-]+)-order$#', $endpoint, $m)) {
    require_admin();
    $res = $m[1];
    if (isset($tableMap[$res])) {
        $table = $tableMap[$res];
        $body = get_json_body();
        if (!empty($body['ids']) && is_array($body['ids'])) {
            $upd = $pdo->prepare("UPDATE $table SET sort_order = ? WHERE id = ?");
            foreach ($body['ids'] as $idx => $id) {
                $upd->execute([$idx + 1, $id]);
            }
        }
        json_response(['ordered' => true]);
    }
}

// =====================================================================
// FALLBACK
// =====================================================================
// =====================================================================
// REPORT MOV BUNDLE (.zip of all attached files)
// =====================================================================

if ($method === 'GET' && preg_match('#^reports/([0-9a-f-]{36})/mov-zip$#', $endpoint, $m)) {
    $user = require_auth();
    $reportId = $m[1];
    $rep = load_report_basic($reportId);
    require_report_view($rep, $user);

    if (!class_exists('ZipArchive')) {
        error_response(501, 'not_supported', 'ZIP support (PHP zip extension) is not enabled on this server.');
    }

    $st = $pdo->prepare("
        SELECT f.original_name, f.storage_key, rw.sort_order, rw.activity_date,
               COALESCE(c.code, 'Uncategorized') AS cat_code, c.sort_order AS cat_sort
        FROM mov_files f
        JOIN report_rows rw ON rw.id = f.row_id
        LEFT JOIN kr_categories c ON c.id = rw.kr_category_id
        WHERE rw.report_id = ?
        ORDER BY c.sort_order, rw.sort_order, f.created_at
    ");
    $st->execute([$reportId]);
    $files = $st->fetchAll();
    if (!$files) {
        error_response(404, 'not_found', 'This report has no MOV files to download.');
    }

    $clean = function ($x) {
        $x = preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/', '_', (string)$x);
        return trim($x, " ._") !== '' ? trim($x, " ._") : 'file';
    };

    @set_time_limit(120);
    $tmp = tempnam(sys_get_temp_dir(), 'mirzip');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
        @unlink($tmp);
        error_response(500, 'server_error', 'Could not create the ZIP file.');
    }
    $used = [];
    $added = 0;
    foreach ($files as $f) {
        $path = __DIR__ . '/../data/files/' . $f['storage_key'];
        if (!is_file($path)) continue;
        $entry = $clean($f['cat_code']) . '/Row ' . ((int)$f['sort_order'] + 1) . '/' . $clean($f['original_name']);
        $base = $entry; $n = 1;
        while (isset($used[strtolower($entry)])) {
            $dot = strrpos($base, '.');
            $entry = $dot === false ? $base . ' (' . (++$n) . ')' : substr($base, 0, $dot) . ' (' . (++$n) . ')' . substr($base, $dot);
        }
        $used[strtolower($entry)] = true;
        $zip->addFile($path, $entry);
        $added++;
    }
    $zip->close();
    if ($added === 0) {
        @unlink($tmp);
        error_response(404, 'not_found', 'The stored MOV files could not be found on the server.');
    }

    $owner = $pdo->prepare("SELECT u.full_name, r.period_start, r.period_end FROM reports r JOIN users u ON u.id = r.owner_id WHERE r.id = ?");
    $owner->execute([$reportId]);
    $o = $owner->fetch();
    $zipName = preg_replace('/[^A-Za-z0-9._-]+/', '_', 'MOV_' . ($o['full_name'] ?? 'report') . '_' . ($o['period_start'] ?? '') . '_to_' . ($o['period_end'] ?? '')) . '.zip';

    record_audit_log('report.mov_exported', 'reports', $reportId, ['files' => $added]);

    header_remove('Content-Type');
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $zipName . '"');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: private, no-store');
    readfile($tmp);
    @unlink($tmp);
    exit;
}

// =====================================================================
// REPORT PDF / PRINT (CID Form 1)
// =====================================================================

if ($method === 'GET' && preg_match('#^reports/([0-9a-f-]{36})/pdf$#', $endpoint, $m)) {
    $user = require_auth();
    $reportId = $m[1];

    $stmt = $pdo->prepare("
        SELECT r.id, r.owner_id, r.division_office, r.period_start, r.period_end, r.status, r.version,
               u.full_name AS owner_name, COALESCE(p.name, u.position_title) AS position_name
        FROM reports r
        JOIN users u ON u.id = r.owner_id
        LEFT JOIN positions p ON p.id = r.position_id
        WHERE r.id = ?
    ");
    $stmt->execute([$reportId]);
    $rep = $stmt->fetch();
    if (!$rep) {
        error_response(404, 'not_found', 'Report not found.');
    }

    // Access control: owner and admin (CID Chief) can view everything.
    // Reviewer and approver can view anything that is not a draft.
    $st = $rep['status'];
    $allowed = ((string)$rep['owner_id'] === (string)$user['id'])
    || is_admin_role($user['role'])
    || (in_array($user['role'], ['reviewer', 'approver'], true) && $st !== 'draft');
    if (!$allowed) {
        error_response(403, 'forbidden', 'You do not have permission to view this report.');
    }

    $esc = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $fmtLong = function ($d) { return $d ? date('F j, Y', strtotime($d)) : ''; };

    // Categories + rows
    $cats = $pdo->query("SELECT id, code, title FROM kr_categories ORDER BY sort_order, created_at")->fetchAll();

    $rowStmt = $pdo->prepare("
        SELECT rw.id, rw.kr_category_id, rw.activity_date, rw.activity_end_date, rw.output_text, rw.sort_order,
               COALESCE(a.description, rw.activity_text) AS activity_text
        FROM report_rows rw
        LEFT JOIN activities a ON a.id = rw.activity_id
        WHERE rw.report_id = ?
        ORDER BY rw.sort_order
    ");
    $rowStmt->execute([$reportId]);
    $allRows = $rowStmt->fetchAll();

    $venueStmt = $pdo->prepare("SELECT s.name FROM report_row_venues rv JOIN schools s ON s.id = rv.school_id WHERE rv.row_id = ? ORDER BY rv.sort_order");
    $fileStmt = $pdo->prepare("SELECT original_name FROM mov_files WHERE row_id = ?");

    $rowsByCat = [];
    foreach ($allRows as $row) {
        $venueStmt->execute([$row['id']]);
        $row['venues'] = array_column($venueStmt->fetchAll(), 'name');
        $fileStmt->execute([$row['id']]);
        $row['files'] = array_column($fileStmt->fetchAll(), 'original_name');
        $rowsByCat[$row['kr_category_id']][] = $row;
    }

    // Signatures (with embedded image)
    $sigStmt = $pdo->prepare("SELECT role, signer_id, signer_name, signer_position, signed_at FROM report_signatures WHERE report_id = ? AND report_version = ?");
    $sigStmt->execute([$reportId, (int)$rep['version']]);
    $sigs = [];
    foreach ($sigStmt->fetchAll() as $s) {
        $img = '';
        $k = $pdo->prepare("SELECT storage_key FROM user_signatures WHERE user_id = ?");
        $k->execute([$s['signer_id']]);
        $key = $k->fetchColumn();
        if ($key) {
            $p = __DIR__ . '/../data/files/' . $key;
            if (is_file($p)) {
                $img = 'data:image/png;base64,' . base64_encode(file_get_contents($p));
            }
        }
        $s['img'] = $img;
        $sigs[$s['role']] = $s;
    }
    // Preview the report owner's uploaded profile e-signature in Prepared by even before submission.
    if (empty($sigs['prepared'])) {
        $k = $pdo->prepare("SELECT storage_key FROM user_signatures WHERE user_id = ?");
        $k->execute([$rep['owner_id']]);
        $key = $k->fetchColumn();
        $img = '';
        if ($key) {
            $p = __DIR__ . '/../data/files/' . $key;
            if (is_file($p)) $img = 'data:image/png;base64,' . base64_encode(file_get_contents($p));
        }
        if ($img !== '') {
            $sigs['prepared'] = [
                'signer_name' => $rep['owner_name'],
                'signer_position' => $rep['position_name'],
                'signed_at' => null,
                'img' => $img,
                'preview_only' => true,
            ];
        }
    }
    $sigDefs = [
        'prepared' => ['Prepared by:', 'Position'],
        'approved' => ['Approved:', 'Chief Education Supervisor - CID'],
        'noted'    => ['Noted by:', 'Schools Division Superintendent (SDS)'],
    ];

    // Build HTML
    $period = $fmtLong($rep['period_start']) . ' - ' . $fmtLong($rep['period_end']);
    $autoPrint = isset($_GET['download']) && $_GET['download'] === '1';
    $dompdfAuto = __DIR__ . '/../lib/dompdf/autoload.inc.php';
    $canPdf = is_file($dompdfAuto);
    $forPdf = $autoPrint && $canPdf;

    // Link builder that works for both /api/v1/... and ?endpoint=... routing.
    $selfUrl = function ($ep, $extra = '') {
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (isset($_GET['endpoint'])) {
            return $path . '?endpoint=' . rawurlencode($ep) . ($extra !== '' ? '&' . $extra : '');
        }
        $base = preg_replace('#/api/v1/.*$#', '/api/v1/', $path);
        return $base . $ep . ($extra !== '' ? '?' . $extra : '');
    };
    $movCountStmt = $pdo->prepare("SELECT COUNT(*) FROM mov_files f JOIN report_rows rr ON rr.id = f.row_id WHERE rr.report_id = ?");
    $movCountStmt->execute([$reportId]);
    $movCount = (int)$movCountStmt->fetchColumn();
    
    $logoFile = __DIR__ . '/../data/logo.png';
    $logoHtml = is_file($logoFile)
        ? '<img src="data:image/png;base64,' . base64_encode(file_get_contents($logoFile)) . '" alt="" style="height:74px">'
        : '';

    $h  = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">';
    $h .= '<title>Monthly Individual Accomplishment Report</title>';
        $h .= '<style>
        @page { size: A4 landscape; margin: 11mm 10mm 13mm; }
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: 10.5px; color: #172033; margin: 0; padding: 12px; line-height: 1.35; background:#fff; }
        .toolbar { margin:0 0 14px; padding:10px 12px; border:1px solid #ded6ee; border-radius:10px; background:#faf8ff; }
        .toolbar button,.toolbar a.btn { display:inline-block; padding:8px 14px; font-size:12px; cursor:pointer; border:1px solid #6f54b8; border-radius:7px; background:#fff; color:#5c3fa3; text-decoration:none; font-weight:700; margin-right:6px; }
        .toolbar a.btn:first-child { background:#6f54b8; color:#fff; }
        table.lh { width:100%; border-collapse:collapse; border-bottom:3px solid #5f43aa; }
        table.lh td { vertical-align:middle; padding:7px 10px 9px; }
        td.lh-logo { width:100px; text-align:center; } td.lh-text{text-align:center} td.lh-space{width:100px}
        .gov { font-family:Georgia,serif; font-size:10px; margin:0; color:#31374a; }
        .dep { font-family:Georgia,serif; font-size:16px; font-weight:bold; margin:0; }
        .sdo { font-size:13px; font-weight:bold; margin:2px 0 0; color:#4f3598; letter-spacing:.25px; }
        .addr { font-size:9.5px; margin:1px 0 0; color:#596174; }
        .gold-rule { height:3px; background:#d9ad32; margin-top:2px; }
        h1 { text-align:center; font-size:16px; letter-spacing:1.2px; margin:12px 0 9px; }
        .report-subtitle { text-align:center; color:#6a6179; font-size:9.5px; margin:-5px 0 9px; }
        .meta { margin:0 0 10px; width:100%; border-collapse:collapse; border:1px solid #c8bfd8; }
        .meta td { padding:5px 8px; font-size:10.5px; border:1px solid #d8d0e6; }
        .meta .lbl { font-weight:bold; width:116px; color:#4f3598; background:#f2eefb; }
        .status-pill { display:inline-block; padding:2px 8px; border-radius:12px; background:#f2eefb; color:#4f3598; font-weight:bold; text-transform:uppercase; }
        h2 { font-size:11.5px; margin:12px 0 4px; padding:6px 9px; background:#ede7fb; color:#261b43; border-left:5px solid #5f43aa; border-bottom:1px solid #d5cbea; page-break-after:avoid; }
        table.rep { width:100%; border-collapse:collapse; table-layout:fixed; margin-bottom:4px; }
        table.rep thead { display:table-header-group; }
        table.rep th,table.rep td { border:1px solid #7d7788; padding:6px 7px; vertical-align:top; word-wrap:break-word; }
        table.rep th { background:#ddd4f2; color:#24183f; font-size:9.2px; text-transform:uppercase; text-align:center; }
        table.rep td { font-size:10px; background:#fff; }
        table.rep tbody tr:nth-child(even) td { background:#fbfaff; }
        table.rep tr { page-break-inside:avoid; }
        ul { margin:2px 0 0; padding-left:15px; } li{margin:1px 0}
        .sigs { display:table; width:100%; margin-top:22px; page-break-inside:avoid; border-top:2px solid #ede7fb; padding-top:12px; }
        .sig { display:table-cell; width:33.33%; text-align:center; padding:0 20px; vertical-align:top; }
        .sig .head { text-align:left; font-weight:bold; color:#4f3598; }
        .sig .area { height:54px; } .sig .area img{max-height:52px;max-width:190px}
        .sig .name { border-top:1px solid #273044; font-weight:bold; padding-top:4px; text-transform:uppercase; font-size:10.5px; }
        .sig .cap { font-size:8.5px; color:#6b7280; } .sig .pos{font-weight:bold;font-size:9.5px}.sig .stamp{font-size:8px;color:#6b7280}
        .doc-footer { margin-top:16px; padding-top:6px; border-top:1px solid #d8d0e6; color:#6b7280; font-size:8.5px; text-align:center; }
        @media print { .toolbar{display:none!important} body{padding:0} h2,table.rep th,.meta .lbl,.status-pill{-webkit-print-color-adjust:exact;print-color-adjust:exact} }
    </style></head><body>';

    if (!$forPdf) {
        $h .= '<div class="toolbar">';
        if ($canPdf) {
            $h .= '<a class="btn" href="' . $esc($selfUrl("reports/$reportId/pdf", 'download=1')) . '">Download PDF</a>';
        }
        $h .= '<button onclick="window.print()">Print</button>';
        if ($movCount > 0) {
            $h .= '<a class="btn" href="' . $esc($selfUrl("reports/$reportId/mov-zip")) . '">Download MOV files (.zip) &mdash; ' . $movCount . '</a>';
        }
        $h .= '</div>';
    }
    $h .= '<table class="lh"><tr>';
    $h .= '<td class="lh-logo">' . $logoHtml . '</td>';
    $h .= '<td class="lh-text">';
    $h .= '<p class="gov">Republic of the Philippines</p>';
    $h .= '<p class="dep">Department of Education</p>';
    $h .= '<p class="gov">National Capital Region</p>';
    $h .= '<p class="sdo">SCHOOLS DIVISION OFFICE OF MUNTINLUPA</p>';
    $h .= '<p class="addr">Curriculum Implementation Division</p>';
    $h .= '</td><td class="lh-space"></td></tr></table>';
    $h .= '<div class="gold-rule"></div>';
    $h .= '<h1>MONTHLY INDIVIDUAL ACCOMPLISHMENT REPORT</h1>';
    $h .= '<div class="report-subtitle">Curriculum Implementation Division - Official Report Copy</div>';
    $h .= '<table class="meta">';
    $h .= '<tr><td class="lbl">Name:</td><td>' . $esc($rep['owner_name']) . '</td><td class="lbl">Position:</td><td>' . $esc($rep['position_name']) . '</td></tr>';
    $h .= '<tr><td class="lbl">Division/Office:</td><td>' . $esc($rep['division_office']) . '</td><td class="lbl">Reporting Period:</td><td>' . $esc($period) . '</td></tr>';
    $h .= '<tr><td class="lbl">Report Status:</td><td><span class="status-pill">' . $esc($rep['status']) . '</span></td><td class="lbl">Report Reference:</td><td>' . $esc(strtoupper(substr($rep['id'], 0, 8))) . '</td></tr>';
    $h .= '</table>';

    foreach ($cats as $cat) {
        if (empty($rowsByCat[$cat['id']])) continue;
        $h .= '<h2>' . $esc($cat['code']) . ' - ' . $esc($cat['title']) . '</h2>';
        $h .= '<table class="rep"><thead><tr>';
        $h .= '<th style="width:30%">Action Taken / Activity Conducted</th>';
        $h .= '<th style="width:22%">Date / Venue</th>';
        $h .= '<th style="width:28%">Output / Immediate Outcome</th>';
        $h .= '<th style="width:20%">Means of Verification (MOV)</th>';
        $h .= '</tr></thead><tbody>';
        foreach ($rowsByCat[$cat['id']] as $row) {
            $h .= '<tr>';
            $h .= '<td>' . $esc($row['activity_text']) . '</td>';
            $dateText = $fmtLong($row['activity_date']);
            if (!empty($row['activity_end_date']) && $row['activity_end_date'] !== $row['activity_date']) {
                $dateText .= ' - ' . $fmtLong($row['activity_end_date']);
            }
            $h .= '<td><strong>' . $esc($dateText) . '</strong>';
            if ($row['venues']) {
                $h .= '<ul>';
                foreach ($row['venues'] as $v) $h .= '<li>' . $esc($v) . '</li>';
                $h .= '</ul>';
            }
            $h .= '</td>';
            $h .= '<td>' . nl2br($esc($row['output_text'])) . '</td>';
            $h .= '<td>';
            if ($row['files']) {
                $h .= '<ul>';
                foreach ($row['files'] as $f) $h .= '<li>' . $esc($f) . '</li>';
                $h .= '</ul>';
            } else {
                $h .= '&mdash;';
            }
            $h .= '</td></tr>';
        }
        $h .= '</tbody></table>';
    }

    if (!$allRows) {
        $h .= '<p style="margin-top:20px">No accomplishments were recorded for this report.</p>';
    }

    $h .= '<div class="sigs">';
    foreach ($sigDefs as $role => $def) {
        $s = $sigs[$role] ?? null;
        $name = $s ? $s['signer_name'] : '';
        if (!$s && $role === 'prepared') $name = $rep['owner_name'];
        $pos = ($s && $s['signer_position']) ? $s['signer_position'] : (($role === 'prepared' && $rep['position_name']) ? $rep['position_name'] : $def[1]);
        $h .= '<div class="sig"><div class="head">' . $esc($def[0]) . '</div>';
        $h .= '<div class="area">' . (($s && $s['img']) ? '<img src="' . $s['img'] . '" alt="">' : '') . '</div>';
        $h .= '<div class="name">' . ($name !== '' ? $esc($name) : '&nbsp;') . '</div>';
        $h .= '<div class="cap">Name &amp; Signature</div>';
        $h .= '<div class="pos">' . $esc($pos) . '</div>';
        $stamp = ($s && !empty($s['signed_at'])) ? 'Electronically signed ' . $esc(date('M j, Y g:i A', strtotime($s['signed_at']))) : 'Pending';
        $h .= '<div class="stamp">' . $stamp . '</div></div>';
    }
    $h .= '</div>';

    $h .= '<div class="doc-footer">SDO Muntinlupa | Monthly Individual Accomplishment Report | Generated ' . $esc(date('F j, Y g:i A')) . '</div>';
    if ($autoPrint && !$canPdf) {
    $pdfName = preg_replace('/[^A-Za-z0-9._-]+/', '_', 'MIR_' . $rep['owner_name'] . '_' . $rep['period_start'] . '_to_' . $rep['period_end']) . '.pdf';
    $h .= '<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>';
    $h .= '<script>
    window.addEventListener("load", function () {
        var tb = document.querySelector(".toolbar");
        if (tb) tb.style.display = "none";
        function fallback() { if (tb) tb.style.display = ""; window.print(); }
        if (typeof html2pdf === "undefined") { fallback(); return; }
        html2pdf().set({
            margin: [8, 8, 8, 8],
            filename: ' . json_encode($pdfName) . ',
            image: { type: "jpeg", quality: 0.98 },
            html2canvas: { scale: 2, useCORS: true },
            jsPDF: { unit: "mm", format: "a4", orientation: "landscape" },
            pagebreak: { mode: ["css", "legacy"], avoid: ["tr", ".sig"] }
        }).from(document.body).save().then(function () {
            try { window.parent.postMessage({ type: "mir-pdf-done" }, "*"); } catch (e) {}
        }).catch(fallback);
        });
        </script>';
    }
    $h .= '</body></html>';

    record_audit_log('report.exported', 'reports', $reportId);

    if ($forPdf) {
        try {
            require_once $dompdfAuto;
            $opts = new \Dompdf\Options();
            $opts->set('isRemoteEnabled', false);
            $opts->set('isHtml5ParserEnabled', true);
            $opts->set('defaultFont', 'Helvetica');
            $dompdf = new \Dompdf\Dompdf($opts);
            $dompdf->loadHtml($h, 'UTF-8');
            $dompdf->setPaper('A4', 'landscape');
            $dompdf->render();
            $pdfBytes = $dompdf->output();
            $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '_', 'MIR_' . $rep['owner_name'] . '_' . $rep['period_start'] . '_to_' . $rep['period_end']) . '.pdf';
            header_remove('Content-Type');
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $safeName . '"');
            header('Content-Length: ' . strlen($pdfBytes));
            header('Cache-Control: private, no-store');
            echo $pdfBytes;
            exit;
        } catch (\Throwable $e) {
            @error_log('[SDO-MIR] PDF render failed: ' . $e->getMessage());
            // fall through to the printable HTML view below
        }
    }

    header_remove('Content-Type');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo $h;
    exit;
}