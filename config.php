<?php
// config.php - Application Configuration and Environment Loader

function env($key, $default = null)
{
    static $env = null;
    if ($env === null) {
        $env = [];
        $envFile = __DIR__ . '/.env';
        if (file_exists($envFile)) {
            $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach ($lines as $line) {
                $line = trim($line);
                if (empty($line) || str_starts_with($line, '#'))
                    continue;
                if (strpos($line, '=') !== false) {
                    list($name, $value) = explode('=', $line, 2);
                    $name = trim($name);
                    $value = trim($value, " \t\n\r\0\x0B\"\'");
                    $env[$name] = $value;
                }
            }
        }
    }
    return $env[$key] ?? getenv($key) ?: $default;
}

if (!function_exists('h')) {
    function h($str)
    {
        return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
    }
}

// -------------------------------------------------------------------
// Session & Authentication Helper Functions
// -------------------------------------------------------------------

function init_session()
{
    if (session_status() === PHP_SESSION_NONE) {
        if (!headers_sent()) {
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
            session_set_cookie_params([
                'lifetime' => 86400 * 30, // 30 days
                'path' => '/',
                'domain' => '',
                'secure' => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax'
            ]);
            session_start();
        } else {
            @session_start();
        }
    }
}

function auth_login($user, $role)
{
    init_session();
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        @session_regenerate_id(true); // Prevent session fixation
    }
    $_SESSION['auth'] = [
        'logged_in' => true,
        'user_id' => $user->id ?? 0,
        'name' => $user->name ?? ($role === 'admin' ? 'Administrator' : ''),
        'email' => $user->email ?? '',
        'role' => $role, // 'teacher' | 'school' | 'admin'
        'created_at' => time()
    ];
}

function auth_logout()
{
    init_session();
    $_SESSION = [];
    if (!headers_sent() && ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params["path"],
            $params["domain"],
            $params["secure"],
            $params["httponly"]
        );
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_destroy();
    }
}

/**
 * Check if login attempts have exceeded rate limits (5 attempts per 15 minutes per IP/email).
 */
function check_login_rate_limit($identifier = '')
{
    init_session();
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $key = 'rate_login_' . md5($ip . '_' . strtolower($identifier));
    $now = time();
    $window = 900; // 15 minutes
    $maxAttempts = 5;

    $record = $_SESSION[$key] ?? ['count' => 0, 'first_attempt' => $now];
    if ($now - $record['first_attempt'] > $window) {
        $record = ['count' => 0, 'first_attempt' => $now];
        $_SESSION[$key] = $record;
    }

    if ($record['count'] >= $maxAttempts) {
        $remainingMinutes = ceil(($record['first_attempt'] + $window - $now) / 60);
        return [
            'allowed' => false,
            'retry_after' => max(1, $remainingMinutes)
        ];
    }

    return ['allowed' => true];
}

/**
 * Record a failed login attempt.
 */
function record_failed_login($identifier = '')
{
    init_session();
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $key = 'rate_login_' . md5($ip . '_' . strtolower($identifier));
    $now = time();
    $window = 900;

    $record = $_SESSION[$key] ?? ['count' => 0, 'first_attempt' => $now];
    if ($now - $record['first_attempt'] > $window) {
        $record = ['count' => 0, 'first_attempt' => $now];
    }
    $record['count']++;
    $_SESSION[$key] = $record;
}

/**
 * Clear rate limit on successful authentication.
 */
function clear_login_rate_limit($identifier = '')
{
    init_session();
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $key = 'rate_login_' . md5($ip . '_' . strtolower($identifier));
    unset($_SESSION[$key]);
}

/**
 * Start impersonating a teacher or school user from the admin console.
 */
function admin_start_impersonation($targetRole, $targetId)
{
    init_session();
    $current = auth_user();
    if (empty($current) || ($current['role'] ?? '') !== 'admin') {
        return false;
    }

    $targetId = intval($targetId);
    $targetBean = null;
    if ($targetRole === 'teacher') {
        $targetBean = R::load('teacher', $targetId);
    } elseif ($targetRole === 'school') {
        $targetBean = R::load('school', $targetId);
    }

    if (!$targetBean || !$targetBean->id) {
        return false;
    }

    // Save previous admin identity
    $_SESSION['_admin_impersonator'] = [
        'original_auth' => $_SESSION['auth'],
        'started_at' => time()
    ];

    // Log impersonation event in audit trail
    log_admin_audit('admin_action', 'IMPERSONATION_STARTED', $targetRole, $targetId, $targetBean->name ?? 'User', "Admin {$current['email']} started impersonating {$targetRole} #{$targetId}");

    // Log in as target user
    auth_login($targetBean, $targetRole);
    return true;
}

/**
 * Revert impersonation session back to the administrator.
 */
function admin_stop_impersonation()
{
    init_session();
    if (!empty($_SESSION['_admin_impersonator']['original_auth'])) {
        $adminAuth = $_SESSION['_admin_impersonator']['original_auth'];
        $impersonated = $_SESSION['auth'] ?? [];

        log_admin_audit('admin_action', 'IMPERSONATION_ENDED', $impersonated['role'] ?? 'unknown', $impersonated['user_id'] ?? 0, $impersonated['name'] ?? 'User', "Admin {$adminAuth['email']} ended impersonation session");

        $_SESSION['auth'] = $adminAuth;
        unset($_SESSION['_admin_impersonator']);
        return true;
    }
    return false;
}

/**
 * Check if the current session is being impersonated by an administrator.
 */
function is_being_impersonated()
{
    init_session();
    return !empty($_SESSION['_admin_impersonator']);
}

function auth_user()
{
    init_session();
    return $_SESSION['auth'] ?? null;
}

function is_logged_in()
{
    init_session();
    return !empty($_SESSION['auth']['logged_in']);
}

function has_role($role)
{
    init_session();
    return is_logged_in() && isset($_SESSION['auth']['role']) && $_SESSION['auth']['role'] === $role;
}

function require_auth($role = null)
{
    init_session();
    if (!is_logged_in()) {
        $loginRoute = ($role === 'school') ? '/login/school' : (($role === 'admin') ? '/login/admin' : '/login');
        header("Location: $loginRoute");
        exit();
    }
    if ($role !== null && !has_role($role)) {
        header("Location: /");
        exit();
    }
}

// -------------------------------------------------------------------
// CSRF Protection Helpers
// -------------------------------------------------------------------

function csrf_token()
{
    init_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field()
{
    $token = csrf_token();
    return '<input type="hidden" name="csrf_token" value="' . h($token) . '">';
}

function validate_csrf()
{
    init_session();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['csrf_token'] ?? '';
        if (empty($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
            die("Security Error: Invalid or expired CSRF token.");
        }
    }
}

function verify_csrf($token)
{
    init_session();
    if (empty($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

// -------------------------------------------------------------------
// Kenyan Geographic & Educational Metadata Helpers
// -------------------------------------------------------------------

function kenyan_counties()
{
    return [
        'Baringo',
        'Bomet',
        'Bungoma',
        'Busia',
        'Elgeyo Marakwet',
        'Embu',
        'Garissa',
        'Homa Bay',
        'Isiolo',
        'Kajiado',
        'Kakamega',
        'Kericho',
        'Kiambu',
        'Kilifi',
        'Kirinyaga',
        'Kisii',
        'Kisumu',
        'Kitui',
        'Kwale',
        'Laikipia',
        'Lamu',
        'Machakos',
        'Makueni',
        'Mandera',
        'Marsabit',
        'Meru',
        'Migori',
        'Mombasa',
        'Murang\'a',
        'Nairobi',
        'Nakuru',
        'Nandi',
        'Narok',
        'Nyamira',
        'Nyandarua',
        'Nyeri',
        'Samburu',
        'Siaya',
        'Taita Taveta',
        'Tana River',
        'Tharaka Nithi',
        'Trans Nzoia',
        'Turkana',
        'Uasin Gishu',
        'Vihiga',
        'Wajir',
        'West Pokot'
    ];
}

function kenyan_grade_levels()
{
    return [
        'ECDE / Kindergarten / Pre-Primary',
        'Primary School (CBC Grade 1 - 6)',
        'Junior Secondary (JSS Grade 7 - 9)',
        'Senior Secondary (Form 1 - 4)',
        'International Curriculum (IGCSE / IB / Cambridge)',
        'Special Needs Education (SNE)',
        'Tertiary / College'
    ];
}

function kenyan_school_categories()
{
    return [
        'Private Primary & Kindergarten',
        'Private Secondary School',
        'Junior Secondary School (JSS)',
        'International School (IGCSE / IB / American)',
        'Kindergarten / Early Childhood Center',
        'Special Needs School',
        'Public Primary School',
        'Public Secondary School'
    ];
}

function normalize_kenyan_phone($phone)
{
    $cleaned = preg_replace('/[^0-9]/', '', (string) $phone);
    if (strlen($cleaned) === 10 && (str_starts_with($cleaned, '07') || str_starts_with($cleaned, '01'))) {
        return '254' . substr($cleaned, 1);
    }
    if (strlen($cleaned) === 12 && (str_starts_with($cleaned, '2547') || str_starts_with($cleaned, '2541'))) {
        return $cleaned;
    }
    if (strlen($cleaned) === 9 && (str_starts_with($cleaned, '7') || str_starts_with($cleaned, '1'))) {
        return '254' . $cleaned;
    }
    return null; // Invalid Kenyan mobile format
}

function find_teacher_by_phone($phone, $excludeTeacherId = null)
{
    $normalized = normalize_kenyan_phone($phone);
    if (!$normalized) {
        return null;
    }
    $local = '0' . substr($normalized, 3); // e.g. 0712345678
    $plus = '+' . $normalized;             // e.g. +254712345678
    $short = substr($normalized, 3);       // e.g. 712345678

    $sql = '(mobile IN (?, ?, ?, ?) OR phone_number IN (?, ?, ?, ?))';
    $params = [$normalized, $local, $plus, $short, $normalized, $local, $plus, $short];

    if ($excludeTeacherId) {
        $sql .= ' AND id != ?';
        $params[] = intval($excludeTeacherId);
    }

    return R::findOne('teacher', $sql, $params);
}

function support_whatsapp_number()
{
    $raw = env('SUPPORT_WHATSAPP_NUMBER', '254752987578');
    return normalize_kenyan_phone($raw) ?: preg_replace('/[^0-9]/', '', $raw);
}

function validate_tsc_number($tsc)
{
    $tsc = trim((string) $tsc);
    if (empty($tsc)) {
        return ['valid' => true, 'formatted' => null, 'is_registered' => false];
    }
    // Kenyan TSC numbers are typically 5 to 7 digits (e.g. 123456, 987654) or alphanumeric prefix (e.g. TSC/123456 or 123456)
    $digitsOnly = preg_replace('/[^0-9]/', '', $tsc);
    if (strlen($digitsOnly) >= 4 && strlen($digitsOnly) <= 8) {
        return ['valid' => true, 'formatted' => $digitsOnly, 'is_registered' => true];
    }
    return ['valid' => false, 'formatted' => null, 'is_registered' => false, 'error' => 'TSC Number must be between 4 and 8 digits.'];
}

/**
 * Secure file upload validator & handler
 * - Validates file size
 * - Validates extension against whitelist
 * - Validates true binary MIME type (magic bytes via finfo)
 * - Strips any embedded executable signatures / double extensions
 * - Generates cryptographically safe random filename
 */
function secure_validate_and_upload($fileArray, $targetDirRelative = 'uploads/documents/', $allowedExtensions = ['pdf', 'jpg', 'jpeg', 'png'], $maxBytes = 5242880)
{
    if (!isset($fileArray['error']) || is_array($fileArray['error'])) {
        return ['success' => false, 'error' => 'Invalid file upload parameters.'];
    }

    switch ($fileArray['error']) {
        case UPLOAD_ERR_OK:
            break;
        case UPLOAD_ERR_NO_FILE:
            return ['success' => false, 'error' => 'No file was uploaded.'];
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return ['success' => false, 'error' => 'Uploaded file exceeds maximum allowed server limit.'];
        default:
            return ['success' => false, 'error' => 'Unknown upload error occurred.'];
    }

    // 1. File Size Verification
    if ($fileArray['size'] > $maxBytes || $fileArray['size'] <= 0) {
        $mb = round($maxBytes / (1024 * 1024));
        return ['success' => false, 'error' => "File exceeds the allowed size limit of {$mb}MB."];
    }

    // 2. Strict File Extension Whitelist Check
    $originalName = basename($fileArray['name']);
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExtensions, true)) {
        return ['success' => false, 'error' => 'Invalid file type. Allowed formats: ' . strtoupper(implode(', ', $allowedExtensions))];
    }

    // Prevent double-extension attacks (e.g., shell.php.jpg)
    if (preg_match('/\.(php|phtml|phar|php3|php4|php5|php7|phps|cgi|pl|py|sh|bash|exe|bat|cmd|js|html|htm)\./i', $originalName)) {
        return ['success' => false, 'error' => 'Potentially unsafe file name detected.'];
    }

    // 3. MIME Type & Magic Bytes Verification (File Content Inspection)
    $allowedMimes = [
        'pdf' => ['application/pdf', 'application/x-pdf'],
        'jpg' => ['image/jpeg', 'image/pjpeg'],
        'jpeg' => ['image/jpeg', 'image/pjpeg'],
        'png' => ['image/png', 'image/x-png'],
        'webp' => ['image/webp'],
        'doc' => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream']
    ];

    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $fileArray['tmp_name']);
        finfo_close($finfo);

        $validMimesForExt = $allowedMimes[$ext] ?? [];
        if (!in_array($mimeType, $validMimesForExt, true)) {
            return ['success' => false, 'error' => 'File content does not match its declared format (detected: ' . htmlspecialchars($mimeType) . ').'];
        }
    }

    // 4. For raster image types, ensure they pass image integrity checks
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
        $imgInfo = @getimagesize($fileArray['tmp_name']);
        if ($imgInfo === false) {
            return ['success' => false, 'error' => 'Corrupt or invalid image file.'];
        }
    }

    // 5. Ensure Target Upload Directory Exists
    $uploadDir = __DIR__ . '/' . trim($targetDirRelative, '/') . '/';
    if (!is_dir($uploadDir)) {
        if (!mkdir($uploadDir, 0755, true)) {
            return ['success' => false, 'error' => 'Failed to prepare destination upload directory.'];
        }
    }

    // 6. Generate Cryptographically Secure & Collision-Free Filename
    $randomHex = bin2hex(random_bytes(16));
    $safeFilename = 'doc_' . $randomHex . '.' . $ext;
    $targetPath = $uploadDir . $safeFilename;

    if (!move_uploaded_file($fileArray['tmp_name'], $targetPath)) {
        return ['success' => false, 'error' => 'Failed to save uploaded file on server.'];
    }

    return [
        'success' => true,
        'relative_path' => trim($targetDirRelative, '/') . '/' . $safeFilename,
        'filename' => $safeFilename,
        'mime_type' => $mimeType ?? 'application/octet-stream',
        'size' => $fileArray['size']
    ];
}

/**
 * Send official platform email notification via Resend API or SMTP
 */
function send_system_email($toEmail, $toName, $subject, $htmlBody, $replyToEmail = null, $replyToName = null)
{
    if (empty($toEmail))
        return false;

    $resendApiKey = env('RESEND_API_KEY');
    $fromAddress = env('MAIL_FROM_ADDRESS', 'onboarding@resend.dev');
    $fromName = env('MAIL_FROM_NAME', 'Mwalimu Link');

    // 1. If RESEND_API_KEY is configured, dispatch via Resend REST API (Fastest & Most Reliable)
    if (!empty($resendApiKey)) {
        $payload = [
            'from' => "{$fromName} <{$fromAddress}>",
            'to' => [$toEmail],
            'subject' => $subject,
            'html' => $htmlBody,
            'text' => strip_tags($htmlBody)
        ];

        if ($replyToEmail) {
            $payload['reply_to'] = $replyToEmail;
        }

        $ch = curl_init('https://api.resend.com/emails');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $resendApiKey,
            'Content-Type: application/json'
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode >= 200 && $httpCode < 300) {
            return true;
        }
        error_log("Resend API error (HTTP {$httpCode}): " . $response);
    }

    // 2. Fallback to PHPMailer SMTP if Resend is not set or fails
    require_once __DIR__ . '/class.phpmailer.php';
    require_once __DIR__ . '/class.smtp.php';

    $mail = new PHPMailer();
    try {
        $mail->isSMTP();
        $mail->Host = env('SMTP_HOST', 'smtp.gmail.com');
        $mail->SMTPAuth = true;
        $mail->Username = env('SMTP_USERNAME', 'infomwalimulink@gmail.com');
        $mail->Password = env('SMTP_PASSWORD', '');
        $mail->SMTPSecure = env('SMTP_ENCRYPTION', 'tls');
        $mail->Port = intval(env('SMTP_PORT', 587));

        $mail->setFrom($fromAddress, $fromName);
        $mail->addAddress($toEmail, $toName ?: 'Teacher/School');

        if ($replyToEmail) {
            $mail->addReplyTo($replyToEmail, $replyToName ?: $replyToEmail);
        }

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $htmlBody;
        $mail->AltBody = strip_tags($htmlBody);

        return $mail->send();
    } catch (Exception $e) {
        error_log("Email sending failed: " . $e->getMessage());
        return false;
    }
}

/**
 * Peleza Background Screening Service (Dormant / Deprecated in favor of direct document verification)
 * 
 * class PelezaService {
 *     private $environment;
 *     private $apiKey;
 *     private $clientId;
 *     private $baseUrl;
 * 
 *     public function __construct() {
 *         $this->environment = env('PELEZA_ENV', 'sandbox');
 *         $this->apiKey = env('PELEZA_API_KEY', '');
 *         $this->clientId = env('PELEZA_CLIENT_ID', '');
 *         
 *         $this->baseUrl = ($this->environment === 'production')
 *             ? 'https://api.peleza.com/v1'
 *             : 'https://api-sandbox.peleza.com/v1';
 *     }
 * 
 *     public function isConfigured(): bool {
 *         return !empty($this->apiKey) && !empty($this->clientId);
 *     }
 * 
 *     public function getEnvironment(): string {
 *         return $this->environment;
 *     }
 * 
 *     public function submitVerification($teacher, $sponsor = 'teacher'): array {
 *         if (!$this->isConfigured()) {
 *             return [
 *                 'success' => true,
 *                 'status' => 'pending',
 *                 'reference' => 'PLZ-MOCK-' . strtoupper(substr(md5(uniqid()), 0, 8)),
 *                 'message' => 'Verification request received (Sandbox Simulation).'
 *             ];
 *         }
 *         return ['success' => false, 'error' => 'Peleza API is dormant.'];
 *     }
 * }
 */

/**
 * Dispatch automatic, beautifully-styled email notification to teacher when background verification status updates
 */
function send_verification_status_email($teacher, $status, $notes = '')
{
    if (empty($teacher->email))
        return false;

    $appUrl = env('APP_URL', 'http://localhost:8000');
    $profileUrl = rtrim($appUrl, '/') . '/teacher/profile?id=' . $teacher->id;
    $updateUrl = rtrim($appUrl, '/') . '/teacher/update';
    $teacherName = $teacher->name ?: 'Teacher';

    if ($status === 'verified') {
        $subject = "🎉 Congratulations! Your Teacher Profile is Now Verified on MwalimuLink";
        $htmlBody = "
        <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; max-width: 600px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden;\">
            <div style=\"background: #0f766e; padding: 24px 30px; text-align: center;\">
                <h1 style=\"color: #ffffff; margin: 0; font-size: 1.4rem; font-weight: 700;\">MwalimuLink</h1>
                <p style=\"color: #ccfbf1; margin: 6px 0 0; font-size: 0.85rem;\">Teacher Clearance & Verification</p>
            </div>
            
            <div style=\"padding: 30px;\">
                <div style=\"display: inline-block; background: #dcfce7; color: #166534; font-size: 0.8rem; font-weight: 800; padding: 4px 12px; border-radius: 20px; margin-bottom: 16px; border: 1px solid #86efac;\">
                    ✓ STATUS: VERIFIED TEACHER
                </div>
                
                <h2 style=\"color: #0f172a; font-size: 1.3rem; margin: 0 0 12px;\">Congratulations, " . htmlspecialchars($teacherName) . "!</h2>
                
                <p style=\"color: #334155; font-size: 0.95rem; line-height: 1.6; margin: 0 0 16px;\">
                    We are pleased to inform you that your <strong>Certificate of Good Conduct & Background Credentials</strong> have been officially authenticated.
                </p>

                <div style=\"background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 18px; margin: 20px 0;\">
                    <h4 style=\"margin: 0 0 8px; color: #166534; font-size: 0.95rem;\">🌟 Your Profile is Now Upgraded:</h4>
                    <ul style=\"margin: 0; padding-left: 20px; color: #15803d; font-size: 0.88rem; line-height: 1.6;\">
                        <li><strong>Verified Teacher ✓</strong> badge is now active on your public profile.</li>
                        <li>Your CV gets <strong>Priority Candidate Ranking</strong> in school search filters.</li>
                        <li>Hiring headteachers and school HRs can instantly verify your clearance standing.</li>
                    </ul>
                </div>

                <div style=\"text-align: center; margin: 28px 0 20px;\">
                    <a href=\"{$profileUrl}\" style=\"display: inline-block; background: #0f766e; color: #ffffff !important; font-weight: 700; font-size: 0.95rem; padding: 12px 28px; border-radius: 6px; text-decoration: none; box-shadow: 0 2px 4px rgba(15,118,110,0.2);\">
                        View Your Verified Profile →
                    </a>
                </div>
                
                <p style=\"font-size: 0.82rem; color: #64748b; line-height: 1.5; margin: 20px 0 0;\">
                    <em>Tip: Keep your subject specializations and availability status updated to receive relevant interview invitations.</em>
                </p>
            </div>

            <div style=\"background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 16px 30px; text-align: center; font-size: 0.75rem; color: #94a3b8;\">
                <p style=\"margin: 0;\">MwalimuLink &bull; Empowering Kenya's Teaching Workforce &bull; Nairobi, Kenya</p>
            </div>
        </div>";
    } else {
        $subject = "Action Required: Background Clearance Update - MwalimuLink";
        $reasonText = !empty($notes) ? htmlspecialchars($notes) : "The certificate serial number or document uploaded could not be matched with official clearance records.";
        $htmlBody = "
        <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; max-width: 600px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden;\">
            <div style=\"background: #0f766e; padding: 24px 30px; text-align: center;\">
                <h1 style=\"color: #ffffff; margin: 0; font-size: 1.4rem; font-weight: 700;\">MwalimuLink</h1>
                <p style=\"color: #ccfbf1; margin: 6px 0 0; font-size: 0.85rem;\">Teacher Clearance & Verification</p>
            </div>
            
            <div style=\"padding: 30px;\">
                <div style=\"display: inline-block; background: #fee2e2; color: #991b1b; font-size: 0.8rem; font-weight: 800; padding: 4px 12px; border-radius: 20px; margin-bottom: 16px; border: 1px solid #fca5a5;\">
                    ⚠️ ACTION REQUIRED
                </div>
                
                <h2 style=\"color: #0f172a; font-size: 1.3rem; margin: 0 0 12px;\">Hello " . htmlspecialchars($teacherName) . ",</h2>
                
                <p style=\"color: #334155; font-size: 0.95rem; line-height: 1.6; margin: 0 0 16px;\">
                    We recently attempted to verify your Police Clearance / Good Conduct credentials. Unfortunately, authentication was unsuccessful:
                </p>

                <div style=\"background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 16px; margin: 20px 0; color: #991b1b; font-size: 0.88rem; line-height: 1.5;\">
                    <strong>Reason / Note:</strong><br>
                    {$reasonText}
                </div>

                <p style=\"color: #475569; font-size: 0.88rem; line-height: 1.6;\">
                    This usually happens due to a minor typographical error in the Certificate Serial Number or an unreadable document upload. You can easily re-submit your details in your profile dashboard.
                </p>

                <div style=\"text-align: center; margin: 28px 0 20px;\">
                    <a href=\"{$updateUrl}\" style=\"display: inline-block; background: #0f766e; color: #ffffff !important; font-weight: 700; font-size: 0.95rem; padding: 12px 28px; border-radius: 6px; text-decoration: none; box-shadow: 0 2px 4px rgba(15,118,110,0.2);\">
                        Review & Re-submit Clearance →
                    </a>
                </div>
            </div>

            <div style=\"background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 16px 30px; text-align: center; font-size: 0.75rem; color: #94a3b8;\">
                <p style=\"margin: 0;\">MwalimuLink Support &bull; Nairobi, Kenya</p>
            </div>
        </div>";
    }

    return send_system_email($teacher->email, $teacher->name, $subject, $htmlBody);
}

/**
 * Dispatch notification email to school when a teacher applies for a job
 */
function send_job_application_notification_email($school, $job, $teacher, $application)
{
    if (empty($school->email))
        return false;

    $appUrl = rtrim(env('APP_URL', 'http://localhost:8000'), '/');
    $applicantsUrl = "{$appUrl}/school/applicants?job_id=" . ($job->id ?? 0);
    $teacherProfileUrl = "{$appUrl}/teacher/profile?teacher_id=" . ($teacher->id ?? 0);
    $schoolName = $school->name ?: 'School Administration';
    $teacherName = $teacher->name ?: 'Teacher';
    $jobTitle = $job->title ?: 'Teaching Vacancy';

    $isVerified = ($teacher->verification_status === 'verified');
    $badgeText = $isVerified ? '✓ Verified Teacher (Police Clearance Authenticated)' : 'Clearance Pending';
    $badgeColor = $isVerified ? '#166534' : '#854d0e';
    $badgeBg = $isVerified ? '#dcfce7' : '#fef9c3';

    $pitchHtml = !empty($application->cover_note)
        ? "<div style=\"background: #f8fafc; border-left: 4px solid #0f766e; padding: 12px 16px; margin: 16px 0; border-radius: 4px; font-style: italic; color: #334155; font-size: 0.9rem;\">
            \"" . nl2br(htmlspecialchars($application->cover_note)) . "\"
           </div>"
        : "";

    $salaryHtml = !empty($application->expected_salary)
        ? "<tr><td style=\"padding: 6px 0; color: #64748b; font-size: 0.85rem;\">Expected Salary:</td><td style=\"padding: 6px 0; font-weight: 600; color: #0f172a;\">KES " . number_format($application->expected_salary) . " / mo</td></tr>"
        : "";

    $availHtml = !empty($application->available_from)
        ? "<tr><td style=\"padding: 6px 0; color: #64748b; font-size: 0.85rem;\">Availability:</td><td style=\"padding: 6px 0; font-weight: 600; color: #0f172a;\">" . htmlspecialchars($application->available_from) . "</td></tr>"
        : "";

    $subject = "📢 New Application for {$jobTitle}: {$teacherName}";
    $htmlBody = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; max-width: 620px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden;\">
        <div style=\"background: #0f766e; padding: 22px 28px; text-align: center;\">
            <h1 style=\"color: #ffffff; margin: 0; font-size: 1.35rem; font-weight: 700;\">MwalimuLink Recruiter Alert</h1>
            <p style=\"color: #ccfbf1; margin: 4px 0 0; font-size: 0.84rem;\">Candidate Application Pipeline</p>
        </div>

        <div style=\"padding: 28px;\">
            <h2 style=\"color: #0f172a; font-size: 1.25rem; margin: 0 0 10px;\">New Candidate Received!</h2>
            <p style=\"color: #475569; font-size: 0.92rem; line-height: 1.5; margin: 0 0 16px;\">
                Hello <strong>" . htmlspecialchars($schoolName) . "</strong>, a teacher has just submitted an application for your active vacancy: <strong>" . htmlspecialchars($jobTitle) . "</strong>.
            </p>

            <div style=\"display: inline-block; background: {$badgeBg}; color: {$badgeColor}; font-size: 0.78rem; font-weight: 800; padding: 4px 10px; border-radius: 16px; margin-bottom: 16px;\">
                {$badgeText}
            </div>

            <div style=\"background: #f1f5f9; border-radius: 8px; padding: 16px; margin: 12px 0 20px;\">
                <h4 style=\"margin: 0 0 10px; color: #0f172a; font-size: 1rem;\">Candidate Snapshot: " . htmlspecialchars($teacherName) . "</h4>
                <table style=\"width: 100%; font-size: 0.88rem;\">
                    <tr><td style=\"width: 35%; padding: 4px 0; color: #64748b;\">Specialization:</td><td style=\"padding: 4px 0; font-weight: 600; color: #0f172a;\">" . htmlspecialchars($teacher->teaching_subjects ?: 'General') . "</td></tr>
                    <tr><td style=\"padding: 4px 0; color: #64748b;\">Experience:</td><td style=\"padding: 4px 0; font-weight: 600; color: #0f172a;\">" . intval($teacher->years_of_experience) . " Years</td></tr>
                    <tr><td style=\"padding: 4px 0; color: #64748b;\">Location / County:</td><td style=\"padding: 4px 0; font-weight: 600; color: #0f172a;\">" . htmlspecialchars($teacher->county ?: 'Kenya') . "</td></tr>
                    {$salaryHtml}
                    {$availHtml}
                </table>
                {$pitchHtml}
            </div>

            <div style=\"text-align: center; margin: 24px 0 16px;\">
                <a href=\"{$applicantsUrl}\" style=\"display: inline-block; background: #0f766e; color: #ffffff !important; font-weight: 700; font-size: 0.92rem; padding: 12px 26px; border-radius: 6px; text-decoration: none; box-shadow: 0 2px 4px rgba(15,118,110,0.2);\">
                    Review Applicant & Schedule Interview →
                </a>
            </div>
            
            <p style=\"font-size: 0.8rem; color: #94a3b8; text-align: center; margin: 0;\">
                You can shortlist, message, or decline candidates directly inside your School Dashboard.
            </p>
        </div>

        <div style=\"background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 14px 28px; text-align: center; font-size: 0.75rem; color: #94a3b8;\">
            <p style=\"margin: 0;\">MwalimuLink &bull; Verified School Recruiting &bull; Nairobi, Kenya</p>
        </div>
    </div>";

    return send_system_email($school->email, $school->name, $subject, $htmlBody);
}

/**
 * Dispatch application package email directly to external employer / school HR
 */
function send_external_job_dispatch_email($targetEmail, $companyName, $job, $teacher, $application)
{
    if (empty($targetEmail))
        return false;

    $appUrl = rtrim(env('APP_URL', 'http://localhost:8000'), '/');
    $teacherProfileUrl = "{$appUrl}/teacher/profile?teacher_id=" . ($teacher->id ?? 0);
    $companyName = $companyName ?: ($job->company_name ?: 'Hiring Team');
    $teacherName = $teacher->name ?: 'Teacher';
    $jobTitle = $job->title ?: 'Teaching Position';

    $isVerified = ($teacher->verification_status === 'verified');
    $badgeText = $isVerified ? '✓ Verified Teacher (TSC & Background Authenticated)' : 'MwalimuLink Registered Teacher';
    $badgeColor = $isVerified ? '#166534' : '#0369a1';
    $badgeBg = $isVerified ? '#dcfce7' : '#e0f2fe';

    $pitchHtml = !empty($application->cover_note)
        ? "<div style=\"background: #f8fafc; border-left: 4px solid #0f766e; padding: 14px 18px; margin: 16px 0; border-radius: 4px; font-style: italic; color: #334155; font-size: 0.92rem; line-height: 1.6;\">
            \"" . nl2br(htmlspecialchars($application->cover_note)) . "\"
           </div>"
        : "";

    $salaryHtml = !empty($application->expected_salary)
        ? "<tr><td style=\"padding: 6px 0; color: #64748b; font-size: 0.85rem;\">Expected Salary:</td><td style=\"padding: 6px 0; font-weight: 600; color: #0f172a;\">KES " . number_format($application->expected_salary) . " / mo</td></tr>"
        : "";

    $availHtml = !empty($application->available_from)
        ? "<tr><td style=\"padding: 6px 0; color: #64748b; font-size: 0.85rem;\">Availability:</td><td style=\"padding: 6px 0; font-weight: 600; color: #0f172a;\">" . htmlspecialchars($application->available_from) . "</td></tr>"
        : "";

    $attachmentHtml = !empty($application->attachment_doc)
        ? "<div style=\"margin-top: 14px; padding: 10px 14px; background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 6px; font-size: 0.86rem; color: #065f46;\">
            📎 <strong>Candidate Custom CV Attached:</strong> <a href=\"{$appUrl}/" . htmlspecialchars($application->attachment_doc) . "\" target=\"_blank\" style=\"color: #0f766e; font-weight: 700; text-decoration: underline;\">Download Uploaded CV</a>
           </div>"
        : "";

    $subject = "Application for {$jobTitle}: {$teacherName} (MwalimuLink Verified Teacher)";
    $htmlBody = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; max-width: 620px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden;\">
        <div style=\"background: #0f766e; padding: 22px 28px; text-align: center;\">
            <h1 style=\"color: #ffffff; margin: 0; font-size: 1.35rem; font-weight: 700;\">MwalimuLink Teacher Application</h1>
            <p style=\"color: #ccfbf1; margin: 4px 0 0; font-size: 0.84rem;\">Candidate Dispatch & Direct Application</p>
        </div>

        <div style=\"padding: 28px;\">
            <h2 style=\"color: #0f172a; font-size: 1.25rem; margin: 0 0 10px;\">New Application for {$jobTitle}</h2>
            <p style=\"color: #475569; font-size: 0.92rem; line-height: 1.5; margin: 0 0 16px;\">
                Dear <strong>" . htmlspecialchars($companyName) . " Hiring Team</strong>,<br>
                Please find below an official teacher application submitted by <strong>" . htmlspecialchars($teacherName) . "</strong> via MwalimuLink.
            </p>

            <div style=\"display: inline-block; background: {$badgeBg}; color: {$badgeColor}; font-size: 0.78rem; font-weight: 800; padding: 4px 10px; border-radius: 16px; margin-bottom: 16px;\">
                {$badgeText}
            </div>

            <div style=\"background: #f1f5f9; border-radius: 8px; padding: 18px; margin: 12px 0 20px;\">
                <h4 style=\"margin: 0 0 12px; color: #0f172a; font-size: 1rem;\">Candidate Profile Snapshot: " . htmlspecialchars($teacherName) . "</h4>
                <table style=\"width: 100%; font-size: 0.88rem;\">
                    <tr><td style=\"width: 38%; padding: 4px 0; color: #64748b;\">Teaching Specialization:</td><td style=\"padding: 4px 0; font-weight: 600; color: #0f172a;\">" . htmlspecialchars($teacher->teaching_subjects ?: 'General') . "</td></tr>
                    <tr><td style=\"padding: 4px 0; color: #64748b;\">Years of Experience:</td><td style=\"padding: 4px 0; font-weight: 600; color: #0f172a;\">" . intval($teacher->years_of_experience) . " Years</td></tr>
                    <tr><td style=\"padding: 4px 0; color: #64748b;\">County / Base:</td><td style=\"padding: 4px 0; font-weight: 600; color: #0f172a;\">" . htmlspecialchars($teacher->county ?: 'Kenya') . "</td></tr>
                    <tr><td style=\"padding: 4px 0; color: #64748b;\">Candidate Direct Email:</td><td style=\"padding: 4px 0; font-weight: 600; color: #0f766e;\">" . htmlspecialchars($teacher->email) . "</td></tr>
                    {$salaryHtml}
                    {$availHtml}
                </table>
                {$pitchHtml}
                {$attachmentHtml}
            </div>

            <div style=\"text-align: center; margin: 26px 0 18px;\">
                <a href=\"{$teacherProfileUrl}\" style=\"display: inline-block; background: #0f766e; color: #ffffff !important; font-weight: 700; font-size: 0.92rem; padding: 12px 28px; border-radius: 6px; text-decoration: none; box-shadow: 0 2px 4px rgba(15,118,110,0.2);\">
                    View Complete Verified Teacher Profile & CV →
                </a>
            </div>

            <p style=\"font-size: 0.82rem; color: #64748b; text-align: center; margin: 0; line-height: 1.5;\">
                💡 <em>You can reply directly to this email to contact <strong>" . htmlspecialchars($teacherName) . "</strong> (" . htmlspecialchars($teacher->email) . ").</em>
            </p>
        </div>

        <div style=\"background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 14px 28px; text-align: center; font-size: 0.75rem; color: #94a3b8;\">
            <p style=\"margin: 0;\">MwalimuLink &bull; Kenya's #1 Teacher Placement & Verification Platform &bull; Nairobi, Kenya</p>
        </div>
    </div>";

    // Set Reply-To as the candidate teacher so HR replies directly to the teacher
    return send_system_email($targetEmail, $companyName, $subject, $htmlBody, $teacher->email, $teacher->name);
}

/**
 * Dispatch notification email to teacher when a school sends a message or schedules an interview
 */
function send_interview_invite_email($teacher, $school, $job, $messageContent, $interviewDate = null, $interviewLocation = null, $interviewFormat = 'in_person', $interviewVirtualLink = null)
{
    if (empty($teacher->email))
        return false;

    $appUrl = rtrim(env('APP_URL', 'http://localhost:8000'), '/');
    $applicationsUrl = "{$appUrl}/teacher/applications";
    $teacherName = $teacher->name ?: 'Teacher';
    $schoolName = $school->name ?: 'School Administration';
    $jobTitle = $job->title ?: 'Teaching Position';

    $interviewScheduleHtml = "";
    if (!empty($interviewDate)) {
        $formattedDate = date('D, M d, Y \a\t h:i A', strtotime($interviewDate));

        if ($interviewFormat === 'virtual' && !empty($interviewVirtualLink)) {
            $venueSection = "
            <p style=\"margin: 0 0 6px; font-size: 0.88rem; color: #1e3a8a;\"><strong>Mode:</strong> 🌐 Virtual / Online Meeting</p>
            <div style=\"margin-top: 10px;\">
                <a href=\"" . htmlspecialchars($interviewVirtualLink) . "\" target=\"_blank\" style=\"display: inline-block; background: #2563eb; color: #ffffff !important; font-size: 0.85rem; font-weight: 700; padding: 8px 16px; border-radius: 6px; text-decoration: none;\">
                    🎥 Join Virtual Interview (Google Meet / Zoom) →
                </a>
            </div>";
        } else {
            $loc = !empty($interviewLocation) ? htmlspecialchars($interviewLocation) : "School Campus / Administration Office";
            $venueSection = "<p style=\"margin: 0; font-size: 0.88rem; color: #1e3a8a;\"><strong>Venue & Reporting:</strong> {$loc}</p>";
        }

        $interviewScheduleHtml = "
        <div style=\"background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 16px; margin: 18px 0;\">
            <h4 style=\"margin: 0 0 8px; color: #1e40af; font-size: 0.95rem;\">📅 Scheduled Interview Details:</h4>
            <p style=\"margin: 0 0 6px; font-size: 0.88rem; color: #1e3a8a;\"><strong>Date & Time:</strong> {$formattedDate}</p>
            {$venueSection}
        </div>";
    }

    $subject = "🎉 Interview Update from {$schoolName} for {$jobTitle}";
    $htmlBody = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; max-width: 620px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden;\">
        <div style=\"background: #0f766e; padding: 22px 28px; text-align: center;\">
            <h1 style=\"color: #ffffff; margin: 0; font-size: 1.35rem; font-weight: 700;\">MwalimuLink Candidate Portal</h1>
            <p style=\"color: #ccfbf1; margin: 4px 0 0; font-size: 0.84rem;\">Application Status & Communication</p>
        </div>

        <div style=\"padding: 28px;\">
            <h2 style=\"color: #0f172a; font-size: 1.25rem; margin: 0 0 10px;\">Great news, " . htmlspecialchars($teacherName) . "!</h2>
            <p style=\"color: #334155; font-size: 0.92rem; line-height: 1.6; margin: 0 0 14px;\">
                <strong>" . htmlspecialchars($schoolName) . "</strong> has reviewed your application for <strong>" . htmlspecialchars($jobTitle) . "</strong> and sent you a direct message:
            </p>

            <div style=\"background: #f8fafc; border-left: 4px solid #0f766e; border-radius: 4px; padding: 14px 18px; margin: 16px 0; color: #1e293b; font-size: 0.92rem; line-height: 1.6;\">
                " . nl2br(htmlspecialchars($messageContent)) . "
            </div>

            {$interviewScheduleHtml}

            <div style=\"text-align: center; margin: 26px 0 18px;\">
                <a href=\"{$applicationsUrl}\" style=\"display: inline-block; background: #0f766e; color: #ffffff !important; font-weight: 700; font-size: 0.92rem; padding: 12px 26px; border-radius: 6px; text-decoration: none; box-shadow: 0 2px 4px rgba(15,118,110,0.2);\">
                    View Application & Respond in Portal →
                </a>
            </div>

            <p style=\"font-size: 0.8rem; color: #64748b; text-align: center; margin: 0;\">
                You can respond directly through your MwalimuLink dashboard to confirm your availability.
            </p>
        </div>

        <div style=\"background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 14px 28px; text-align: center; font-size: 0.75rem; color: #94a3b8;\">
            <p style=\"margin: 0;\">MwalimuLink &bull; Connecting Kenya's Finest Teachers &bull; Nairobi, Kenya</p>
        </div>
    </div>";

    return send_system_email($teacher->email, $teacher->name, $subject, $htmlBody);
}

/**
 * Dispatch respectful regret notification email to applicant
 */
function send_application_regret_email($teacher, $school, $job, $customMessage = null)
{
    if (empty($teacher->email))
        return false;

    $appUrl = rtrim(env('APP_URL', 'http://localhost:8000'), '/');
    $teacherName = $teacher->name ?: 'Teacher';
    $schoolName = $school->name ?: 'School Administration';
    $jobTitle = $job->title ?: 'Teaching Position';

    $bodyText = $customMessage ?: "Thank you for taking the time to apply for the {$jobTitle} vacancy at {$schoolName}. After careful review of all submissions, the recruitment committee has decided to proceed with other candidates whose profiles more closely matched our specific requirements for this term.\n\nWe were impressed by your background and will keep your profile in our talent pool for future vacancies. We wish you every success in your educational career.";

    $subject = "Application Update: {$jobTitle} at {$schoolName}";
    $htmlBody = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; max-width: 620px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden;\">
        <div style=\"background: #334155; padding: 22px 28px; text-align: center;\">
            <h1 style=\"color: #ffffff; margin: 0; font-size: 1.35rem; font-weight: 700;\">MwalimuLink Candidate Portal</h1>
            <p style=\"color: #cbd5e1; margin: 4px 0 0; font-size: 0.84rem;\">Application Status Notification</p>
        </div>

        <div style=\"padding: 28px;\">
            <h2 style=\"color: #0f172a; font-size: 1.2rem; margin: 0 0 12px;\">Dear " . htmlspecialchars($teacherName) . ",</h2>
            
            <div style=\"color: #334155; font-size: 0.92rem; line-height: 1.7; margin-bottom: 20px;\">
                " . nl2br(htmlspecialchars($bodyText)) . "
            </div>

            <div style=\"text-align: center; margin: 24px 0 16px;\">
                <a href=\"{$appUrl}/teacher/jobs\" style=\"display: inline-block; background: #0f766e; color: #ffffff !important; font-weight: 700; font-size: 0.9rem; padding: 10px 22px; border-radius: 6px; text-decoration: none;\">
                    Explore Other Teaching Vacancies →
                </a>
            </div>
        </div>

        <div style=\"background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 14px 28px; text-align: center; font-size: 0.75rem; color: #94a3b8;\">
            <p style=\"margin: 0;\">MwalimuLink &bull; Verified School Recruiting &bull; Nairobi, Kenya</p>
        </div>
    </div>";

    return send_system_email($teacher->email, $teacher->name, $subject, $htmlBody);
}

/**
 * Dispatch notification email to school when an applicant replies to a message
 */
function send_teacher_reply_email($school, $teacher, $job, $replyContent)
{
    if (empty($school->email))
        return false;

    $appUrl = rtrim(env('APP_URL', 'http://localhost:8000'), '/');
    $applicantsUrl = "{$appUrl}/school/applicants?job_id=" . ($job->id ?? 0);
    $teacherName = $teacher->name ?: 'Teacher';
    $schoolName = $school->name ?: 'School Administration';
    $jobTitle = $job->title ?: 'Teaching Position';

    $subject = "💬 Candidate Response: {$teacherName} regarding {$jobTitle}";
    $htmlBody = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; max-width: 620px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden;\">
        <div style=\"background: #0f766e; padding: 22px 28px; text-align: center;\">
            <h1 style=\"color: #ffffff; margin: 0; font-size: 1.35rem; font-weight: 700;\">MwalimuLink Candidate Portal</h1>
            <p style=\"color: #ccfbf1; margin: 4px 0 0; font-size: 0.84rem;\">Candidate Communication Thread</p>
        </div>

        <div style=\"padding: 28px;\">
            <h2 style=\"color: #0f172a; font-size: 1.25rem; margin: 0 0 10px;\">Response from " . htmlspecialchars($teacherName) . "</h2>
            <p style=\"color: #334155; font-size: 0.92rem; line-height: 1.6; margin: 0 0 14px;\">
                Candidate <strong>" . htmlspecialchars($teacherName) . "</strong> replied regarding the <strong>" . htmlspecialchars($jobTitle) . "</strong> vacancy:
            </p>

            <div style=\"background: #f8fafc; border-left: 4px solid #0f766e; border-radius: 4px; padding: 14px 18px; margin: 16px 0; color: #1e293b; font-size: 0.92rem; line-height: 1.6;\">
                " . nl2br(htmlspecialchars($replyContent)) . "
            </div>

            <div style=\"text-align: center; margin: 26px 0 18px;\">
                <a href=\"{$applicantsUrl}\" style=\"display: inline-block; background: #0f766e; color: #ffffff !important; font-weight: 700; font-size: 0.92rem; padding: 12px 26px; border-radius: 6px; text-decoration: none; box-shadow: 0 2px 4px rgba(15,118,110,0.2);\">
                    Open Applicants Pipeline →
                </a>
            </div>
        </div>

        <div style=\"background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 14px 28px; text-align: center; font-size: 0.75rem; color: #94a3b8;\">
            <p style=\"margin: 0;\">MwalimuLink &bull; Verified School Recruiting &bull; Nairobi, Kenya</p>
        </div>
    </div>";

    return send_system_email($school->email, $school->name, $subject, $htmlBody);
}

/**
 * Dispatch faculty appointment invitation email to teacher
 */
function send_staff_invitation_email($school, $recipientEmail, $roleTitle, $employmentType, $token, $isExistingUser = false)
{
    if (empty($recipientEmail))
        return false;

    $appUrl = rtrim(env('APP_URL', 'http://localhost:8000'), '/');
    $schoolName = $school->name ?: 'School Administration';
    $role = $roleTitle ?: 'Teacher';
    $type = $employmentType ?: 'Permanent';

    if ($isExistingUser) {
        $actionUrl = "{$appUrl}/staff-invitation?token={$token}";
        $subject = "🎓 Faculty Invitation from {$schoolName} as {$role}";
        $actionText = "Review & Accept Invitation →";
        $instruction = "You have been invited by <strong>" . htmlspecialchars($schoolName) . "</strong> to join their official faculty roster on MwalimuLink as <strong>" . htmlspecialchars($role) . "</strong> (" . htmlspecialchars($type) . ").";
    } else {
        $actionUrl = "{$appUrl}/register/teacher?invite_token={$token}&email=" . urlencode($recipientEmail);
        $subject = "🎓 Faculty Appointment Invitation from {$schoolName}";
        $actionText = "Create Account & Accept Appointment →";
        $instruction = "<strong>" . htmlspecialchars($schoolName) . "</strong> has selected you to join their faculty as <strong>" . htmlspecialchars($role) . "</strong> (" . htmlspecialchars($type) . ") on MwalimuLink.<br><br>Please create your MwalimuLink teacher account to activate your verified profile and link directly to " . htmlspecialchars($schoolName) . ".";
    }

    $htmlBody = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; max-width: 620px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden;\">
        <div style=\"background: #0f766e; padding: 24px 28px; text-align: center;\">
            <h1 style=\"color: #ffffff; margin: 0; font-size: 1.35rem; font-weight: 700;\">MwalimuLink Faculty Network</h1>
            <p style=\"color: #ccfbf1; margin: 4px 0 0; font-size: 0.85rem;\">Official Institution Appointment</p>
        </div>

        <div style=\"padding: 28px;\">
            <h2 style=\"color: #0f172a; font-size: 1.25rem; margin: 0 0 12px;\">You've Been Invited to Join {$schoolName}</h2>
            <p style=\"color: #334155; font-size: 0.92rem; line-height: 1.6; margin: 0 0 16px;\">
                {$instruction}
            </p>

            <div style=\"background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 18px; margin: 18px 0; font-size: 0.88rem;\">
                <div style=\"margin-bottom: 6px;\"><strong style=\"color: #64748b;\">Institution:</strong> <span style=\"color: #0f172a; font-weight: 600;\">" . htmlspecialchars($schoolName) . "</span></div>
                <div style=\"margin-bottom: 6px;\"><strong style=\"color: #64748b;\">Role / Title:</strong> <span style=\"color: #0f766e; font-weight: 700;\">" . htmlspecialchars($role) . "</span></div>
                <div><strong style=\"color: #64748b;\">Classification:</strong> <span style=\"color: #1e293b;\">" . htmlspecialchars($type) . "</span></div>
            </div>

            <div style=\"text-align: center; margin: 26px 0 18px;\">
                <a href=\"{$actionUrl}\" style=\"display: inline-block; background: #0f766e; color: #ffffff !important; font-weight: 700; font-size: 0.95rem; padding: 12px 28px; border-radius: 6px; text-decoration: none; box-shadow: 0 2px 4px rgba(15,118,110,0.25);\">
                    {$actionText}
                </a>
            </div>

            <p style=\"color: #94a3b8; font-size: 0.78rem; line-height: 1.5; text-align: center; margin-top: 20px;\">
                If you did not expect this invitation or believe it was sent in error, you can safely ignore this email.
            </p>
        </div>

        <div style=\"background: #f8fafc; border-top: 1px solid #e2e8f0; padding: 14px 28px; text-align: center; font-size: 0.75rem; color: #94a3b8;\">
            <p style=\"margin: 0;\">&copy; " . date('Y') . " MwalimuLink &bull; Verified Teacher Roster &bull; Nairobi, Kenya</p>
        </div>
    </div>";

    return send_system_email($recipientEmail, '', $subject, $htmlBody);
}

/**
 * Record an entry in the administrative audit log.
 *
 * @param string $category 'clearance'|'teacher'|'school'|'job'|'publication'|'security'
 * @param string $actionType e.g. 'CLEARANCE_APPROVED', 'CLEARANCE_REJECTED', 'PRO_ACTIVATED', 'ACCOUNT_SUSPENDED'
 * @param string $targetType 'teacher'|'school'|'job'|'publication'|'system'
 * @param int $targetId
 * @param string $targetName
 * @param string $details
 * @param string $notes
 * @return bool
 */
function log_admin_audit($category, $actionType, $targetType, $targetId, $targetName, $details, $notes = '')
{
    try {
        if (!class_exists('R'))
            return false;
        $user = auth_user();
        $actorEmail = $user['email'] ?? 'System / Automated Engine';
        $actorRole = $user['role'] ?? 'system';
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        $audit = R::dispense('adminauditlog');
        $audit->category = $category;
        $audit->action_type = $actionType;
        $audit->target_type = $targetType;
        $audit->target_id = intval($targetId);
        $audit->target_name = (string) $targetName;
        $audit->details = (string) $details;
        $audit->notes = (string) $notes;
        $audit->actor_email = $actorEmail;
        $audit->actor_role = $actorRole;
        $audit->ip_address = $ip;
        $audit->created_at = date('Y-m-d H:i:s');
        R::store($audit);
        return true;
    } catch (Exception $e) {
        return false;
    }
}

// -------------------------------------------------------------------
// System Settings & Commercial Pricing Engine
// -------------------------------------------------------------------

$GLOBALS['_MWALIMU_SETTINGS_CACHE'] = [];

/**
 * Retrieve a system setting from database with in-memory caching and safe fallback default.
 *
 * @param string $key
 * @param mixed $default
 * @return mixed
 */
function get_setting($key, $default = null)
{
    global $_MWALIMU_SETTINGS_CACHE;
    $key = trim((string) $key);
    if (isset($_MWALIMU_SETTINGS_CACHE[$key])) {
        return $_MWALIMU_SETTINGS_CACHE[$key];
    }

    try {
        if (class_exists('R') && R::testConnection()) {
            $setting = R::findOne('systemsetting', 'setting_key = ?', [$key]);
            if ($setting && $setting->id && $setting->setting_value !== null && $setting->setting_value !== '') {
                $val = $setting->setting_value;
                if ($key === 'payment_currency' && (empty($val) || is_numeric($val) || strlen(trim($val)) < 2)) {
                    $val = 'KES';
                    $setting->setting_value = 'KES';
                    try {
                        R::store($setting);
                    } catch (\Throwable $e) {
                    }
                }
                $_MWALIMU_SETTINGS_CACHE[$key] = $val;
                return $val;
            }
        }
    } catch (\Throwable $e) {
        // Fallback to default
    }

    $finalDefault = $default;
    if ($key === 'payment_currency' && (empty($finalDefault) || is_numeric($finalDefault) || strlen(trim((string) $finalDefault)) < 2)) {
        $finalDefault = 'KES';
    }

    $_MWALIMU_SETTINGS_CACHE[$key] = $finalDefault;
    return $finalDefault;
}

/**
 * Set or update a system setting in the database with audit logging.
 *
 * @param string $key
 * @param mixed $value
 * @param string $description
 * @param string|null $updatedBy
 * @return bool
 */
function set_setting($key, $value, $description = '', $updatedBy = null)
{
    global $_MWALIMU_SETTINGS_CACHE;
    $key = trim((string) $key);
    $value = (string) $value;

    try {
        if (!class_exists('R') || !R::testConnection())
            return false;

        $setting = R::findOne('systemsetting', 'setting_key = ?', [$key]);
        $oldValue = $setting ? $setting->setting_value : null;

        if (!$setting) {
            $setting = R::dispense('systemsetting');
            $setting->setting_key = $key;
            $setting->created_at = date('Y-m-d H:i:s');
        }

        $setting->setting_value = $value;
        if (!empty($description)) {
            $setting->description = $description;
        }
        $setting->updated_at = date('Y-m-d H:i:s');
        $setting->updated_by = $updatedBy ?: (auth_user()['email'] ?? 'system');
        R::store($setting);

        $_MWALIMU_SETTINGS_CACHE[$key] = $value;

        // Log setting change in admin audit log
        if ($oldValue !== $value) {
            log_admin_audit(
                'pricing',
                'SETTING_UPDATED',
                'system',
                $setting->id,
                $key,
                "Updated setting '{$key}' from '{$oldValue}' to '{$value}'",
                $description
            );
        }

        return true;
    } catch (\Exception $e) {
        error_log("Failed to set system setting '{$key}': " . $e->getMessage());
        return false;
    }
}

/**
 * Check if a school has an active Institutional Pro subscription.
 *
 * @param int|object|array|null $school School ID, school RedBean bean, school user array, or null for current auth user.
 * @return bool
 */
function school_has_pro($school = null)
{
    try {
        if (!class_exists('R')) {
            return false;
        }

        if ($school === null) {
            $user = auth_user();
            if (empty($user) || ($user['role'] ?? '') !== 'school') {
                return false;
            }
            $schoolId = intval($user['user_id'] ?? 0);
        } elseif (is_numeric($school)) {
            $schoolId = intval($school);
        } elseif (is_array($school)) {
            if (($school['role'] ?? '') === 'admin') {
                return true;
            }
            $schoolId = intval($school['user_id'] ?? ($school['id'] ?? 0));
        } elseif (is_object($school) && isset($school->id)) {
            if (!empty($school->subscription_expiry)) {
                $now = new DateTime();
                $expiry = new DateTime($school->subscription_expiry);
                return (($school->status ?? '') === 'active' || ($school->plan ?? '') === 'pro') && $expiry >= $now;
            }
            return false;
        } else {
            return false;
        }

        if ($schoolId <= 0) {
            return false;
        }

        $schoolBean = R::load('school', $schoolId);
        if (!$schoolBean || !$schoolBean->id || empty($schoolBean->subscription_expiry)) {
            return false;
        }

        $now = new DateTime();
        $expiry = new DateTime($schoolBean->subscription_expiry);
        return (($schoolBean->status ?? '') === 'active' || ($schoolBean->plan ?? '') === 'pro') && $expiry >= $now;
    } catch (\Throwable $e) {
        error_log("school_has_pro check failed: " . $e->getMessage());
        return false;
    }
}

/**
 * Grant or extend Institutional Pro subscription for a school.
 * Handles additive renewals and dynamic duration settings.
 *
 * @param int $schoolId
 * @param float|null $amount
 * @param string $paymentRef
 * @param int|null $customMonths
 * @return bool
 */
function grant_school_pro_subscription($schoolId, $amount = null, $paymentRef = '', $customMonths = null)
{
    try {
        if (!class_exists('R')) {
            return false;
        }

        $schoolId = intval($schoolId);
        if ($schoolId <= 0) {
            return false;
        }

        $school = R::load('school', $schoolId);
        if (!$school || !$school->id) {
            return false;
        }

        $durationMonths = $customMonths !== null && intval($customMonths) > 0
            ? intval($customMonths)
            : (int) get_setting('school_pro_months', 12);
        if ($durationMonths <= 0) {
            $durationMonths = 12;
        }

        $effectiveAmount = $amount !== null ? floatval($amount) : floatval(get_setting('school_pro_fee', 1000));

        // Additive renewal: if existing expiry is in the future, extend from that date
        $now = new DateTime();
        $startDate = $now;
        if (!empty($school->subscription_expiry)) {
            try {
                $currentExpiry = new DateTime($school->subscription_expiry);
                if ($currentExpiry > $now) {
                    $startDate = $currentExpiry;
                }
            } catch (\Throwable $e) {
                $startDate = $now;
            }
        }

        $startDate->add(new DateInterval('P' . $durationMonths . 'M'));
        $school->plan = 'pro';
        $school->status = 'active';
        $school->subscription_expiry = $startDate->format('Y-m-d H:i:s');
        $school->last_pro_payment_ref = (string) $paymentRef;
        $school->updated_at = date('Y-m-d H:i:s');
        R::store($school);

        // Keep active session updated if currently logged in
        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['auth']) && intval($_SESSION['auth']['user_id'] ?? 0) === $schoolId && ($_SESSION['auth']['role'] ?? '') === 'school') {
            $_SESSION['auth']['plan'] = 'pro';
            $_SESSION['auth']['subscription_expiry'] = $school->subscription_expiry;
        }

        log_admin_audit('subscription', 'SCHOOL_PRO_ACTIVATED', 'school', $schoolId, $school->email ?? '', "Activated Institutional Pro ({$durationMonths} Months, KES {$effectiveAmount}, Ref: {$paymentRef})");

        return true;
    } catch (\Throwable $e) {
        error_log("Failed to grant school pro subscription: " . $e->getMessage());
        return false;
    }
}

/**
 * Check if the currently authenticated user (or provided user) has active 1-year access to private & international school directories.
 *
 * @param array|null $user
 * @return bool
 */
function has_directory_access($user = null)
{
    if ($user === null) {
        $user = auth_user();
    }
    if (empty($user) || empty($user['logged_in'])) {
        return false;
    }

    // 1. System administrators have full access
    if (($user['role'] ?? '') === 'admin') {
        return true;
    }

    // 2. School with an active pro subscription has full directory access
    if (($user['role'] ?? '') === 'school') {
        if (school_has_pro(intval($user['user_id'] ?? 0))) {
            return true;
        }
    }

    // 3. Check directoryaccess table
    try {
        if (class_exists('R')) {
            $userId = intval($user['user_id'] ?? 0);
            $userRole = (string) ($user['role'] ?? '');
            $userEmail = strtolower(trim((string) ($user['email'] ?? '')));

            $now = date('Y-m-d H:i:s');
            $access = R::findOne(
                'directoryaccess',
                '((user_id = ? AND user_type = ?) OR (email = ? AND email != "")) AND status = "active" AND expires_at >= ?',
                [$userId, $userRole, $userEmail, $now]
            );

            if ($access && $access->id) {
                return true;
            }
        }
    } catch (\Exception $e) {
        error_log("Directory access check failed: " . $e->getMessage());
    }

    return false;
}

/**
 * Grant or renew directory access for a user with dynamic duration.
 *
 * @param int $userId
 * @param string $userType 'teacher'|'school'|'guest'
 * @param string $email
 * @param float $amount
 * @param string $paymentRef
 * @return bool
 */
function grant_directory_access($userId, $userType, $email, $amount = null, $paymentRef = '')
{
    try {
        if (!class_exists('R'))
            return false;

        $userId = intval($userId);
        $userType = trim($userType);
        $email = strtolower(trim($email));
        $effectiveAmount = $amount !== null ? floatval($amount) : floatval(get_setting('directory_fee', 100));

        $access = R::findOne('directoryaccess', '(user_id = ? AND user_type = ?) OR (email = ? AND email != "")', [$userId, $userType, $email]);
        if (!$access) {
            $access = R::dispense('directoryaccess');
            $access->user_id = $userId;
            $access->user_type = $userType;
            $access->email = $email;
            $access->created_at = date('Y-m-d H:i:s');
        }

        // Extend or start expiry based on dynamic system setting
        $durationMonths = intval(get_setting('directory_access_months', 12));
        if ($durationMonths <= 0) {
            $durationMonths = 12;
        }

        $now = new DateTime();
        $startDate = $now;
        if (!empty($access->expires_at)) {
            try {
                $currentExpiry = new DateTime($access->expires_at);
                if ($currentExpiry > $now) {
                    $startDate = $currentExpiry;
                }
            } catch (\Exception $e) {
            }
        }

        $startDate->add(new DateInterval('P' . $durationMonths . 'M'));
        $access->expires_at = $startDate->format('Y-m-d H:i:s');
        $access->status = 'active';
        $access->last_amount = $effectiveAmount;
        $access->last_payment_ref = (string) $paymentRef;
        $access->updated_at = date('Y-m-d H:i:s');

        R::store($access);

        log_admin_audit('payment', 'DIRECTORY_ACCESS_ACTIVATED', $userType, $userId, $email, "Unlocked {$durationMonths}-Month Directory Access via IntaSend (KES {$effectiveAmount}, Ref: {$paymentRef})");

        return true;
    } catch (\Exception $e) {
        error_log("Failed to grant directory access: " . $e->getMessage());
        return false;
    }
}

/**
 * Enforce directory access gating on a page.
 * If guest: redirects to login/register with notice and redirect return URL.
 * If logged in but unpaid: redirects to /schools/pay with target redirect.
 *
 * @param string|null $targetRedirect
 */
function require_directory_access($targetRedirect = null)
{
    init_session();

    if (empty($targetRedirect)) {
        $targetRedirect = $_SERVER['REQUEST_URI'] ?? '/schools/private';
    }

    if (!is_logged_in()) {
        $loginUrl = '/login?redirect=' . urlencode($targetRedirect) . '&notice=auth_required';
        header("Location: $loginUrl");
        exit();
    }

    if (!has_directory_access()) {
        $payUrl = '/schools/pay?redirect=' . urlencode($targetRedirect);
        header("Location: $payUrl");
        exit();
    }
}

// -------------------------------------------------------------------
// Teachers Forum & Direct Messaging Engine
// -------------------------------------------------------------------

/**
 * Initialize and seed default forum categories and schema if not present.
 */
function init_forum_and_messaging_schema()
{
    if (!class_exists('R') || !R::testConnection()) {
        return;
    }

    try {
        $isMysql = false;
        try {
            if (class_exists('R') && R::testConnection()) {
                $driverName = R::getDatabaseAdapter()->getDatabase()->getPDO()->getAttribute(PDO::ATTR_DRIVER_NAME);
                $isMysql = ($driverName === 'mysql');
            }
        } catch (\Throwable $e) {
            $isMysql = (env('DB_CONNECTION', '') === 'mysql');
        }
        $pk = $isMysql ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';

        // Create tables with raw SQL DDL
        R::exec("CREATE TABLE IF NOT EXISTS forumcategory (
            id {$pk},
            name VARCHAR(191) NOT NULL,
            slug VARCHAR(191) NOT NULL,
            description TEXT NULL,
            icon VARCHAR(100) DEFAULT 'fa-comments',
            sort_order INT DEFAULT 0,
            threads_count INT DEFAULT 0,
            replies_count INT DEFAULT 0,
            created_at DATETIME NULL
        )");

        R::exec("CREATE TABLE IF NOT EXISTS forumthread (
            id {$pk},
            category_id INT NOT NULL,
            user_id INT NOT NULL,
            user_role VARCHAR(50) NOT NULL,
            author_name VARCHAR(191) NULL,
            author_alias VARCHAR(191) NULL,
            author_county VARCHAR(100) NULL,
            author_subjects VARCHAR(191) NULL,
            is_author_private TINYINT(1) DEFAULT 1,
            title VARCHAR(255) NOT NULL,
            slug VARCHAR(255) NOT NULL,
            content TEXT NOT NULL,
            views_count INT DEFAULT 0,
            replies_count INT DEFAULT 0,
            likes_count INT DEFAULT 0,
            is_pinned TINYINT(1) DEFAULT 0,
            is_locked TINYINT(1) DEFAULT 0,
            is_hidden TINYINT(1) DEFAULT 0,
            last_reply_at DATETIME NULL,
            created_at DATETIME NULL
        )");

        R::exec("CREATE TABLE IF NOT EXISTS forumreply (
            id {$pk},
            thread_id INT NOT NULL,
            user_id INT NOT NULL,
            user_role VARCHAR(50) NOT NULL,
            author_name VARCHAR(191) NULL,
            author_alias VARCHAR(191) NULL,
            author_county VARCHAR(100) NULL,
            author_subjects VARCHAR(191) NULL,
            is_author_private TINYINT(1) DEFAULT 1,
            content TEXT NOT NULL,
            likes_count INT DEFAULT 0,
            is_solution TINYINT(1) DEFAULT 0,
            is_hidden TINYINT(1) DEFAULT 0,
            created_at DATETIME NULL
        )");

        R::exec("CREATE TABLE IF NOT EXISTS directconversation (
            id {$pk},
            user1_id INT NOT NULL,
            user1_role VARCHAR(50) NOT NULL,
            user2_id INT NOT NULL,
            user2_role VARCHAR(50) NOT NULL,
            last_message_at DATETIME NULL,
            created_at DATETIME NULL
        )");

        R::exec("CREATE TABLE IF NOT EXISTS directmessage (
            id {$pk},
            conversation_id INT NOT NULL,
            sender_id INT NOT NULL,
            sender_role VARCHAR(50) NOT NULL,
            recipient_id INT NOT NULL,
            recipient_role VARCHAR(50) NOT NULL,
            message TEXT NOT NULL,
            is_read TINYINT(1) DEFAULT 0,
            created_at DATETIME NULL
        )");

        R::exec("CREATE TABLE IF NOT EXISTS forumreaction (
            id {$pk},
            thread_id INT NULL,
            reply_id INT NULL,
            user_id INT NOT NULL,
            user_role VARCHAR(50) NOT NULL,
            reaction_type VARCHAR(50) DEFAULT 'like',
            created_at DATETIME NULL
        )");

        R::exec("CREATE TABLE IF NOT EXISTS forumreport (
            id {$pk},
            thread_id INT NULL,
            reply_id INT NULL,
            reporter_id INT NOT NULL,
            reporter_role VARCHAR(50) NOT NULL,
            reason VARCHAR(191) NOT NULL,
            details TEXT NULL,
            status VARCHAR(50) DEFAULT 'pending',
            created_at DATETIME NULL
        )");

        // Add teacher table privacy columns if missing (safe execution)
        try {
            R::exec("ALTER TABLE teacher ADD COLUMN profile_visibility VARCHAR(50) DEFAULT 'schools_only'");
        } catch (\Throwable $ignored) {
        }
        try {
            R::exec("ALTER TABLE teacher ADD COLUMN forum_alias VARCHAR(100) NULL");
        } catch (\Throwable $ignored) {
        }
        try {
            R::exec("ALTER TABLE teacher ADD COLUMN allow_direct_messages TINYINT(1) DEFAULT 1");
        } catch (\Throwable $ignored) {
        }

        // Add attachment columns to forumthread & directmessage if missing
        $attachmentCols = [
            'attachment_url' => 'VARCHAR(255) NULL',
            'attachment_type' => 'VARCHAR(50) NULL',
            'attachment_name' => 'VARCHAR(255) NULL',
            'attachment_size' => 'VARCHAR(50) NULL'
        ];
        foreach ($attachmentCols as $col => $typeDef) {
            try {
                R::exec("ALTER TABLE forumthread ADD COLUMN {$col} {$typeDef}");
            } catch (\Throwable $ignored) {
            }
            try {
                R::exec("ALTER TABLE directmessage ADD COLUMN {$col} {$typeDef}");
            } catch (\Throwable $ignored) {
            }
        }

        // Add school created_at column if missing and backfill
        try {
            R::exec("ALTER TABLE school ADD COLUMN created_at DATETIME NULL");
        } catch (\Throwable $ignored) {
        }
        try {
            R::exec("UPDATE school SET created_at = NOW() WHERE created_at IS NULL OR created_at = '0000-00-00 00:00:00' OR created_at = ''");
        } catch (\Throwable $ignored) {
        }

        // Guarantee all default forum categories exist
        $defaultCategories = [
            [
                'name' => 'General Chat',
                'slug' => 'general-chat',
                'description' => 'General teacher discussions, daily advice, wellness, and community networking.',
                'icon' => 'fa-comments',
                'sort_order' => 1
            ],
            [
                'name' => 'TSC Swaps & Transfers',
                'slug' => 'tsc-swaps',
                'description' => 'Transfer swap requests across counties, replacement stations, and relocation matching.',
                'icon' => 'fa-landmark',
                'sort_order' => 2
            ],
            [
                'name' => 'Teaching Practice & Internships',
                'slug' => 'tp-internships',
                'description' => 'Guidance, TP letters, university placement coordination, and mentoring.',
                'icon' => 'fa-graduation-cap',
                'sort_order' => 3
            ],
            [
                'name' => 'CBC & Curriculum Exchange',
                'slug' => 'cbc-curriculum',
                'description' => 'Schemes of work, lesson plans, assessment materials, and pedagogical methodologies.',
                'icon' => 'fa-book-open',
                'sort_order' => 4
            ],
            [
                'name' => 'Job Opportunities & Interviews',
                'slug' => 'job-opportunities',
                'description' => 'Private school hiring insights, BOM openings, interview preparation, and salary guidance.',
                'icon' => 'fa-briefcase',
                'sort_order' => 5
            ]
        ];

        foreach ($defaultCategories as $catData) {
            $existing = R::findOne('forumcategory', 'slug = ?', [$catData['slug']]);
            if (!$existing) {
                $newCat = R::dispense('forumcategory');
                $newCat->name = $catData['name'];
                $newCat->slug = $catData['slug'];
                $newCat->description = $catData['description'];
                $newCat->icon = $catData['icon'];
                $newCat->sort_order = $catData['sort_order'];
                $newCat->threads_count = 0;
                $newCat->replies_count = 0;
                $newCat->created_at = date('Y-m-d H:i:s');
                R::store($newCat);
            }
        }

        // Migrate legacy category slug if present
        try {
            R::exec("UPDATE forumcategory SET name = 'General Chat', slug = 'general-chat', description = 'General teacher discussions, daily advice, wellness, and community networking.' WHERE slug = 'staffroom-lounge'");
        } catch (\Throwable $ignored) {
        }
    } catch (\Throwable $e) {
        error_log("init_forum_and_messaging_schema error: " . $e->getMessage());
    }
}

/**
 * Fetch all forum categories sorted by display order.
 */
function forum_get_categories()
{
    if (!class_exists('R') || !R::testConnection()) {
        return [];
    }
    init_forum_and_messaging_schema();
    return R::findAll('forumcategory', 'ORDER BY sort_order ASC');
}

/**
 * Helper to determine if viewer can view full teacher profile based on privacy settings.
 */
function teacher_can_view_profile($viewerUser, $teacherBean)
{
    if (!$teacherBean || !$teacherBean->id) {
        return false;
    }

    // Owner always sees own profile
    if (!empty($viewerUser['user_id']) && ($viewerUser['role'] ?? '') === 'teacher' && (int) $viewerUser['user_id'] === (int) $teacherBean->id) {
        return true;
    }

    // Admins always have access
    if (!empty($viewerUser['role']) && $viewerUser['role'] === 'admin') {
        return true;
    }

    $visibility = $teacherBean->profile_visibility ?? 'schools_only';

    // Strictly private
    if ($visibility === 'private') {
        return false;
    }

    // Schools only
    if ($visibility === 'schools_only') {
        return (!empty($viewerUser['role']) && $viewerUser['role'] === 'school');
    }

    // Public
    return true;
}

/**
 * Get privacy-safe author display details for forum and messaging.
 */
function forum_get_author_display($userId, $userRole = 'teacher')
{
    $default = [
        'display_name' => 'Teacher',
        'sub_text' => 'Teacher',
        'county' => 'Kenya',
        'is_private' => 1,
        'initial' => 'E',
        'verified' => false
    ];

    if (!class_exists('R') || !R::testConnection() || !$userId) {
        return $default;
    }

    try {
        if ($userRole === 'admin') {
            return [
                'display_name' => 'Mwalimu Staff',
                'sub_text' => 'Administrator',
                'county' => 'Official',
                'is_private' => 0,
                'initial' => 'M',
                'verified' => true
            ];
        }

        if ($userRole === 'school') {
            $school = R::load('school', (int) $userId);
            if ($school && $school->id) {
                return [
                    'display_name' => $school->name ?: 'School Administration',
                    'sub_text' => 'Institution',
                    'county' => $school->county ?: 'Kenya',
                    'is_private' => 0,
                    'initial' => strtoupper(substr($school->name ?: 'S', 0, 1)),
                    'verified' => true
                ];
            }
        }

        if ($userRole === 'teacher') {
            $teacher = R::load('teacher', (int) $userId);
            if ($teacher && $teacher->id) {
                $isPrivate = in_array($teacher->profile_visibility ?? 'schools_only', ['schools_only', 'private']);

                // Display name: use alias if set, otherwise formatted name
                $name = !empty($teacher->forum_alias) ? $teacher->forum_alias : ($teacher->name ?: 'Teacher');
                $initial = strtoupper(substr($name, 0, 1));

                return [
                    'display_name' => $name,
                    'sub_text' => $teacher->teaching_subjects ?: ($teacher->qualification ?: 'Teacher'),
                    'county' => $teacher->county ?: 'Kenya',
                    'is_private' => $isPrivate ? 1 : 0,
                    'initial' => $initial,
                    'verified' => (($teacher->verification_status ?? '') === 'verified')
                ];
            }
        }
    } catch (\Throwable $e) {
        error_log("forum_get_author_display error: " . $e->getMessage());
    }

    return $default;
}

/**
 * Get total unread direct messages for a given user.
 */
function get_unread_message_count($userId, $userRole)
{
    if (!class_exists('R') || !R::testConnection() || !$userId) {
        return 0;
    }

    try {
        return (int) R::count('directmessage', 'recipient_id = ? AND recipient_role = ? AND is_read = 0', [(int) $userId, $userRole]);
    } catch (\Throwable $e) {
        return 0;
    }
}

/**
 * Get or create a direct 1-on-1 conversation thread between two users.
 */
function get_or_create_conversation($user1Id, $user1Role, $user2Id, $user2Role)
{
    if (!class_exists('R') || !R::testConnection()) {
        return null;
    }

    try {
        // Find existing conversation in either order
        $conv = R::findOne('directconversation', '
            (user1_id = ? AND user1_role = ? AND user2_id = ? AND user2_role = ?)
            OR
            (user1_id = ? AND user1_role = ? AND user2_id = ? AND user2_role = ?)
        ', [
            (int) $user1Id,
            $user1Role,
            (int) $user2Id,
            $user2Role,
            (int) $user2Id,
            $user2Role,
            (int) $user1Id,
            $user1Role
        ]);

        if (!$conv || !$conv->id) {
            $conv = R::dispense('directconversation');
            $conv->user1_id = (int) $user1Id;
            $conv->user1_role = $user1Role;
            $conv->user2_id = (int) $user2Id;
            $conv->user2_role = $user2Role;
            $conv->last_message_at = date('Y-m-d H:i:s');
            $conv->created_at = date('Y-m-d H:i:s');
            R::store($conv);
        }

        return $conv;
    } catch (\Throwable $e) {
        error_log("get_or_create_conversation error: " . $e->getMessage());
        return null;
    }
}

/**
 * Validate and securely store chat attachments (Document, Image, Audio)
 */
function chat_validate_and_store_attachment($file, $expectedType = '')
{
    if (empty($file) || !isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        $errMap = [
            UPLOAD_ERR_INI_SIZE => 'File exceeds upload_max_filesize directive in php.ini.',
            UPLOAD_ERR_FORM_SIZE => 'File exceeds MAX_FILE_SIZE specified in the form.',
            UPLOAD_ERR_PARTIAL => 'The uploaded file was only partially uploaded.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing a temporary folder.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.'
        ];
        return ['success' => false, 'error' => $errMap[$file['error'] ?? 0] ?? 'File upload error.'];
    }

    // 10MB Max Size Limit
    $maxBytes = 10 * 1024 * 1024;
    if ($file['size'] > $maxBytes) {
        return ['success' => false, 'error' => 'File exceeds maximum 10MB size limit.'];
    }

    $tmpPath = $file['tmp_name'];
    $origName = basename($file['name']);
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

    // Determine MIME type using finfo binary inspect
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = $finfo ? finfo_file($finfo, $tmpPath) : mime_content_type($tmpPath);
    if ($finfo) {
        finfo_close($finfo);
    }

    $allowedMimes = [
        // Images
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        // Audio
        'mp3' => ['audio/mpeg', 'audio/mp3'],
        'wav' => ['audio/wav', 'audio/x-wav'],
        'm4a' => ['audio/mp4', 'audio/x-m4a', 'audio/aac'],
        'ogg' => ['audio/ogg', 'application/ogg'],
        // Documents
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'doc' => ['application/msword', 'application/vnd.ms-word'],
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'ppt' => 'application/vnd.ms-powerpoint',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xls' => 'application/vnd.ms-excel',
        'txt' => ['text/plain', 'text/x-plain'],
        'csv' => ['text/csv', 'text/plain', 'application/vnd.ms-excel']
    ];

    // Disallowed dangerous extensions
    $dangerous = ['php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'phps', 'cgi', 'pl', 'asp', 'aspx', 'jsp', 'sh', 'exe', 'bat', 'cmd', 'js', 'py', 'htaccess', 'phar'];
    if (in_array($ext, $dangerous, true)) {
        return ['success' => false, 'error' => 'Executable file type is not allowed for security reasons.'];
    }

    if (!isset($allowedMimes[$ext])) {
        return ['success' => false, 'error' => 'Unsupported file format (.' . $ext . '). Allowed formats: PDF, DOCX, PPTX, XLSX, TXT, PNG, JPG, MP3, WAV, M4A, OGG.'];
    }

    // Validate MIME match
    $expectedMime = $allowedMimes[$ext];
    $mimeMatches = is_array($expectedMime) ? in_array($mimeType, $expectedMime, true) : ($mimeType === $expectedMime);
    if (!$mimeMatches) {
        return ['success' => false, 'error' => "File content does not match its extension (Detected MIME: {$mimeType})."];
    }

    // Determine category
    $mediaCategory = 'document';
    if (strpos($mimeType, 'image/') === 0) {
        $mediaCategory = 'image';
    } elseif (strpos($mimeType, 'audio/') === 0 || $ext === 'ogg' || $ext === 'm4a') {
        $mediaCategory = 'audio';
    }

    // Format human readable size
    $bytes = (int) $file['size'];
    if ($bytes >= 1048576) {
        $formattedSize = number_format($bytes / 1048576, 1) . ' MB';
    } else {
        $formattedSize = max(1, round($bytes / 1024)) . ' KB';
    }

    // Create target directory if needed
    $uploadDir = __DIR__ . '/uploads/chat';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }

    $uniqueName = 'chat_' . $mediaCategory . '_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $targetPath = $uploadDir . '/' . $uniqueName;
    $saved = is_uploaded_file($tmpPath) ? move_uploaded_file($tmpPath, $targetPath) : (@copy($tmpPath, $targetPath) || @rename($tmpPath, $targetPath));
    if (!$saved) {
        return ['success' => false, 'error' => 'Failed to save uploaded file to storage.'];
    }

    return [
        'success' => true,
        'url' => '/uploads/chat/' . $uniqueName,
        'type' => $mediaCategory,
        'name' => htmlspecialchars($origName, ENT_QUOTES, 'UTF-8'),
        'size' => $formattedSize
    ];
}

// -------------------------------------------------------------------
// E-Library & Teaching Resources Hub Helpers & Schema
// -------------------------------------------------------------------

/**
 * Ensure E-Library tables exist in RedBeanPHP
 */
function init_elibrary_schema()
{
    static $initialized = false;
    if ($initialized)
        return;
    $initialized = true;

    try {
        if (class_exists('R')) {
            R::freeze(false);
        }
    } catch (Exception $e) {
        error_log("init_elibrary_schema notice: " . $e->getMessage());
    }
}

/**
 * Get available download unlocks balance for a teacher or school
 */
function get_user_elibrary_credits($userType, $userId)
{
    $userId = (int) $userId;
    if ($userId <= 0 || !in_array($userType, ['teacher', 'school'])) {
        return 0;
    }
    try {
        $credit = R::findOne('resource_credit', ' user_type = ? AND user_id = ? ', [$userType, $userId]);
        return $credit ? (int) $credit->unlocks_balance : 0;
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Award download unlocks to a teacher or school (default 3 unlocks per approved upload)
 */
function award_user_elibrary_credits($userType, $userId, $credits = 3)
{
    $userId = (int) $userId;
    $credits = (int) $credits;
    if ($userId <= 0 || !in_array($userType, ['teacher', 'school']) || $credits <= 0) {
        return false;
    }
    try {
        $credit = R::findOne('resource_credit', ' user_type = ? AND user_id = ? ', [$userType, $userId]);
        if (!$credit) {
            $credit = R::dispense('resource_credit');
            $credit->user_type = $userType;
            $credit->user_id = $userId;
            $credit->unlocks_balance = 0;
            $credit->total_uploads_approved = 0;
        }
        $credit->unlocks_balance = (int) $credit->unlocks_balance + $credits;
        $credit->total_uploads_approved = (int) $credit->total_uploads_approved + 1;
        $credit->updated_at = date('Y-m-d H:i:s');
        R::store($credit);
        return true;
    } catch (Exception $e) {
        error_log("award_user_elibrary_credits error: " . $e->getMessage());
        return false;
    }
}

/**
 * Deduct 1 download unlock when downloading a paid material
 */
function deduct_user_elibrary_credit($userType, $userId, $resourceId)
{
    $userId = (int) $userId;
    $resourceId = (int) $resourceId;
    if ($userId <= 0 || !in_array($userType, ['teacher', 'school'])) {
        return false;
    }
    try {
        $credit = R::findOne('resource_credit', ' user_type = ? AND user_id = ? ', [$userType, $userId]);
        if (!$credit || (int) $credit->unlocks_balance <= 0) {
            return false;
        }
        $credit->unlocks_balance = max(0, (int) $credit->unlocks_balance - 1);
        $credit->updated_at = date('Y-m-d H:i:s');
        R::store($credit);

        // Record access
        record_resource_access($resourceId, $userType, $userId, null, 'credit_unlock', 0.00, 'CREDIT_UNLOCK');
        return true;
    } catch (Exception $e) {
        error_log("deduct_user_elibrary_credit error: " . $e->getMessage());
        return false;
    }
}

/**
 * Check if a user/guest has already purchased, unlocked, or authored this resource
 */
function user_has_unlocked_resource($resourceId, $userId = null, $userType = null, $userEmail = null)
{
    $resourceId = (int) $resourceId;
    if ($resourceId <= 0)
        return false;

    try {
        $resource = R::load('resource', $resourceId);
        if (!$resource || !$resource->id)
            return false;

        // Free resources are unlocked for everyone
        if ((float) $resource->price <= 0)
            return true;

        // Author always has access to their own materials
        if ($userId && $userType && (string) $resource->uploader_type === (string) $userType && (int) $resource->uploader_id === (int) $userId) {
            return true;
        }

        // Check user ID log
        if ($userId && $userType) {
            $log = R::findOne('resource_access_log', ' resource_id = ? AND user_type = ? AND user_id = ? ', [$resourceId, $userType, (int) $userId]);
            if ($log && $log->id)
                return true;
        }

        // Check guest email log
        if (!empty($userEmail)) {
            $logEmail = R::findOne('resource_access_log', ' resource_id = ? AND user_email = ? ', [$resourceId, trim(strtolower($userEmail))]);
            if ($logEmail && $logEmail->id)
                return true;
        }

        // Check session unlock token for instant post-payment access
        if (isset($_SESSION['elibrary_unlocked_' . $resourceId]) && $_SESSION['elibrary_unlocked_' . $resourceId] === true) {
            return true;
        }

        return false;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Record an access/purchase log entry
 */
function record_resource_access($resourceId, $userType = 'guest', $userId = null, $userEmail = null, $accessType = 'free_download', $amountPaid = 0.00, $paymentRef = null)
{
    $resourceId = (int) $resourceId;
    if ($resourceId <= 0)
        return false;

    try {
        $log = R::dispense('resource_access_log');
        $log->resource_id = $resourceId;
        $log->user_type = $userType ?: 'guest';
        $log->user_id = $userId ? (int) $userId : null;
        $log->user_email = $userEmail ? trim(strtolower($userEmail)) : null;
        $log->access_type = $accessType;
        $log->amount_paid = (float) $amountPaid;
        $log->payment_ref = $paymentRef;
        $log->created_at = date('Y-m-d H:i:s');
        R::store($log);

        // Increment resource download counter
        $resource = R::load('resource', $resourceId);
        if ($resource && $resource->id) {
            $resource->download_count = (int) $resource->download_count + 1;
            R::store($resource);
        }

        // Save session flag for immediate seamless download
        $_SESSION['elibrary_unlocked_' . $resourceId] = true;
        return true;
    } catch (Exception $e) {
        error_log("record_resource_access error: " . $e->getMessage());
        return false;
    }
}

/**
 * Format bytes to readable size
 */
function format_elibrary_file_size($bytes)
{
    $bytes = (int) $bytes;
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    } elseif ($bytes >= 1024) {
        return round($bytes / 1024) . ' KB';
    }
    return $bytes . ' B';
}

/**
 * Secure file upload validator for E-Library documents
 */
function validate_and_upload_elibrary_file($fileArray)
{
    if (empty($fileArray) || !isset($fileArray['error']) || $fileArray['error'] !== UPLOAD_ERR_OK) {
        $errMap = [
            UPLOAD_ERR_INI_SIZE => 'Uploaded file exceeds server upload size limit.',
            UPLOAD_ERR_FORM_SIZE => 'Uploaded file exceeds form maximum size.',
            UPLOAD_ERR_PARTIAL => 'File was only partially uploaded.',
            UPLOAD_ERR_NO_FILE => 'No file was selected.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.'
        ];
        return ['success' => false, 'error' => $errMap[$fileArray['error'] ?? 0] ?? 'File upload error.'];
    }

    $tmpPath = $fileArray['tmp_name'];
    $origName = $fileArray['name'];
    $fileSize = (int) $fileArray['size'];

    // 1. File Size Constraints (Min 10KB, Max 30MB)
    if ($fileSize < 10 * 1024) {
        return ['success' => false, 'error' => 'File size is too small. Please ensure you upload complete, substantive documents.'];
    }
    if ($fileSize > 30 * 1024 * 1024) {
        return ['success' => false, 'error' => 'File exceeds maximum allowed size of 30 MB.'];
    }

    // 2. Extension validation
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $allowedExts = ['pdf', 'docx', 'doc', 'pptx', 'ppt', 'zip'];
    if (!in_array($ext, $allowedExts, true)) {
        return ['success' => false, 'error' => 'Invalid file format. Allowed formats: PDF (.pdf), Word (.docx, .doc), PowerPoint (.pptx), or Archive (.zip).'];
    }

    // 3. MIME type inspection
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $detectedMime = finfo_file($finfo, $tmpPath);
    finfo_close($finfo);

    $validMimes = [
        'application/pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.ms-powerpoint',
        'application/zip',
        'application/x-zip-compressed',
        'application/octet-stream'
    ];

    if (!in_array($detectedMime, $validMimes, true)) {
        return ['success' => false, 'error' => "Unsupported file contents (Detected MIME: {$detectedMime}). Please upload a valid document."];
    }

    // 4. Create safe directory
    $yearMonth = date('Y/m');
    $uploadDir = __DIR__ . '/uploads/elibrary/' . $yearMonth;
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }

    // 5. Unique safe filename
    $cleanBase = preg_replace('/[^a-zA-Z0-9_\-]/', '_', pathinfo($origName, PATHINFO_FILENAME));
    $cleanBase = substr($cleanBase, 0, 40);
    $uniqueName = 'res_' . time() . '_' . bin2hex(random_bytes(4)) . '_' . $cleanBase . '.' . $ext;
    $targetPath = $uploadDir . '/' . $uniqueName;

    $saved = is_uploaded_file($tmpPath) ? move_uploaded_file($tmpPath, $targetPath) : (@copy($tmpPath, $targetPath) || @rename($tmpPath, $targetPath));
    if (!$saved) {
        return ['success' => false, 'error' => 'Failed to save document to server storage.'];
    }

    return [
        'success' => true,
        'file_path' => '/uploads/elibrary/' . $yearMonth . '/' . $uniqueName,
        'file_type' => $ext,
        'file_size' => $fileSize,
        'file_name' => $origName
    ];
}

/**
 * Resolves physical file path for E-Library resources across local, uploads, and server library directories
 */
function resolve_elibrary_file_path($filePath)
{
    if (empty($filePath))
        return null;

    $normalized = str_replace('\\', '/', $filePath);
    $trimmed = ltrim($normalized, '/');
    $basename = basename($normalized);

    $candidates = [
        __DIR__ . '/' . $trimmed,
        __DIR__ . '/../' . $trimmed,
        __DIR__ . '/public_html/' . $trimmed,
        __DIR__ . '/../public_html/' . $trimmed,
        __DIR__ . '/uploads/elibrary/' . $basename,
        __DIR__ . '/../uploads/elibrary/' . $basename,
        __DIR__ . '/library/' . $trimmed,
        __DIR__ . '/../library/' . $trimmed,
        __DIR__ . '/library/' . $basename,
        __DIR__ . '/../library/' . $basename,
    ];

    if (!empty($_SERVER['DOCUMENT_ROOT'])) {
        $docRoot = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']), '/');
        $candidates[] = $docRoot . '/' . $trimmed;
        $candidates[] = $docRoot . '/library/' . $trimmed;
        $candidates[] = $docRoot . '/uploads/elibrary/' . $basename;
    }

    foreach ($candidates as $cand) {
        if (!empty($cand) && file_exists($cand) && is_file($cand)) {
            return realpath($cand);
        }
    }

    return null;
}

/**
 * Sends transactional email with secure download links upon completed purchase
 */
function send_elibrary_purchase_email($toEmail, $resources, $paymentRef = '')
{
    if (empty($toEmail) || !filter_var($toEmail, FILTER_VALIDATE_EMAIL) || empty($resources)) {
        return false;
    }

    if (!is_array($resources)) {
        $resources = [$resources];
    }

    $appUrl = env('APP_URL', 'https://mwalimu.info');
    if (!empty($_SERVER['HTTP_HOST'])) {
        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
        $appUrl = $protocol . $_SERVER['HTTP_HOST'];
    }

    $itemsHtml = '';
    foreach ($resources as $res) {
        $dlLink = rtrim($appUrl, '/') . '/elibrary/download?id=' . $res->id . '&ref=' . urlencode($paymentRef) . '&email=' . urlencode($toEmail);
        $itemsHtml .= '
        <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 16px; margin-bottom: 12px;">
            <div style="font-weight: 700; color: #0f172a; font-size: 15px; margin-bottom: 4px;">' . htmlspecialchars($res->title) . '</div>
            <div style="font-size: 13px; color: #64748b; margin-bottom: 10px;">' . htmlspecialchars($res->grade_level) . ' &bull; ' . htmlspecialchars($res->subject) . ' &bull; ' . htmlspecialchars($res->category) . '</div>
            <a href="' . $dlLink . '" style="display: inline-block; background: #0f766e; color: #ffffff; text-decoration: none; padding: 8px 16px; border-radius: 6px; font-weight: 700; font-size: 13px;">Download File</a>
        </div>';
    }

    $subject = 'Your Teaching Resources Download Links - Mwalimu E-Library';
    $htmlBody = '
    <div style="font-family: -apple-system, BlinkMacSystemFont, Segoe UI, Roboto, sans-serif; max-width: 600px; margin: 0 auto; padding: 24px; background: #f8fafc; color: #1e293b; border-radius: 12px; border: 1px solid #e2e8f0;">
        <div style="text-align: center; margin-bottom: 24px;">
            <div style="font-size: 20px; font-weight: 900; color: #0f172a;">Mwalimu Link</div>
            <div style="font-size: 13px; color: #64748b; font-weight: 600;">E-Library & Teaching Resources Hub</div>
        </div>
        <div style="background: #ffffff; border-radius: 10px; padding: 20px; border: 1px solid #e2e8f0; margin-bottom: 20px;">
            <h2 style="font-size: 17px; font-weight: 800; color: #0f172a; margin-top: 0; margin-bottom: 10px;">Thank you for your order!</h2>
            <p style="font-size: 14px; color: #475569; line-height: 1.5; margin-bottom: 16px;">
                Your M-Pesa payment (' . htmlspecialchars($paymentRef ?: 'CONFIRMED') . ') has been verified. You can access and download your resources below at any time:
            </p>
            ' . $itemsHtml . '
        </div>
        <div style="font-size: 12px; color: #94a3b8; text-align: center; line-height: 1.4;">
            If you need any assistance with your order, reply to this email or contact support at infomwalimulink@gmail.com.<br>
            &copy; ' . date('Y') . ' Mwalimu Link. All rights reserved.
        </div>
    </div>';

    return send_system_email($toEmail, '', $subject, $htmlBody);
}











