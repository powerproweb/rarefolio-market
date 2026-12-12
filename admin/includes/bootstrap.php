<?php
/**
 * Bootstrap for every admin page.
 *
 * Loads config, verifies basic-auth credentials from .env, exposes $pdo.
 * This is intentionally minimal for Phase 1 — replace with a real
 * auth system (Laravel Sanctum, passkeys, etc.) before going public.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../src/Config.php';
require_once __DIR__ . '/../../src/Db.php';
require_once __DIR__ . '/../../src/Blockfrost/Client.php';
require_once __DIR__ . '/../../src/Cip25/Validator.php';
require_once __DIR__ . '/../../src/Sidecar/Client.php';
require_once __DIR__ . '/auth.php';

use RareFolio\Config;
use RareFolio\Db;
use RareFolio\Auth;

Config::load(__DIR__ . '/../../.env');

// Session-based gate. If not logged in, redirect to /admin/login.php.
Auth::requireLogin();

// CSRF: every state-changing admin request is a POST carrying the session
// token, either as a form field (csrf) or an X-CSRF-Token header (fetch/JSON).
if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // A body over post_max_size arrives with $_POST empty: say so, not "bad CSRF".
    $postMax = ini_parse_quantity((string) ini_get('post_max_size'));
    if ($postMax > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $postMax) {
        http_response_code(413);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Upload too large (limit ' . ini_get('post_max_size') . '). Use a smaller file.';
        exit;
    }
    $submittedCsrf = (string) ($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!Auth::checkCsrf($submittedCsrf)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Invalid or missing CSRF token. Reload the page and try again.';
        exit;
    }
}

$pdo = Db::pdo();

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Hidden CSRF input for every admin POST form. */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(Auth::csrfToken()) . '">';
}
