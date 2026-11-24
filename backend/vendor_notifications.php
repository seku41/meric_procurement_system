<?php

function notification_env(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    return $value === false || $value === '' ? $default : $value;
}

function extract_vendor_notification_targets(string $contactInfo): array
{
    $email = null;
    $phone = null;

    if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $contactInfo, $emailMatch)) {
        $email = strtolower($emailMatch[0]);
    }

    if (preg_match('/(?:\+?254|0)[0-9]{9,12}/', preg_replace('/[^\d+]/', '', $contactInfo), $phoneMatch)) {
        $digits = preg_replace('/\D/', '', $phoneMatch[0]);
        if (str_starts_with($digits, '254')) {
            $phone = '+' . $digits;
        } elseif (str_starts_with($digits, '0')) {
            $phone = '+254' . substr($digits, 1);
        }
    }

    return ['email' => $email, 'phone' => $phone];
}

function send_vendor_email(string $recipient, string $vendorName): array
{
    $fromEmail = notification_env('NOTIFICATION_FROM_EMAIL', notification_env('APP_FROM_EMAIL', 'no-reply@meric-hotel.local'));
    $fromName = notification_env('NOTIFICATION_FROM_NAME', 'Meric Hotel Procurement');
    $subject = 'Your vendor registration has been approved';
    $message = "Dear {$vendorName},\n\n"
        . "Your vendor registration with Meric Hotel Procurement has been approved.\n"
        . "You can now log in using your vendor ID number.\n\n"
        . "Regards,\n{$fromName}";

    $headers = [
        'From: ' . $fromName . ' <' . $fromEmail . '>',
        'Reply-To: ' . $fromEmail,
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
    ];

    $sent = @mail($recipient, $subject, $message, implode("\r\n", $headers));
    return [
        'channel' => 'email',
        'success' => $sent,
        'recipient' => $recipient,
    ];
}

function send_vendor_sms(string $phone, string $vendorName): array
{
    $message = "Dear {$vendorName}, your vendor registration with Meric Hotel Procurement has been approved. You can now log in using your vendor ID number.";

    $atUsername = notification_env('AFRICASTALKING_USERNAME');
    $atApiKey = notification_env('AFRICASTALKING_API_KEY');
    if ($atUsername && $atApiKey) {
        $fields = http_build_query([
            'username' => $atUsername,
            'to' => $phone,
            'message' => $message,
        ]);
        $senderId = notification_env('AFRICASTALKING_SENDER_ID');
        if ($senderId) {
            $fields .= '&' . http_build_query(['from' => $senderId]);
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Accept: application/json\r\nApiKey: {$atApiKey}\r\nContent-Type: application/x-www-form-urlencoded\r\n",
                'content' => $fields,
                'ignore_errors' => true,
                'timeout' => 10,
            ],
        ]);
        $response = @file_get_contents('https://api.africastalking.com/version1/messaging', false, $context);
        return [
            'channel' => 'sms',
            'success' => $response !== false,
            'recipient' => $phone,
        ];
    }

    $twilioSid = notification_env('TWILIO_ACCOUNT_SID');
    $twilioToken = notification_env('TWILIO_AUTH_TOKEN');
    $twilioFrom = notification_env('TWILIO_FROM_PHONE');
    if ($twilioSid && $twilioToken && $twilioFrom) {
        $fields = http_build_query(['From' => $twilioFrom, 'To' => $phone, 'Body' => $message]);
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Authorization: Basic " . base64_encode($twilioSid . ':' . $twilioToken) . "\r\nContent-Type: application/x-www-form-urlencoded\r\n",
                'content' => $fields,
                'ignore_errors' => true,
                'timeout' => 10,
            ],
        ]);
        $response = @file_get_contents("https://api.twilio.com/2010-04-01/Accounts/{$twilioSid}/Messages.json", false, $context);
        return [
            'channel' => 'sms',
            'success' => $response !== false,
            'recipient' => $phone,
        ];
    }

    return [
        'channel' => 'sms',
        'success' => false,
        'recipient' => $phone,
        'error' => 'SMS provider is not configured',
    ];
}

function notify_approved_vendor(array $vendor): array
{
    $targets = extract_vendor_notification_targets((string) ($vendor['contact_info'] ?? ''));
    $name = (string) ($vendor['name'] ?? 'Vendor');

    if ($targets['email']) {
        return send_vendor_email($targets['email'], $name);
    }
    if ($targets['phone']) {
        return send_vendor_sms($targets['phone'], $name);
    }

    return [
        'channel' => null,
        'success' => false,
        'recipient' => null,
        'error' => 'No valid email address or phone number found in contact info',
    ];
}
