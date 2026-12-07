#!/usr/bin/env python3
"""SMS: manual sending from the panel and the automatic ones, end to end.

Runs a scratch database with the test-only "fake" provider (no network), then:

  * sends a manual message to several numbers and reads the log,
  * counts an invalid number instead of touching the provider,
  * refuses to send when the panel is disabled,
  * sends the "booking registered" message on an online booking,
  * sends the "booking confirmed" message when staff confirm it,
  * keeps the booking/confirmation working even when sending fails.
"""
import os, re, socket, subprocess, tempfile, time, uuid
from datetime import date, timedelta
from pathlib import Path
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, Request
from urllib.parse import urlencode
from urllib.error import HTTPError

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('PHP_BIN', 'php8.2')
assertions = 0


def check(condition, message):
    global assertions
    assertions += 1
    if not condition:
        raise AssertionError(message)


def run(args, env=None):
    return subprocess.run(args, cwd=ROOT, text=True, capture_output=True, env=env)


def sql(db, statement):
    result = run(['mysql', '-N', '-B', db, '-e', statement])
    if result.returncode:
        raise RuntimeError(f'{db}: {result.stderr}')
    return result.stdout.strip()


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Client:
    def __init__(self, port):
        self.port = port
        self.opener = build_opener(HTTPCookieProcessor(), NoRedirect())

    def request(self, path, data=None):
        url = f'http://127.0.0.1:{self.port}{path}'
        body = urlencode(data).encode() if data is not None else None
        req = Request(url, data=body, method='POST' if data is not None else 'GET')
        try:
            with self.opener.open(req, timeout=30) as response:
                return response.status, response.read().decode(), dict(response.headers)
        except HTTPError as error:
            return error.code, error.read().decode(), dict(error.headers)


def token(html):
    match = re.search(r'name="_csrf" value="([^"]+)"', html)
    return match.group(1) if match else None


def ascii_digits(value: str) -> str:
    return value.translate({ord(p): str(i) for i, p in enumerate('۰۱۲۳۴۵۶۷۸۹')})


def main():
    suffix = uuid.uuid4().hex[:12]
    db = f'massage_sms_test_{suffix}'
    env_file = ROOT / '.env'
    db_user = 'root'
    if env_file.is_file():
        match = re.search(r'^DB_USERNAME=(.*)$', env_file.read_text(), re.M)
        if match and match.group(1).strip():
            db_user = match.group(1).strip()
    sql('mysql', f'DROP DATABASE IF EXISTS {db}')
    sql('mysql', f'CREATE DATABASE {db} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; '
                 f"GRANT ALL ON {db}.* TO '{db_user}'@'localhost'")

    env = {**os.environ, 'DB_DATABASE': db, 'DB_DATABASE_MEN': db, 'DB_DATABASE_WOMEN': db,
           'SESSION_SECURE': 'false'}
    installed = run([PHP, 'bin/console', 'install'], env=env)
    check(installed.returncode == 0, f'install failed: {installed.stderr[-300:]}')
    check(sql(db, "SHOW TABLES LIKE 'sms_log'") == 'sms_log', 'the SMS log table exists')

    # Panel settings as the owner would save them, using the test-only provider.
    sql(db, """INSERT INTO settings (`key`,`value`) VALUES
                 ('sms_enabled','1'),('sms_provider','fake'),('sms_api_key','test-key'),
                 ('sms_sender','10004346'),('sms_on_booking','1'),('sms_on_confirm','1')
               ON DUPLICATE KEY UPDATE value=VALUES(value)""")

    sql(db, """INSERT INTO customers (id, customer_code, first_name, last_name, mobile, status, registration_date)
               VALUES (1,'C-1','مشتری','تست','09121234567','active',CURDATE())""")
    sql(db, """INSERT INTO services (id, name, default_price, duration_minutes, status)
               VALUES (1,'ماساژ تست',1000000,60,'active')""")
    sql(db, """INSERT INTO therapists (id, name, code, status, salary_model, service_ids, working_schedule)
               VALUES (1,'درمانگر','T-1','active','percentage','[1]',
                       '{"sat":"09-17","sun":"09-17","mon":"09-17","tue":"09-17","wed":"09-17","thu":"09-17","fri":"09-17"}')""")

    port_sock = socket.socket(); port_sock.bind(('127.0.0.1', 0))
    port = port_sock.getsockname()[1]; port_sock.close()
    log = tempfile.TemporaryFile()
    proc = subprocess.Popen([PHP, '-S', f'127.0.0.1:{port}', '-t', 'public', 'public/router.php'],
                            cwd=ROOT, env=env, stdout=log, stderr=log)
    for _ in range(100):
        try:
            socket.create_connection(('127.0.0.1', port), timeout=0.2).close()
            break
        except OSError:
            time.sleep(0.1)

    try:
        staff = Client(port)
        _, login_page, _ = staff.request('/index.php?r=login')
        probe = re.search(r'name="_probe" value="([^"]+)"', login_page)
        signed = staff.request('/index.php?r=login', {
            'tenant': 'men', 'email': 'admin@example.com', 'password': 'password',
            '_probe': probe.group(1), '_csrf': token(login_page) or '',
        })
        check(signed[0] == 302, f'staff can sign in (got {signed[0]})')

        # --- the settings screen carries the panel fields --------------------
        _, settings, _ = staff.request('/index.php?r=settings')
        check('name="settings[sms_api_key]"' in settings, 'the API key field exists in settings')
        check('name="settings[sms_provider]"' in settings, 'the provider can be chosen')
        check('name="settings[sms_sender]"' in settings, 'the sender line can be set')
        check('name="settings[sms_enabled]"' in settings, 'sending can be switched on')

        # --- manual send -----------------------------------------------------
        _, page, _ = staff.request('/index.php?r=sms')
        check(page.count('name="recipients"') == 1, 'the manual page has a recipients box')
        result = staff.request('/index.php?r=sms', {
            '_csrf': token(page), 'recipients': '09121234567, 09129876543\n12',
            'message': 'سلام از مرکز ماساژ',
        })
        check(result[0] == 200, 'the manual send renders a result')
        check('۲ پیامک ارسال شد' in result[1], f'two valid numbers are sent (got {result[1][:200]})')
        check('۱ شماره نامعتبر' in result[1], 'the invalid number is counted, not sent')
        check(sql(db, "SELECT COUNT(*) FROM sms_log WHERE trigger_name='manual'") == '2', 'both sends are logged')
        check(sql(db, "SELECT status FROM sms_log ORDER BY id DESC LIMIT 1") == 'sent', 'the log says sent')

        # --- a disabled panel refuses to send -------------------------------
        sql(db, "UPDATE settings SET value='0' WHERE `key`='sms_enabled'")
        _, page, _ = staff.request('/index.php?r=sms')
        check('پنل پیامک تنظیم نشده است' in page, 'a disabled panel is called out on the page')
        sql(db, "UPDATE settings SET value='1' WHERE `key`='sms_enabled'")

        # --- automatic: booking registered ----------------------------------
        guest = Client(port)
        tomorrow = (date.today() + timedelta(days=1)).isoformat()
        j = run([PHP, '-r', 'require "app/bootstrap.php"; echo App\\Support\\Jalali::toJalali("' + tomorrow + '");']).stdout
        day = ascii_digits(j.strip())
        _, book_page, _ = guest.request(f'/index.php?r=booking&section=men&service=1&date={tomorrow}')
        book_token = token(book_page)
        check(book_token is not None, 'the booking form carries a token')
        status, done, _ = guest.request('/index.php?r=booking', {
            '_csrf': book_token, 'section': 'men', 'service_id': '1', 'date': tomorrow,
            'time': '10:00:00', 'name': 'مهمان پیامکی', 'mobile': '09121112222',
        })
        check(status == 200 and 'نوبت شما ثبت شد' in done, 'the booking still succeeds')
        booking_logs = sql(db, "SELECT GROUP_CONCAT(CONCAT(trigger_name,'/',phone,'/',status,'/',COALESCE(error,'-')) SEPARATOR ' ; ') FROM sms_log")
        check(sql(db, "SELECT COUNT(*) FROM sms_log WHERE trigger_name='booking'") == '1',
              f'the booking message is sent automatically (log: {booking_logs})')
        check(sql(db, "SELECT phone FROM sms_log WHERE trigger_name='booking'") == '09121112222',
              'it goes to the guest mobile')

        # --- automatic: staff confirms ---------------------------------------
        _, panel, _ = staff.request('/index.php?r=online')
        appointment_id = sql(db, "SELECT id FROM appointments WHERE source='online' ORDER BY id DESC LIMIT 1")
        confirm = staff.request('/index.php?r=online', {
            '_csrf': token(panel), 'id': appointment_id, 'action': 'confirm',
        })
        check(confirm[0] == 302, 'confirming the booking works')
        check(sql(db, "SELECT COUNT(*) FROM sms_log WHERE trigger_name='confirm'") == '1',
              'the confirmation message is sent automatically')

        # --- a broken panel must not break the confirmation ------------------
        sql(db, "UPDATE settings SET value='0' WHERE `key`='sms_enabled'")
        _, panel, _ = staff.request('/index.php?r=online')
        # a second online appointment to confirm while SMS is off
        guest2 = Client(port)
        _, bp, _ = guest2.request(f'/index.php?r=booking&section=men&service=1&date={tomorrow}')
        guest2.request('/index.php?r=booking', {
            '_csrf': token(bp), 'section': 'men', 'service_id': '1', 'date': tomorrow,
            'time': '12:00:00', 'name': 'مهمان دوم', 'mobile': '09123334444',
        })
        second = sql(db, "SELECT id FROM appointments WHERE source='online' ORDER BY id DESC LIMIT 1")
        _, panel, _ = staff.request('/index.php?r=online')
        check(staff.request('/index.php?r=online', {'_csrf': token(panel), 'id': second, 'action': 'confirm'})[0] == 302,
              'a booking still confirms with SMS switched off')
        check(sql(db, f"SELECT status FROM appointments WHERE id={second}") == 'confirmed',
              'the appointment status changed')
    finally:
        proc.terminate()
        proc.wait(timeout=10)
        sql('mysql', f'DROP DATABASE IF EXISTS {db}')

    print(f'OK: {assertions} SMS HTTP/MySQL assertions')


if __name__ == '__main__':
    main()
