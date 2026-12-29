<?php
// Let PHP built-in server serve static files (images, css, js) directly
if (php_sapi_name() === 'cli-server') {
    $reqPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $filePath = __DIR__ . $reqPath;
    if ($reqPath !== '/' && $reqPath !== '/index.php' && is_file($filePath) && !str_ends_with($filePath, '.php')) {
        return false;
    }
}

if (!function_exists('redirectTohttps')) {
    function redirectTohttps()
    {
        $host = $_SERVER['HTTP_HOST'] ?? '';
        // Skip HTTPS redirect on local development
        if (str_contains($host, 'localhost') || str_contains($host, '127.0.0.1')) {
            return;
        }
        $isWww = stripos($host, 'www.') === 0;
        $targetHost = $isWww ? substr($host, 4) : $host;
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
        if (!$isHttps || $isWww) {
            $redirect = "https://" . $targetHost . ($_SERVER['REQUEST_URI'] ?? '/');
            header("Location: $redirect", true, 301);
            exit();
        }
    }
}

redirectTohttps();
// Load environment configuration
require_once 'config.php';

// Configure error reporting
if (env('APP_DEBUG', 'false') === 'true') {
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', 0);
    ini_set('display_startup_errors', 0);
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
}

// Initialize secure session
init_session();

ob_start(); // Start output buffering

// Include RedBeanPHP
require_once 'rb.php';

/** Custom Formatter to Allow Underscores in RedBeanPHP */
class UnderscoreFormatter
{
    public function formatBeanTable($beanType)
    {
        return $beanType;
    }
    public function formatBeanID($beanType)
    {
        return 'id';
    }
    public function formatBeanForeignKey($beanType)
    {
        return $beanType . '_id';
    }
}

R::ext('formatter', function () {
    return new UnderscoreFormatter();
});

// Setup Database (MySQL or SQLite)
$dbDriver = env('DB_CONNECTION', 'sqlite');

if ($dbDriver === 'mysql') {
    $dbHost = env('DB_HOST', 'localhost');
    $dbPort = env('DB_PORT', '3306');
    $dbName = env('DB_DATABASE', 'mwalimu');
    $dbUser = env('DB_USERNAME', 'root');
    $dbPass = env('DB_PASSWORD', '');

    R::setup("mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass);
} else {
    $dbPath = __DIR__ . '/' . env('DB_PATH', 'data/mwalimu.db');
    R::setup("sqlite:$dbPath");
}

// Ensure forum & messaging tables exist
if (function_exists('init_forum_and_messaging_schema')) {
    init_forum_and_messaging_schema();
}

// Unfreeze RedBean so tables and columns are created and adapted dynamically without crashing
R::freeze(false);

// -------------------------------------------------------------------
// Clean URL Routing Engine
// -------------------------------------------------------------------

// Determine request URI path
$requestUri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$requestUri = trim($requestUri, '/');
if (str_ends_with($requestUri, 'index.php')) {
    $requestUri = substr($requestUri, 0, -9);
    $requestUri = trim($requestUri, '/');
}

$action = $_GET['action'] ?? null;
$isSitemapRoute = in_array($requestUri, [
    'sitemap.xml',
    'sitemaps.xml',
    'sitemap_index.xml',
    'sitemap-pages.xml',
    'sitemap-jobs.xml',
    'sitemap-schools.xml',
    'sitemap-resources.xml'
]) || str_starts_with($requestUri, 'sitemap');

$isApiRoute = str_starts_with($requestUri, 'api/') || (!empty($action) && str_starts_with($action, 'api/')) || $isSitemapRoute;

// 301-redirect duplicate alias routes to their canonical paths (GET requests only)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && empty($action)) {
    $aliasRedirects = [
        'home' => '/',
        'blog' => '/publications',
        'blog/view' => '/publications/view',
        'resources' => '/elibrary',
        'resources/view' => '/elibrary/view',
        'privacy' => '/privacy-policy',
        'terms' => '/terms-and-conditions',
    ];
    if (isset($aliasRedirects[$requestUri])) {
        $qs = !empty($_SERVER['QUERY_STRING']) ? ('?' . $_SERVER['QUERY_STRING']) : '';
        header('Location: ' . $aliasRedirects[$requestUri] . $qs, true, 301);
        exit();
    }
}

// Dynamic SEO & Social Graph Engine
require_once __DIR__ . '/services/SeoService.php';
$seoData = SeoService::resolve($requestUri, $_GET);
$GLOBALS['pageTitle'] = $seoData['title'];
$GLOBALS['metaDescription'] = $seoData['description'];
$GLOBALS['canonicalUrl'] = $seoData['canonical_url'];
$GLOBALS['robotsMeta'] = $seoData['robots'] ?? 'index, follow';
$GLOBALS['ogTags'] = $seoData['og_tags'];
$GLOBALS['seoSchemas'] = $seoData['schemas'];

if (!$isApiRoute && str_contains($GLOBALS['robotsMeta'], 'noindex') && !headers_sent()) {
    header('X-Robots-Tag: ' . $GLOBALS['robotsMeta']);
}

// Stop impersonation shortcut before rendering any HTML
if ($requestUri === 'admin/stop-impersonate' || ($action === 'admin/stop-impersonate') || ($action === 'stop' && str_contains($requestUri, 'impersonate'))) {
    if (function_exists('admin_stop_impersonation')) {
        admin_stop_impersonation();
    }
    header("Location: /admin/dashboard");
    exit();
}

if (!$isApiRoute) {
    require 'header.php';
}

// Map clean modern URLs to view files
$modernRoutes = [
    '' => 'views/landing.php',
    'home' => 'views/landing.php',
    'about' => 'views/about_us.php',
    'contacts' => 'views/contacts.php',
    'faqs' => 'views/faqs.php',
    'faqs-overseas' => 'views/faqs-on-teaching-overseas.php',
    'privacy' => 'views/privacy_policy.php',
    'privacy-policy' => 'views/privacy_policy.php',
    'unsubscribe' => 'views/unsubscribe.php',
    'terms' => 'views/terms_and_conditions.php',
    'terms-and-conditions' => 'views/terms_and_conditions.php',
    'publications' => 'views/publications.php',
    'publications/view' => 'views/publications_view.php',
    'news' => 'views/news.php',
    'blog' => 'views/publications.php',
    'blog/view' => 'views/publications_view.php',
    'blog/admin' => 'views/blog_admin.php',

    // Authentication & Registration
    'login' => (isset($_GET['role']) && $_GET['role'] === 'school') ? 'views/school_login.php' : 'views/teacher_login.php',
    'login/teacher' => 'views/teacher_login.php',
    'login/school' => 'views/school_login.php',
    'login/admin' => 'views/admin_login.php',
    'logout' => 'views/logout.php',
    'register' => 'views/register_choice.php',
    'register/teacher' => 'views/teacher_register.php',
    'register/school' => 'views/school_register.php',
    'reset-password/teacher' => 'views/reset_teacher_password.php',
    'reset-password/school' => 'views/reset_school_password.php',

    // Public Teaching Vacancies (Open to all visitors & search engines)
    'jobs' => 'views/jobs_search.php',
    'jobs/view' => 'views/job_view.php',
    'sitemap.xml' => 'views/sitemap.php',
    'sitemaps.xml' => 'views/sitemap.php',
    'sitemap_index.xml' => 'views/sitemap.php',
    'sitemap-pages.xml' => 'views/sitemap.php',
    'sitemap-jobs.xml' => 'views/sitemap.php',
    'sitemap-schools.xml' => 'views/sitemap.php',
    'sitemap-resources.xml' => 'views/sitemap.php',

    // Dashboards & Portals
    'teacher/dashboard' => 'views/teacher_dashboard.php',
    'teacher/profile' => 'views/teacher_profile.php',
    'teacher/update' => 'views/teacher_update.php',
    'teacher/jobs' => 'views/teacher_job_search.php',
    'teacher/apply' => 'views/teacher_job_apply.php',
    'teacher/applications' => 'views/teacher_applications.php',
    'teacher/cv-builder' => 'views/teacher_cv_builder.php',
    'teacher/cv-preview' => 'views/teacher_cv_preview.php',
    'teacher/cv/preview' => 'views/teacher_cv_preview.php',
    'teacher/cv' => 'views/teacher_cv_preview.php',
    'tp-hub' => 'views/tp_hub.php',

    'school/dashboard' => 'views/school_dashboard.php',
    'school/update' => 'views/school_update.php',
    'school/profile' => 'views/school_update.php',
    'school/applicants' => 'views/school_applicants.php',
    'school/staff' => 'views/school_staff.php',
    'school/post-job' => 'views/school_post_job.php',
    'school/search-candidates' => 'views/school_search_candidate.php',
    // Payments & Subscriptions
    'schools/pay' => 'views/pay_directory_access.php',
    'directory/pay' => 'views/pay_directory_access.php',
    'payment/callback' => 'views/payment_callback.php',
    'school/subscribe' => 'views/school_subscribe.php',
    'school/pay' => 'views/pay_subscription.php',
    'school/callback' => 'views/subscription_callback.php',
    'staff-invitation' => 'views/staff_invitation.php',

    // Community Forum & Direct Messages
    'forum' => 'views/forum.php',
    'forum/category' => 'views/forum_category.php',
    'forum/thread' => 'views/forum_thread.php',
    'forum/create' => 'views/forum_create.php',
    'messages' => 'views/messages.php',
    'admin/forum' => 'views/admin_forum.php',

    // API & Webhooks
    'api/forum' => 'views/api_forum_action.php',
    'api/messages' => 'views/api_messages.php',
    'api/init-payment' => 'views/api_init_payment.php',
    'api/check-payment-status' => 'views/api_check_payment_status.php',
    'api/intasend-webhook' => 'views/api_intasend_webhook.php',
    'api/verification-callback' => 'views/api_verification_webhook.php',
    'api/cv-polish' => 'views/api_cv_polish.php',
    'api/verify-tsc' => 'views/api_verify_tsc.php',
    'verify-referee' => 'views/referee_endorse.php',

    'admin/dashboard' => 'views/admin_dashboard.php',
    'admin/verifications' => 'views/admin_verifications.php',
    'admin/teachers' => 'views/admin_teachers.php',
    'admin/schools' => 'views/admin_schools.php',
    'admin/jobs' => 'views/admin_jobs.php',
    'admin/aggregation' => 'views/admin_job_aggregation.php',
    'admin/publications' => 'views/blog_admin.php',
    'admin/audit' => 'views/admin_audit.php',
    'admin/audit-logs' => 'views/admin_audit.php',
    'admin/pricing' => 'views/admin_pricing.php',
    'admin/settings' => 'views/admin_pricing.php',
    'admin/transactions' => 'views/admin_transactions.php',
    'admin/impersonate' => 'views/admin_impersonate.php',
    'admin/stop-impersonate' => 'views/admin_impersonate.php',

    // E-Library & Curriculum Resources
    'elibrary' => 'views/elibrary_catalog.php',
    'elibrary/cart' => 'views/elibrary_cart.php',
    'elibrary/view' => 'views/elibrary_view.php',
    'elibrary/download' => 'views/elibrary_download.php',
    'elibrary/claim' => 'views/elibrary_claim.php',
    'resources' => 'views/elibrary_catalog.php',
    'resources/view' => 'views/elibrary_view.php',
    'teacher/elibrary' => 'views/teacher_elibrary.php',
    'school/elibrary' => 'views/school_elibrary.php',
    'admin/elibrary' => 'views/admin_elibrary.php',
    'api/elibrary' => 'views/api_elibrary.php',

    // School Directories
    'schools/public' => 'views/public_school_search.php',
    'schools/public/detail' => 'views/public_school_detail.php',
    'schools/private' => 'views/private_school_search.php',
    'schools/private/detail' => 'views/private_school_detail.php',
    'schools/international' => 'views/international_school_search.php',
    'schools/international/detail' => 'views/international_school_details.php',
];

// Legacy parameter fallback map
$legacyMap = [
    'landing' => 'views/landing.php',
    'teacher_register' => 'views/teacher_register.php',
    'school_register' => 'views/school_register.php',
    'teacher_login' => 'views/teacher_login.php',
    'school_login' => 'views/school_login.php',
    'dual_login' => 'views/dual_login.php',
    'teacher_dashboard' => 'views/teacher_dashboard.php',
    'school_dashboard' => 'views/school_dashboard.php',
    'admin_dashboard' => 'views/admin_dashboard.php',
    'admin_login' => 'views/admin_login.php',
    'public_school_search' => 'views/public_school_search.php',
    'private_school_search' => 'views/private_school_search.php',
    'international_school_search' => 'views/international_school_search.php',
    'school_search_candidate' => 'views/school_search_candidate.php',
    'pay_subscription' => 'views/pay_subscription.php',
    'subscription_callback' => 'views/subscription_callback.php',
    'reset_teacher_password' => 'views/reset_teacher_password.php',
    'reset_school_password' => 'views/reset_school_password.php',
    'logout' => 'views/logout.php'
];

// Fallback legacy action support for transition
$action = $_GET['action'] ?? null;
$viewFile = null;

if (!empty($action)) {
    if (isset($modernRoutes[$action])) {
        $viewFile = $modernRoutes[$action];
    } elseif (isset($legacyMap[$action])) {
        $viewFile = $legacyMap[$action];
    } else {
        $legacyFile = 'views/' . $action . '.php';
        if (file_exists(__DIR__ . '/' . $legacyFile)) {
            $viewFile = $legacyFile;
        }
    }
}

if (!$viewFile && array_key_exists($requestUri, $modernRoutes)) {
    $viewFile = $modernRoutes[$requestUri];
}

if ($viewFile && file_exists(__DIR__ . '/' . $viewFile)) {
    include __DIR__ . '/' . $viewFile;
} else {
    http_response_code(404);
    echo '<article class="container" style="max-width: 600px; margin: 3rem auto; text-align: center;">
        <div class="alert alert-error">
            <h2>404 - Page Not Found</h2>
            <p>The requested URL <code>/' . h($requestUri) . '</code> does not exist.</p>
            <a href="/" class="primary">Return to Home</a>
        </div>
    </article>';
}

if (!$isApiRoute) {
    require 'footer.php'; // Include footer at the end of every non-API page
}
ob_end_flush(); // Send the buffered content to the browser
?>