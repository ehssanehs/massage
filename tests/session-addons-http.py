#!/usr/bin/env python3
"""Add-on services on a massage session, over real HTTP and MySQL.

Proves that:
  * the session form offers the add-on repeater,
  * saving a session stores each add-on with its type, minutes and price,
  * the add-on price is added to the session's final amount exactly once,
  * editing the add-ons keeps the total right (no double charge, no drift),
  * clearing every row removes the add-ons and takes their money back out,
  * the session page lists them with a subtotal.
"""
import os, re, socket, subprocess, tempfile, time, uuid
from datetime import date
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


class Server:
    def __init__(self, env):
        sock = socket.socket(); sock.bind(('127.0.0.1', 0))
        self.port = sock.getsockname()[1]; sock.close()
        self.log = tempfile.TemporaryFile()
        self.proc = subprocess.Popen(
            [PHP, '-S', f'127.0.0.1:{self.port}', '-t', 'public', 'public/router.php'],
            cwd=ROOT, env=env, stdout=self.log, stderr=self.log)
        self.opener = build_opener(HTTPCookieProcessor(), NoRedirect())
        for _ in range(100):
            try:
                socket.create_connection(('127.0.0.1', self.port), timeout=0.2).close()
                return
            except OSError:
                time.sleep(0.1)
        raise RuntimeError('server did not start')

    def request(self, path, data=None):
        url = f'http://127.0.0.1:{self.port}{path}'
        body = urlencode(data).encode() if data is not None else None
        req = Request(url, data=body, method='POST' if data is not None else 'GET')
        try:
            with self.opener.open(req, timeout=30) as response:
                return response.status, response.read().decode(), dict(response.headers)
        except HTTPError as error:
            return error.code, error.read().decode(), dict(error.headers)

    def close(self):
        self.proc.terminate()
        self.proc.wait(timeout=10)


def token(html):
    match = re.search(r'name="_csrf" value="([^"]+)"', html)
    return match.group(1) if match else None


def ascii_digits(value: str) -> str:
    table = {ord(p): str(i) for i, p in enumerate('۰۱۲۳۴۵۶۷۸۹')}
    return value.translate(table)


def main():
    suffix = uuid.uuid4().hex[:12]
    db = f'massage_addons_test_{suffix}'
    db_user = 'root'
    env_file = ROOT / '.env'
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
    check(sql(db, "SHOW TABLES LIKE 'session_addons'") == 'session_addons', 'the add-ons table exists after install')

    sql(db, """INSERT INTO customers (id, customer_code, first_name, last_name, mobile, status, registration_date)
               VALUES (1,'C-1','مشتری','تست','09120000001','active',CURDATE())""")
    sql(db, """INSERT INTO services (id, name, default_price, duration_minutes, status)
               VALUES (1,'ماساژ ریلکسی',1000000,60,'active')""")
    sql(db, """INSERT INTO therapists (id, name, code, status, salary_model)
               VALUES (1,'درمانگر','T-1','active','percentage')""")

    jalali = run([PHP, '-r', 'require "app/bootstrap.php"; echo App\\Support\\Jalali::toJalali("' + date.today().isoformat() + '");'])
    day = ascii_digits(jalali.stdout.strip())

    server = Server(env)
    try:
        _, login_page, _ = server.request('/index.php?r=login')
        probe = re.search(r'name="_probe" value="([^"]+)"', login_page)
        signed = server.request('/index.php?r=login', {
            'tenant': 'men', 'email': 'admin@example.com', 'password': 'password',
            '_probe': probe.group(1), '_csrf': token(login_page) or '',
        })
        check(signed[0] == 302, f'staff can sign in (got {signed[0]})')

        _, form, _ = server.request('/index.php?r=sessions.create')
        check('addons[0][title]' in form, 'the session form offers the add-on repeater')
        check('خدمات اضافه' in form, 'the section is labelled')

        base = {
            'customer_id': '1', 'therapist_id': '1', 'service_id': '1',
            'massage_date': day, 'duration_minutes': '60',
            'price': '1000000', 'discount': '0', 'final_amount': '1000000',
            'payment_method': 'cash', 'payment_status': 'paid', 'status': 'completed',
            'satisfaction_score': '5',
        }

        status, saved_body, _ = server.request('/index.php?r=sessions.create', {
            '_csrf': token(form), **base,
            'addons[0][title]': 'سنگ داغ',
            'addons[0][duration_minutes]': '20',
            'addons[0][price]': '300000',
            'addons[1][title]': 'ماسک صورت',
            'addons[1][duration_minutes]': '10',
            'addons[1][price]': '150000',
            'addons[2][title]': '',
        })
        if status != 302:
            alerts = re.findall(r'alert alert-danger[^>]*>(.*?)</div>', saved_body, re.S)
            raise AssertionError(f'saving the session failed: status={status} alerts={alerts} body={saved_body[-700:]!r}')
        check(status == 302, 'saving the session redirects')

        check(sql(db, 'SELECT COUNT(*) FROM session_addons') == '2', 'both add-ons are stored')
        row = sql(db, "SELECT CONCAT(title,'|',duration_minutes,'|',price) FROM session_addons ORDER BY id LIMIT 1")
        check(row == 'سنگ داغ|20|300000.00', f'the type, duration and price are stored (got {row})')
        total = sql(db, "SELECT CONCAT(final_amount,'|',addons_total) FROM massage_sessions LIMIT 1")
        check(total == '1450000.00|450000.00', f'the add-on money is in the final amount (got {total})')

        session_id = sql(db, 'SELECT id FROM massage_sessions LIMIT 1')
        _, page, _ = server.request(f'/index.php?r=sessions.show&id={session_id}')
        check('سنگ داغ' in page and 'ماسک صورت' in page, 'the session page lists the add-ons')
        check('۴۵۰,۰۰۰' in page, 'the session page shows their subtotal')

        # --- editing: drop one row, keep the totals right --------------------
        _, edit_form, _ = server.request(f'/index.php?r=sessions.edit&id={session_id}')
        check('value="سنگ داغ"' in edit_form, 'the edit form is prefilled with the existing add-ons')

        server.request(f'/index.php?r=sessions.edit&id={session_id}', {
            '_csrf': token(edit_form), **base,
            'final_amount': '1450000',
            'addons[0][title]': 'سنگ داغ',
            'addons[0][duration_minutes]': '20',
            'addons[0][price]': '300000',
            'addons[1][title]': '', 'addons[2][title]': '',
        })
        check(sql(db, 'SELECT COUNT(*) FROM session_addons') == '1', 'removing a row deletes that add-on')
        total = sql(db, "SELECT CONCAT(final_amount,'|',addons_total) FROM massage_sessions LIMIT 1")
        check(total == '1300000.00|300000.00', f'the removed amount leaves the total exactly once (got {total})')

        # --- clearing everything takes the money back out --------------------
        _, edit_form, _ = server.request(f'/index.php?r=sessions.edit&id={session_id}')
        server.request(f'/index.php?r=sessions.edit&id={session_id}', {
            '_csrf': token(edit_form), **base,
            'final_amount': '1300000',
            'addons[0][title]': '', 'addons[1][title]': '', 'addons[2][title]': '',
        })
        check(sql(db, 'SELECT COUNT(*) FROM session_addons') == '0', 'clearing the rows removes every add-on')
        total = sql(db, "SELECT CONCAT(final_amount,'|',addons_total) FROM massage_sessions LIMIT 1")
        check(total == '1000000.00|0.00', f'the total returns to the base price (got {total})')

        # --- the money shows up in the finance report -----------------------
        report_day = ascii_digits(run([PHP, '-r', 'require "app/bootstrap.php"; echo App\\Support\\Jalali::toJalali("' + date.today().isoformat() + '");']).stdout.strip())
        _, report, _ = server.request(f'/index.php?r=reports&from={report_day}&to={report_day}')
        check('۱,۰۰۰,۰۰۰' in report, 'the range report uses the session total')
    finally:
        server.close()
        sql('mysql', f'DROP DATABASE IF EXISTS {db}')

    print(f'OK: {assertions} session add-on HTTP/MySQL assertions')


if __name__ == '__main__':
    main()
