<?php

declare(strict_types=1);

/**
 * Session Flash Notification Helpers
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'auth.php';

/**
 * Queue a flash notification message in the active PHP session.
 */
function flash_set(string $type, string $message): void
{
    auth_start_session();

    $allowedTypes = ['success', 'error', 'warning', 'info'];
    $safeType = in_array($type, $allowedTypes, true) ? $type : 'info';

    if (!isset($_SESSION['_flash']) || !is_array($_SESSION['_flash'])) {
        $_SESSION['_flash'] = [];
    }

    $_SESSION['_flash'][] = [
        'type'    => $safeType,
        'message' => trim($message),
    ];
}

/**
 * Check if any flash messages are waiting.
 */
function flash_has(): bool
{
    auth_start_session();
    return !empty($_SESSION['_flash']) && is_array($_SESSION['_flash']);
}

/**
 * Retrieve and immediately clear all queued flash messages.
 *
 * @return array<int, array{type:string,message:string}>
 */
function flash_get_all(): array
{
    auth_start_session();

    if (empty($_SESSION['_flash']) || !is_array($_SESSION['_flash'])) {
        return [];
    }

    $messages = $_SESSION['_flash'];
    unset($_SESSION['_flash']);

    return $messages;
}
