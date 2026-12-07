<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Security;
use App\Support\Jalali;
use App\Support\View;

/**
 * SMS panel integration.
 *
 * One entry point (send) drives two providers — Kavenegar and MeliPayamak — and
 * a "fake" driver that only exists so tests can exercise the whole path without
 * a network. Nothing is sent unless the owner enables it and stores an API key
 * in Settings; otherwise configured() is false and every caller stays silent.
 */
final class Sms {
    /** @var null|\Closure(string, array, array): array */
    public static ?\Closure $transport = null;

    public const PROVIDERS = [
        'kavenegar' => 'کاوه‌نگار',
        'melipayamak' => 'ملی‌پیامک',
        'fake' => 'تست (بدون ارسال واقعی)',
    ];

    public const DEFAULT_TEMPLATES = [
        'booking' => 'نوبت شما ثبت شد: {service} در {date} ساعت {time}. پس از تأیید مرکز، نوبت قطعی می‌شود. کد پیگیری: {ref}',
        'confirm' => 'نوبت شما تأیید شد: {service} در {date} ساعت {time}. منتظر شما هستیم. {center}',
        'reminder' => 'یادآوری نوبت فردا: {service} ساعت {time}. در صورت نیاز به تغییر، با ما تماس بگیرید. {center}',
    ];

    public static function setting(string $key, string $default = ''): string {
        try {
            $value = View::setting($key, null);
            return $value === null ? $default : (string)$value;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /** Providers shown in Settings; the test driver only when explicitly allowed. */
    public static function providers(): array {
        $providers = self::PROVIDERS;
        if (strtolower((string)env_value('SMS_ALLOW_TEST_PROVIDER', '0')) !== '1') unset($providers['fake']);
        return $providers;
    }

    public static function enabled(): bool {
        return self::setting('sms_enabled', '0') === '1';
    }

    public static function provider(): string {
        $provider = strtolower(self::setting('sms_provider', 'kavenegar'));
        return isset(self::PROVIDERS[$provider]) ? $provider : 'kavenegar';
    }

    /** Enabled, a key is present, and the provider is one we can talk to. */
    public static function configured(): bool {
        if (!self::enabled()) return false;
        if (self::provider() === 'fake') return true;
        return trim(self::setting('sms_api_key')) !== '' && trim(self::setting('sms_sender')) !== '';
    }

    /** Normalise an Iranian mobile to 09xxxxxxxxx, or null when it is not one. */
    public static function normalize(?string $phone): ?string {
        $digits = preg_replace('/[^0-9]/', '', Jalali::en((string)$phone));
        if (strlen($digits) === 10 && str_starts_with($digits, '9')) $digits = '0' . $digits;
        if (strlen($digits) === 12 && str_starts_with($digits, '98')) $digits = '0' . substr($digits, 2);
        return preg_match('/^09\d{9}$/', $digits) ? $digits : null;
    }

    /**
     * Send one message. Never throws: the caller is usually a booking flow and
     * a broken SMS panel must not fail the booking.
     *
     * @return array{ok: bool, error: string}
     */
    public static function send(string $to, string $body, string $trigger = 'manual', ?int $customerId = null): array {
        $phone = self::normalize($to);
        $body = trim($body);
        if ($phone === null) return self::record(false, $to, $body, 'شمارهٔ موبایل معتبر نیست.', $trigger, $customerId);
        if ($body === '') return self::record(false, $phone, $body, 'متن پیام خالی است.', $trigger, $customerId);
        if (!self::configured()) return self::record(false, $phone, $body, 'پنل پیامک تنظیم یا فعال نشده است.', $trigger, $customerId);

        try {
            $result = match (self::provider()) {
                'kavenegar' => self::sendKavenegar($phone, $body),
                'melipayamak' => self::sendMeliPayamak($phone, $body),
                default => ['ok' => true, 'error' => ''],
            };
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => 'خطای ارتباط با پنل پیامک: ' . $e->getMessage()];
        }
        return self::record($result['ok'], $phone, $body, (string)($result['error'] ?? ''), $trigger, $customerId);
    }

    private static function record(bool $ok, string $phone, string $body, string $error, string $trigger, ?int $customerId): array {
        try {
            DB::insert('sms_log', [
                'phone' => mb_substr($phone, 0, 20),
                'body' => $body,
                'provider' => self::provider(),
                'status' => $ok ? 'sent' : 'failed',
                'error' => $error === '' ? null : mb_substr($error, 0, 250),
                'trigger_name' => $trigger,
                'customer_id' => $customerId,
                'user_id' => Auth::id(),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // Logging must not break sending either.
        }
        return ['ok' => $ok, 'error' => $error];
    }

    /** @return array{ok: bool, error: string} */
    private static function sendKavenegar(string $phone, string $body): array {
        $key = rawurlencode(self::setting('sms_api_key'));
        $url = 'https://api.kavenegar.com/v1/' . $key . '/sms/send.json';
        $payload = ['receptor' => $phone, 'sender' => self::setting('sms_sender'), 'message' => $body];
        $response = self::post($url, $payload, []);
        $status = (int)($response['return']['status'] ?? 0);
        if ($status === 200) return ['ok' => true, 'error' => ''];
        $message = (string)($response['return']['message'] ?? 'پاسخ نامعتبر از کاوه‌نگار');
        return ['ok' => false, 'error' => 'کاوه‌نگار: ' . $message];
    }

    /** The key is stored as "username:password" for this provider. */
    private static function sendMeliPayamak(string $phone, string $body): array {
        $credential = self::setting('sms_api_key');
        $parts = explode(':', $credential, 2);
        $username = $parts[0] ?? '';
        $password = $parts[1] ?? '';
        $url = 'https://rest.payamak-panel.com/api/SendSMS/SendSMS';
        $payload = [
            'username' => $username,
            'password' => $password,
            'to' => $phone,
            'from' => self::setting('sms_sender'),
            'text' => $body,
            'isflash' => false,
        ];
        $response = self::post($url, $payload, ['Content-Type: application/json']);
        $ret = (int)($response['RetStatus'] ?? 0);
        if ($ret === 1) return ['ok' => true, 'error' => ''];
        return ['ok' => false, 'error' => 'ملی‌پیامک: ' . (string)($response['StrRetStatus'] ?? 'ارسال ناموفق')];
    }

    /** @return array<string, mixed> */
    private static function post(string $url, array $payload, array $headers): array {
        if (self::$transport !== null) {
            return (self::$transport)($url, $payload, $headers) ?: [];
        }
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $headers !== [] ? json_encode($payload, JSON_UNESCAPED_UNICODE) : http_build_query($payload),
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
        ]);
        $body = curl_exec($handle);
        $failed = curl_errno($handle);
        curl_close($handle);
        if ($body === false || $failed !== 0) throw new \RuntimeException('اتصال برقرار نشد.');
        $decoded = json_decode((string)$body, true);
        if (!is_array($decoded)) throw new \RuntimeException('پاسخ پنل قابل خواندن نبود.');
        return $decoded;
    }

    /** Fill a template, leaving unknown placeholders untouched. */
    public static function render(string $template, array $vars): string {
        $replace = [];
        foreach ($vars as $key => $value) $replace['{' . $key . '}'] = (string)$value;
        return trim(strtr($template, $replace));
    }

    public static function template(string $name): string {
        return self::setting('sms_tpl_' . $name, self::DEFAULT_TEMPLATES[$name] ?? '');
    }

    /**
     * Notify a guest/staff-created appointment.
     * $event is "booking" (created, pending) or "confirm".
     */
    public static function notifyAppointment(array $appointment, string $event): void {
        $toggle = ['booking' => 'sms_on_booking', 'confirm' => 'sms_on_confirm'][$event] ?? null;
        if ($toggle === null || self::setting($toggle, '0') !== '1' || !self::configured()) return;

        $phone = (string)($appointment['mobile'] ?? '');
        if ($phone === '') return;
        $vars = [
            'name' => (string)($appointment['name'] ?? ''),
            'service' => (string)($appointment['service'] ?? ''),
            'date' => Jalali::toJalali((string)($appointment['date'] ?? '')),
            'time' => (string)($appointment['time'] ?? ''),
            'ref' => (string)($appointment['ref'] ?? ''),
            'center' => (string)self::setting('brand_name', ''),
        ];
        self::send($phone, self::render(self::template($event), $vars), $event, isset($appointment['customer_id']) ? (int)$appointment['customer_id'] : null);
    }

    /** Tomorrow's confirmed appointments, one reminder each per day. */
    public static function sendAppointmentReminders(?string $section = null): int {
        if (self::setting('sms_on_reminder', '0') !== '1' || !self::configured()) return 0;
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        try {
            $rows = DB::select(
                "SELECT a.id, a.start_time, c.mobile, c.first_name, c.last_name, s.name service
                 FROM appointments a
                 JOIN customers c ON c.id = a.customer_id
                 JOIN services s ON s.id = a.service_id
                 WHERE a.appointment_date = ? AND a.status = 'confirmed' AND a.deleted_at IS NULL
                   AND NOT EXISTS (SELECT 1 FROM sms_log l WHERE l.trigger_name = CONCAT('reminder:', a.id) AND DATE(l.created_at) = CURDATE())",
                [$tomorrow]
            );
        } catch (\Throwable $e) {
            return 0;
        }
        $sent = 0;
        foreach ($rows as $row) {
            $body = self::render(self::template('reminder'), [
                'name' => trim($row['first_name'] . ' ' . $row['last_name']),
                'service' => $row['service'],
                'date' => Jalali::toJalali($tomorrow),
                'time' => substr((string)$row['start_time'], 0, 5),
                'center' => self::setting('brand_name', ''),
            ]);
            if (self::send((string)$row['mobile'], $body, 'reminder:' . $row['id'])['ok']) $sent++;
        }
        return $sent;
    }

    /** @return array<int, array<string, mixed>> */
    public static function recent(int $limit = 100): array {
        $limit = max(1, min(500, $limit));
        try {
            return DB::select('SELECT * FROM sms_log ORDER BY id DESC LIMIT ' . $limit);
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function statusLabel(string $status): string {
        return $status === 'sent' ? 'ارسال شد' : 'ناموفق';
    }
}
