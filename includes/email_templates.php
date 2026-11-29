<?php

declare(strict_types=1);

/**
 * Responsive HTML & Plain-Text Email Templates (Task 16)
 *
 * Security:
 * - Every dynamic HTML value is escaped via e().
 * - Never embeds passwords, password hashes, OTPs, or sensitive credentials.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'csrf.php';

/**
 * Build a safe absolute application URL from APP_URL + relative path.
 */
function email_build_app_url(string $relativePath = 'customer/dashboard.php'): string
{
    $base = rtrim((string) env_value('APP_URL', 'http://localhost/customer-loyalty-rewards'), '/');
    $cleanPath = ltrim($relativePath, '/');
    return $base . '/' . $cleanPath;
}

/**
 * Render both responsive HTML and plain-text email bodies for a supported event.
 *
 * @param array<string, mixed> $data
 * @return array{subject:string,html:string,text:string}
 */
function email_render_template(string $eventType, array $data): array
{
    $appName      = (string) env_value('APP_NAME', 'VeroBox Rewards');
    $customerName = trim((string) ($data['customer_name'] ?? 'Customer'));
    if ($customerName === '') {
        $customerName = 'Customer';
    }
    $refNumber    = trim((string) ($data['reference'] ?? 'N/A'));
    $customNote   = trim((string) ($data['note'] ?? ''));

    switch ($eventType) {
        case 'welcome_registration':
            $subject  = 'Welcome to ' . $appName;
            $headline = 'Your Loyalty Account Is Ready';
            $intro    = sprintf('Welcome to %s! Your customer account (%s) has been created.', $appName, $refNumber);
            $ctaLabel = 'Open Customer Portal';
            $ctaUrl   = email_build_app_url('customer/dashboard.php');
            break;

        case 'claim_approved':
            $subject  = sprintf('Purchase Claim %s Approved — %s', $refNumber, $appName);
            $headline = 'Purchase Claim Approved';
            $intro    = sprintf('Great news! Your purchase claim %s has been verified and approved by our team.', $refNumber);
            $ctaLabel = 'View My Claims';
            $ctaUrl   = email_build_app_url('customer/dashboard.php#purchase-claims');
            break;

        case 'claim_rejected':
            $subject  = sprintf('Purchase Claim %s Update — %s', $refNumber, $appName);
            $headline = 'Purchase Claim Not Approved';
            $intro    = sprintf('Your purchase claim %s could not be approved. %s', $refNumber, $customNote !== '' ? 'Reason: ' . $customNote : '');
            $ctaLabel = 'View Claim Details';
            $ctaUrl   = email_build_app_url('customer/claim.php');
            break;

        case 'points_credited':
            $pts      = (int) ($data['points'] ?? 0);
            $balance  = (int) ($data['balance_after'] ?? 0);
            $subject  = sprintf('+%d Loyalty Points Credited (%s) — %s', $pts, $refNumber, $appName);
            $headline = 'Loyalty Points Credited';
            $intro    = sprintf('+%d loyalty points have been credited to your account for %s. Your updated balance is %d pts.', $pts, $refNumber, $balance);
            $ctaLabel = 'View Points Ledger';
            $ctaUrl   = email_build_app_url('customer/dashboard.php#points-history');
            break;

        case 'redemption_approved':
            $subject  = sprintf('Reward Redemption %s Approved — %s', $refNumber, $appName);
            $headline = 'Reward Redemption Approved';
            $intro    = sprintf('Your reward redemption request %s%s has been approved and is being prepared.', $refNumber, $customNote !== '' ? ' (' . $customNote . ')' : '');
            $ctaLabel = 'Track Redemption';
            $ctaUrl   = email_build_app_url('customer/rewards.php#history');
            break;

        case 'redemption_rejected':
            $subject  = sprintf('Reward Redemption %s Update — %s', $refNumber, $appName);
            $headline = 'Reward Redemption Rejected';
            $intro    = sprintf('Your reward redemption request %s was rejected. %s No loyalty points were deducted.', $refNumber, $customNote !== '' ? 'Reason: ' . $customNote . '.' : '');
            $ctaLabel = 'Browse Rewards';
            $ctaUrl   = email_build_app_url('customer/rewards.php');
            break;

        case 'redemption_dispatched':
            $subject  = sprintf('Reward %s Dispatched — %s', $refNumber, $appName);
            $headline = 'Your Reward Has Been Dispatched';
            $intro    = sprintf('Your reward redemption %s%s has been dispatched!', $refNumber, $customNote !== '' ? ' (' . $customNote . ')' : '');
            $ctaLabel = 'View Redemption Status';
            $ctaUrl   = email_build_app_url('customer/rewards.php#history');
            break;

        case 'redemption_completed':
            $subject  = sprintf('Reward %s Completed — %s', $refNumber, $appName);
            $headline = 'Reward Delivery Completed';
            $intro    = sprintf('Your reward redemption %s%s has been marked completed. Thank you for choosing %s!', $refNumber, $customNote !== '' ? ' (' . $customNote . ')' : '', $appName);
            $ctaLabel = 'View Rewards Portal';
            $ctaUrl   = email_build_app_url('customer/rewards.php#history');
            break;

        case 'support_ticket_received':
            $subject  = sprintf('Support Ticket %s Received — %s', $refNumber, $appName);
            $headline = 'Support Ticket Received';
            $intro    = sprintf('We have received your support ticket %s%s. Our factory support team will review and respond shortly.', $refNumber, $customNote !== '' ? ' regarding "' . $customNote . '"' : '');
            $ctaLabel = 'View Support Ticket';
            $ctaUrl   = email_build_app_url((string) ($data['link_path'] ?? 'customer/support.php'));
            break;

        case 'support_ticket_updated':
            $status   = (string) ($data['ticket_status'] ?? 'Updated');
            $subject  = sprintf('Support Ticket %s (%s) — %s', $refNumber, $status, $appName);
            $headline = 'Support Ticket Updated';
            $intro    = sprintf('Your support ticket %s is now %s.%s', $refNumber, $status, $customNote !== '' ? ' Response: ' . $customNote : '');
            $ctaLabel = 'Read Full Conversation';
            $ctaUrl   = email_build_app_url((string) ($data['link_path'] ?? 'customer/support.php'));
            break;

        default:
            throw new InvalidArgumentException('Unsupported email template event: ' . $eventType);
    }

    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"></head>'
        . '<body style="margin:0;padding:0;background-color:#f4f6fb;font-family:Arial,Helvetica,sans-serif;color:#1e293b;">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f4f6fb;padding:24px 12px;">'
        . '<tr><td align="center">'
        . '<table role="presentation" width="600" cellspacing="0" cellpadding="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:10px;border:1px solid #e2e8f0;overflow:hidden;">'
        . '<tr><td style="background:#312e81;color:#ffffff;padding:20px 24px;font-size:18px;font-weight:700;">' . e($appName) . '</td></tr>'
        . '<tr><td style="padding:24px;">'
        . '<h1 style="margin:0 0 12px;font-size:20px;color:#0f172a;">' . e($headline) . '</h1>'
        . '<p style="margin:0 0 12px;font-size:14px;line-height:1.6;">Hello ' . e($customerName) . ',</p>'
        . '<p style="margin:0 0 16px;font-size:14px;line-height:1.6;">' . e($intro) . '</p>'
        . '<p style="margin:0 0 20px;font-size:13px;color:#475569;"><strong>Reference:</strong> ' . e($refNumber) . '</p>'
        . '<p style="margin:0 0 20px;"><a href="' . e($ctaUrl) . '" style="display:inline-block;background:#4f46e5;color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:6px;font-size:14px;font-weight:600;">' . e($ctaLabel) . '</a></p>'
        . '<p style="margin:0;font-size:12px;color:#64748b;">If the button above does not work, open: ' . e($ctaUrl) . '</p>'
        . '</td></tr>'
        . '<tr><td style="background:#f8fafc;padding:14px 24px;font-size:12px;color:#64748b;border-top:1px solid #e2e8f0;">'
        . 'Automated notification from ' . e($appName) . '. Do not share passwords or security codes.'
        . '</td></tr>'
        . '</table></td></tr></table></body></html>';

    $text = sprintf(
        "%s\n%s\n\nHello %s,\n\n%s\n\nReference: %s\nPortal Link: %s\n\n-- %s\n",
        $appName,
        $headline,
        $customerName,
        $intro,
        $refNumber,
        $ctaUrl,
        $appName
    );

    return [
        'subject' => $subject,
        'html'    => $html,
        'text'    => $text,
    ];
}
