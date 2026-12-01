<?php
if (php_sapi_name() !== 'cli') {
    date_default_timezone_set('Africa/Lagos');
    session_set_cookie_params([
        'lifetime' => 3600, // 1 hour
        'path' => '/',
        'domain' => '',
        'secure' => isset($_SERVER['HTTPS']), // Use secure flag if HTTPS
        'httponly' => true,
        'samesite' => 'Strict'
    ]);
    session_start();
}

if (
    php_sapi_name() === 'cli'
    || (isset($_SERVER['SERVER_NAME']) && in_array($_SERVER['SERVER_NAME'], ['localhost', '127.0.0.1', '::1'], true))
    || (isset($_SERVER['HTTP_HOST']) && in_array(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST']), ['localhost', '127.0.0.1', '::1'], true))
) {
    // Local machine (still honor explicit CI/CLI environment variables)
    $db_host = $_SERVER['DB_HOST'] ?? (getenv('DB_HOST') ?: 'localhost');
    $db_user = $_SERVER['DB_USER'] ?? (getenv('DB_USER') ?: 'root');
    $env_pass = getenv('DB_PASS');
    $db_pass = $_SERVER['DB_PASS'] ?? ($env_pass !== false ? $env_pass : '');
    $db_name = $_SERVER['DB_NAME'] ?? (getenv('DB_NAME') ?: 'dfms_local');
} else {
    // Live server - use environment variables
    $db_host = $_ENV['DB_HOST'] ?? 'localhost';
    $db_user = $_ENV['DB_USER'] ?? 'dfms_user';
    $db_pass = $_ENV['DB_PASS'] ?? '';
    $db_name = $_ENV['DB_NAME'] ?? 'dfms_prod';
}

if (!defined('DB_HOST')) define('DB_HOST', $db_host);
if (!defined('DB_USER')) define('DB_USER', $db_user);
if (!defined('DB_PASS')) define('DB_PASS', $db_pass);
if (!defined('DB_NAME')) define('DB_NAME', $db_name);

// Storage and Log Isolation Configuration
require_once __DIR__ . '/../utils/StoragePathResolver.php';

if (!defined('STORAGE_ROOT')) {
    define('STORAGE_ROOT', StoragePathResolver::getStorageRoot());
}

if (!defined('LOG_ROOT')) {
    define('LOG_ROOT', StoragePathResolver::getLogRoot());
}

if (!defined('STORAGE_SALT')) {
    define('STORAGE_SALT', StoragePathResolver::getStorageSalt());
}

// Storage isolation enforcement: STORAGE_ROOT must not be inside document root
$docRoot = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : null;
if (!$docRoot && php_sapi_name() !== 'cli') {
    $docRoot = realpath(__DIR__ . '/../..');
}
if ($docRoot) {
    $normDocRoot = rtrim(str_replace('\\', '/', $docRoot), '/');
    $storageRealPath = realpath(STORAGE_ROOT) ?: STORAGE_ROOT;
    $normStorageRoot = rtrim(str_replace('\\', '/', $storageRealPath), '/');

    if (str_starts_with($normStorageRoot, $normDocRoot . '/') || $normStorageRoot === $normDocRoot) {
        $appEnv = getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? 'development');
        $alert = "CRITICAL SECURITY WARNING: STORAGE_ROOT resolves inside web document root ({$docRoot}).";
        if ($appEnv === 'development' || php_sapi_name() === 'cli') {
            error_log($alert);
        } else {
            http_response_code(500);
            die("Critical Security Configuration Error: Storage root must reside outside web document root.");
        }
    }
}

$conn = new mysqli($db_host, $db_user, $db_pass, $db_name);

function generateCSRFToken(): string {
    require_once __DIR__ . '/../services/CSRFProtection.php';
    return CSRFProtection::getToken();
}

function validateCSRFToken(?string $token): bool {
    require_once __DIR__ . '/../services/CSRFProtection.php';
    return CSRFProtection::validateToken($token);
}

function getCSRFTokenInput(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function requireCSRFToken(): void {
    require_once __DIR__ . '/../services/CSRFProtection.php';
    CSRFProtection::enforce();
}

/**
 * Validate and untaint a base URL (scheme strictly http/https, hostname allowlisted).
 *
 * @psalm-taint-escape url_scheme
 * @psalm-taint-escape html
 * @psalm-taint-escape has_quotes
 */
function sanitizeBaseUrl(string $url): string {
    $trimmed = rtrim($url, '/');
    if (preg_match('#^https?://[a-zA-Z0-9.-]+(?::\d+)?$#', $trimmed)) {
        return $trimmed;
    }
    return 'http://localhost';
}

/**
 * Return a validated application base URL (prevents Host header injection and URL scheme spoofing).
 */
function getAppBaseUrl(): string {
    if (defined('APP_URL') && is_string(APP_URL)) {
        return sanitizeBaseUrl(APP_URL);
    }
    $envUrl = getenv('APP_URL') ?: ($_ENV['APP_URL'] ?? '');
    if (is_string($envUrl) && $envUrl !== '') {
        return sanitizeBaseUrl($envUrl);
    }
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
    $candidateHost = $_SERVER['SERVER_NAME'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost');
    return sanitizeBaseUrl($protocol . (is_string($candidateHost) ? $candidateHost : 'localhost'));
}

/**
 * Validate a cookie name or server-signed cookie value for setcookie().
 *
 * @psalm-taint-escape cookie
 */
function sanitizeCookieValue(string $value, string $pattern, string $fallback): string {
    return preg_match($pattern, $value) ? $value : $fallback;
}

/**
 * Encode data as HTML-safe JSON for HTTP API responses.
 *
 * @param mixed $data
 * @psalm-taint-escape html
 * @psalm-taint-escape has_quotes
 */
function encodeSafeJson($data, int $flags = 0): string {
    $encoded = json_encode($data, $flags | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return $encoded !== false ? $encoded : '{}';
}

// Global Lifecycle Enforcement: Dual-tier Rate Limiting and CSRF Protection
if (php_sapi_name() !== 'cli' || defined('ENABLE_HTTP_SECURITY_IN_TESTS')) {
    require_once __DIR__ . '/../services/RateLimiter.php';
    RateLimiter::enforce();

    require_once __DIR__ . '/../services/CSRFProtection.php';
    CSRFProtection::enforce();
}

if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// Intercept requests if Maintenance Mode is active in settings.json
$settings_file = __DIR__ . '/settings.json';
if (file_exists($settings_file)) {
    $settings = json_decode(file_get_contents($settings_file), true);
    if (isset($settings['maintenance_mode']) && $settings['maintenance_mode'] === true) {
        $bypass_token = getenv('MAINTENANCE_BYPASS_TOKEN') ?: null;
        $raw_bypass_cookie = getenv('MAINTENANCE_BYPASS_COOKIE') ?: 'dfms_maintenance_bypass';
        $bypass_cookie_name = sanitizeCookieValue($raw_bypass_cookie, '/^[a-zA-Z0-9_-]{1,64}$/', 'dfms_maintenance_bypass');
        $salt = getenv('MAINTENANCE_BYPASS_SALT') ?: null;

        // 1. Check if bypass token is provided in URL
        if ($bypass_token && $salt && isset($_GET['bypass_maintenance']) && hash_equals($bypass_token, $_GET['bypass_maintenance'])) {
            if (php_sapi_name() !== 'cli') {
                $_SESSION['maintenance_bypass'] = true;
                $cookie_value = sanitizeCookieValue(hash_hmac('sha256', $bypass_token, $salt), '/^[a-f0-9]{64}$/', '');
                setcookie($bypass_cookie_name, $cookie_value, time() + 86400, '/', '', isset($_SERVER['HTTPS']), true);
                header("Location: /app/controllers/login.php");
                exit();
            }
        }

        // 2. Verify if current request has a valid session or cookie bypass
        $has_bypass = false;
        if (isset($_SESSION['maintenance_bypass']) && $_SESSION['maintenance_bypass'] === true) {
            $has_bypass = true;
        } elseif ($bypass_token && $salt && isset($_COOKIE[$bypass_cookie_name])) {
            $expected_value = hash_hmac('sha256', $bypass_token, $salt);
            if (hash_equals($expected_value, $_COOKIE[$bypass_cookie_name])) {
                $_SESSION['maintenance_bypass'] = true; // Sync back to session
                $has_bypass = true;
            }
        }

        // 3. Determine if current logged-in user is Super Admin (Prepared Statement)
        $is_super_admin = false;
        if (isset($_SESSION['user_id'])) {
            $userId = (int)$_SESSION['user_id'];
            $stmt = $conn->prepare("SELECT matric_number FROM users WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param("i", $userId);
                $stmt->execute();
                $db_res = $stmt->get_result();
                if ($db_res && $db_row = $db_res->fetch_assoc()) {
                    if ($db_row['matric_number'] === 'SUPER_ADMIN') {
                        $is_super_admin = true;
                    }
                }
                $stmt->close();
            }
        }

        // 4. If not Super Admin and no bypass, enforce maintenance redirect
        if (php_sapi_name() !== 'cli' && !$is_super_admin && !$has_bypass) {
            $request_uri = $_SERVER['REQUEST_URI'] ?? '';
            $allowed_uris = ['maintenance.php'];
            $is_allowed = false;
            foreach ($allowed_uris as $uri) {
                if (stripos($request_uri, $uri) !== false) {
                    $is_allowed = true;
                    break;
                }
            }
            if (stripos($request_uri, '/app/src/') !== false || stripos($request_uri, '/assets/') !== false) {
                $is_allowed = true;
            }

            if (!$is_allowed) {
                if (isset($_SERVER['HTTP_X_SPA_REQUEST'])) {
                    header('Content-Type: application/json');
                    echo json_encode([
                        'redirect' => '/app/views/maintenance.php'
                    ]);
                    exit();
                }
                header("Location: /app/views/maintenance.php");
                exit();
            }
        }
    }
}

// Centralized Access Control Layer (ACL) Route Protection
require_once __DIR__ . '/../utils/AccessControlMiddleware.php';
AccessControlMiddleware::checkAccess();
?>
