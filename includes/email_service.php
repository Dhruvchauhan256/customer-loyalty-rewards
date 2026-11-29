<?php

declare(strict_types=1);

/**
 * Email Delivery & Transactional Outbox Service (Task 16)
 *
 * Features:
 * - Environment-driven SMTP configuration (supports PHPMailer if installed via Composer,
 *   built-in socket SMTP client, safe 'log' development mode, and injectable mock transport for tests).
 * - Email address validation & email-header injection protection.
 * - Database-backed outbox & deduplication via `email_deliveries` table.
 * - Keeps SMTP delivery strictly outside critical DB transactions so SMTP outages never
 *   roll back or break customer/admin business workflows.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'email_templates.php';

/**
 * Load mail/SMTP configuration from environment variables (never hardcoded secrets).
 *
 * @return array{
 *   mode:string,
 *   host:string,
 *   port:int,
 *   username:string,
 *   password:string,
 *   encryption:string,
 *   from_address:string,
 *   from_name:string,
 *   log_file:string
 * }
 */
function email_get_config(): array
{
    $mode       = strtolower(trim((string) env_value('MAIL_MODE', 'log')));
    $host       = trim((string) env_value('SMTP_HOST', ''));
    $port       = env_int('SMTP_PORT', 587);
    $username   = trim((string) env_value('SMTP_USERNAME', ''));
    $password   = (string) env_value('SMTP_PASSWORD', '');
    $encryption = strtolower(trim((string) env_value('SMTP_ENCRYPTION', 'tls')));
    $fromAddr   = trim((string) env_value('MAIL_FROM_ADDRESS', 'noreply@verobox-dev.local'));
    $fromName   = trim((string) env_value('MAIL_FROM_NAME', (string) env_value('APP_NAME', 'VeroBox Rewards')));

    if (!in_array($mode, ['log', 'smtp'], true)) {
        $mode = 'log';
    }
    if (!in_array($encryption, ['tls', 'ssl', 'none', ''], true)) {
        $encryption = 'tls';
    }

    return [
        'mode'         => $mode,
        'host'         => $host,
        'port'         => $port > 0 ? $port : 587,
        'username'     => $username,
        'password'     => $password,
        'encryption'   => $encryption === '' ? 'none' : $encryption,
        'from_address' => $fromAddr,
        'from_name'    => $fromName,
        'log_file'     => dirname(__DIR__) . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'mail.log',
    ];
}

/**
 * Validate SMTP/mail configuration for completeness when MAIL_MODE=smtp.
 *
 * @param array<string, mixed> $config
 * @return array{valid:bool,errors:array<int,string>}
 */
function email_validate_config(array $config): array
{
    $errors = [];

    if (filter_var((string) ($config['from_address'] ?? ''), FILTER_VALIDATE_EMAIL) === false
        || email_has_header_injection((string) ($config['from_address'] ?? ''))) {
        $errors[] = 'Invalid MAIL_FROM_ADDRESS.';
    }

    if (email_has_header_injection((string) ($config['from_name'] ?? ''))) {
        $errors[] = 'Invalid MAIL_FROM_NAME.';
    }

    if (($config['mode'] ?? 'log') === 'smtp') {
        if (trim((string) ($config['host'] ?? '')) === '') {
            $errors[] = 'SMTP_HOST is required when MAIL_MODE=smtp.';
        }
        $port = (int) ($config['port'] ?? 0);
        if ($port < 1 || $port > 65535) {
            $errors[] = 'SMTP_PORT must be between 1 and 65535.';
        }
    }

    return ['valid' => $errors === [], 'errors' => $errors];
}

/**
 * Detect CR/LF or encoded newline header injection attempts.
 */
function email_has_header_injection(string $value): bool
{
    return preg_match('/[\r\n\0]|%0[ad]/i', $value) === 1;
}

/**
 * Validate recipient email and name against RFC format and header injection.
 *
 * @return array{valid:bool,email:string,name:string,error:?string}
 */
function email_validate_recipient(string $email, string $name = ''): array
{
    $cleanEmail = trim($email);
    $cleanName  = trim($name);

    if ($cleanEmail === '' || email_has_header_injection($cleanEmail) || filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) === false) {
        return ['valid' => false, 'email' => '', 'name' => '', 'error' => 'Invalid recipient email address.'];
    }

    if ($cleanName !== '' && email_has_header_injection($cleanName)) {
        return ['valid' => false, 'email' => '', 'name' => '', 'error' => 'Invalid recipient name.'];
    }

    return [
        'valid' => true,
        'email' => mb_substr($cleanEmail, 0, 190),
        'name'  => mb_substr($cleanName !== '' ? $cleanName : 'Customer', 0, 120),
        'error' => null,
    ];
}

/**
 * Check whether the email_deliveries outbox table exists.
 */
function email_table_exists(PDO $pdo): bool
{
    try {
        return $pdo->query("SHOW TABLES LIKE 'email_deliveries'")->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Queue a deduplicated email in `email_deliveries`.
 * Safe to call inside an active PDO transaction (rolls back if business TX rolls back).
 *
 * @param array{
 *   user_id?:?int,
 *   recipient_email:string,
 *   recipient_name?:string,
 *   event_type:string,
 *   dedup_key:string,
 *   template_data:array<string,mixed>
 * } $params
 */
function email_queue_event(PDO $pdo, array $params): ?int
{
    if (!email_table_exists($pdo)) {
        return null;
    }

    $rec = email_validate_recipient(
        (string) ($params['recipient_email'] ?? ''),
        (string) ($params['recipient_name'] ?? '')
    );
    if (!$rec['valid']) {
        return null;
    }

    $eventType = trim((string) ($params['event_type'] ?? ''));
    $dedupKey  = mb_substr(trim((string) ($params['dedup_key'] ?? '')), 0, 150);
    if ($eventType === '' || $dedupKey === '') {
        return null;
    }

    $rendered = email_render_template($eventType, $params['template_data'] ?? []);
    $subject  = str_replace(["\r", "\n", "\0"], ' ', $rendered['subject']);

    $stmt = $pdo->prepare(
        "INSERT IGNORE INTO email_deliveries
         (user_id, recipient_email, recipient_name, event_type, dedup_key, subject, html_body, text_body, status)
         VALUES
         (:uid, :email, :name, :etype, :dkey, :subj, :html, :txt, 'pending')"
    );
    $stmt->execute([
        ':uid'   => isset($params['user_id']) && (int) $params['user_id'] > 0 ? (int) $params['user_id'] : null,
        ':email' => $rec['email'],
        ':name'  => $rec['name'],
        ':etype' => mb_substr($eventType, 0, 60),
        ':dkey'  => $dedupKey,
        ':subj'  => mb_substr($subject, 0, 200),
        ':html'  => $rendered['html'],
        ':txt'   => $rendered['text'],
    ]);

    if ($stmt->rowCount() !== 1) {
        return null;
    }

    return (int) $pdo->lastInsertId();
}

/**
 * Fetch recipient email/name by user_id and queue an email event atomically.
 *
 * @param array<string, mixed> $templateData
 */
function email_queue_for_user(
    PDO $pdo,
    int $userId,
    string $eventType,
    string $dedupKey,
    array $templateData
): ?int {
    if ($userId <= 0 || !email_table_exists($pdo)) {
        return null;
    }

    $uStmt = $pdo->prepare('SELECT full_name, email FROM users WHERE id = :id LIMIT 1');
    $uStmt->execute([':id' => $userId]);
    $user = $uStmt->fetch();
    if ($user === false) {
        return null;
    }

    $templateData['customer_name'] = (string) $user['full_name'];

    return email_queue_event($pdo, [
        'user_id'         => $userId,
        'recipient_email' => (string) $user['email'],
        'recipient_name'  => (string) $user['full_name'],
        'event_type'      => $eventType,
        'dedup_key'       => $dedupKey,
        'template_data'   => $templateData,
    ]);
}

/**
 * Send a rendered email over SMTP using PHPMailer (if available) or built-in socket SMTP.
 *
 * @param array<string, mixed> $config
 * @param array{to_email:string,to_name:string,subject:string,html:string,text:string} $payload
 */
function email_send_via_smtp(array $config, array $payload): void
{
    $cfgCheck = email_validate_config($config);
    if (!$cfgCheck['valid']) {
        throw new RuntimeException(implode(' ', $cfgCheck['errors']));
    }

    if (class_exists('\\PHPMailer\\PHPMailer\\PHPMailer')) {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = (string) $config['host'];
        $mail->Port       = (int) $config['port'];
        $mail->SMTPAuth   = ((string) $config['username']) !== '';
        $mail->Username   = (string) $config['username'];
        $mail->Password   = (string) $config['password'];
        $enc              = (string) $config['encryption'];
        $mail->SMTPSecure = $enc === 'ssl' ? 'ssl' : ($enc === 'tls' ? 'tls' : '');
        $mail->CharSet    = 'UTF-8';
        $mail->setFrom((string) $config['from_address'], (string) $config['from_name']);
        $mail->addAddress($payload['to_email'], $payload['to_name']);
        $mail->isHTML(true);
        $mail->Subject = $payload['subject'];
        $mail->Body    = $payload['html'];
        $mail->AltBody = $payload['text'];
        $mail->send();
        return;
    }

    // Built-in Core PHP SMTP transport fallback (when Composer/PHPMailer is not installed)
    $host = (string) $config['host'];
    $port = (int) $config['port'];
    $enc  = (string) $config['encryption'];
    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;

    $fp = @stream_socket_client($remote, $errno, $errstr, 10);
    if (!is_resource($fp)) {
        throw new RuntimeException('SMTP connection failed.');
    }

    $readResp = static function () use ($fp): string {
        $resp = '';
        while (($line = fgets($fp, 515)) !== false) {
            $resp .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        return $resp;
    };

    $sendCmd = static function (string $cmd, string $expectPrefix) use ($fp, $readResp): void {
        fwrite($fp, $cmd . "\r\n");
        $resp = $readResp();
        if (!str_starts_with($resp, $expectPrefix)) {
            throw new RuntimeException('SMTP protocol error.');
        }
    };

    try {
        $greeting = $readResp();
        if (!str_starts_with($greeting, '220')) {
            throw new RuntimeException('SMTP server rejected greeting.');
        }

        $sendCmd('EHLO localhost', '250');

        if ($enc === 'tls') {
            $sendCmd('STARTTLS', '220');
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('SMTP STARTTLS negotiation failed.');
            }
            $sendCmd('EHLO localhost', '250');
        }

        if ((string) $config['username'] !== '') {
            $sendCmd('AUTH LOGIN', '334');
            $sendCmd(base64_encode((string) $config['username']), '334');
            $sendCmd(base64_encode((string) $config['password']), '235');
        }

        $sendCmd('MAIL FROM:<' . (string) $config['from_address'] . '>', '250');
        $sendCmd('RCPT TO:<' . $payload['to_email'] . '>', '250');
        $sendCmd('DATA', '354');

        $boundary = 'vb_' . bin2hex(random_bytes(12));
        $headers  = [
            'From: ' . (string) $config['from_name'] . ' <' . (string) $config['from_address'] . '>',
            'To: ' . $payload['to_name'] . ' <' . $payload['to_email'] . '>',
            'Subject: =?UTF-8?B?' . base64_encode($payload['subject']) . '?=',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];
        $body = implode("\r\n", $headers) . "\r\n\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
            . $payload['text'] . "\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n\r\n"
            . $payload['html'] . "\r\n"
            . "--{$boundary}--\r\n.";

        $sendCmd($body, '250');
        fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}

/**
 * Dispatch a single queued email by ID (strictly outside critical business transactions).
 *
 * @return array{success:bool,status:string,error:?string}
 */
function email_dispatch_queued(PDO $pdo, int $deliveryId, ?callable $customTransport = null): array
{
    if ($deliveryId <= 0 || !email_table_exists($pdo)) {
        return ['success' => false, 'status' => 'failed', 'error' => 'Invalid delivery ID.'];
    }

    $stmt = $pdo->prepare('SELECT * FROM email_deliveries WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $deliveryId]);
    $row = $stmt->fetch();

    if ($row === false) {
        return ['success' => false, 'status' => 'failed', 'error' => 'Delivery record not found.'];
    }

    if (in_array((string) $row['status'], ['sent', 'logged'], true)) {
        return ['success' => true, 'status' => (string) $row['status'], 'error' => null];
    }

    $config  = email_get_config();
    $payload = [
        'to_email' => (string) $row['recipient_email'],
        'to_name'  => (string) $row['recipient_name'],
        'subject'  => (string) $row['subject'],
        'html'     => (string) $row['html_body'],
        'text'     => (string) $row['text_body'],
    ];

    try {
        if ($customTransport !== null) {
            $customTransport($config, $payload);
            $newStatus = 'sent';
        } elseif ($config['mode'] === 'log') {
            $logDir = dirname($config['log_file']);
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0750, true);
            }
            $logLine = sprintf(
                "[%s] LOGGED event=%s to=%s subject=%s\n",
                date('c'),
                (string) $row['event_type'],
                $payload['to_email'],
                $payload['subject']
            );
            @file_put_contents($config['log_file'], $logLine, FILE_APPEND | LOCK_EX);
            $newStatus = 'logged';
        } else {
            email_send_via_smtp($config, $payload);
            $newStatus = 'sent';
        }

        $upd = $pdo->prepare(
            'UPDATE email_deliveries
             SET status = :st, attempts = attempts + 1, last_error = NULL, sent_at = NOW()
             WHERE id = :id'
        );
        $upd->execute([':st' => $newStatus, ':id' => $deliveryId]);

        return ['success' => true, 'status' => $newStatus, 'error' => null];
    } catch (Throwable $e) {
        // Sanitize error and never leak SMTP credentials or expose errors to customers.
        $safeErr = mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()) ?? 'SMTP delivery failed.', 0, 250);
        if ($config['password'] !== '') {
            $safeErr = str_replace($config['password'], '[REDACTED]', $safeErr);
        }
        error_log('[VeroBox Email Delivery Error] ' . $safeErr);

        $upd = $pdo->prepare(
            "UPDATE email_deliveries
             SET status = 'failed', attempts = attempts + 1, last_error = :err
             WHERE id = :id"
        );
        $upd->execute([':err' => $safeErr, ':id' => $deliveryId]);

        return ['success' => false, 'status' => 'failed', 'error' => $safeErr];
    }
}

/**
 * Dispatch multiple queued delivery IDs safely after a transaction commits.
 *
 * @param array<int, int|null> $deliveryIds
 */
function email_dispatch_many(PDO $pdo, array $deliveryIds, ?callable $customTransport = null): void
{
    foreach ($deliveryIds as $id) {
        if (is_int($id) && $id > 0) {
            email_dispatch_queued($pdo, $id, $customTransport);
        }
    }
}

/**
 * Retry pending or failed email deliveries below max_attempts.
 *
 * @return array{attempted:int,succeeded:int,failed:int}
 */
function email_retry_failed(PDO $pdo, int $limit = 20, ?callable $customTransport = null): array
{
    if (!email_table_exists($pdo)) {
        return ['attempted' => 0, 'succeeded' => 0, 'failed' => 0];
    }

    $stmt = $pdo->prepare(
        "SELECT id
         FROM email_deliveries
         WHERE status IN ('pending', 'failed') AND attempts < max_attempts
         ORDER BY created_at ASC, id ASC
         LIMIT :lim"
    );
    $stmt->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
    $stmt->execute();

    $attempted = 0;
    $succeeded = 0;
    $failed    = 0;

    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $attempted++;
        $res = email_dispatch_queued($pdo, (int) $id, $customTransport);
        if ($res['success']) {
            $succeeded++;
        } else {
            $failed++;
        }
    }

    return ['attempted' => $attempted, 'succeeded' => $succeeded, 'failed' => $failed];
}
