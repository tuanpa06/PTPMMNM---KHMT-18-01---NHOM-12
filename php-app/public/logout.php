<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/auth.php';

logout_user();

$redirect = trim((string) ($_GET['redirect'] ?? '/login.php'));
if (!str_starts_with($redirect, '/') || str_starts_with($redirect, '//')) {
    $redirect = '/login.php';
}

header('Location: ' . $redirect);
exit;
