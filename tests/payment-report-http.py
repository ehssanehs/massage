#!/usr/bin/env python3
"""Report: money received per payment method inside a date range.

Builds a scratch database with sessions on four payment methods and two payment
states, then proves over real HTTP that:

  * the report totals the whole range when no method is chosen,
  * choosing one method shows only that method's money,
  * "received" counts only fully paid sessions, while "open" holds the rest,
  * a method outside the range shows nothing,
  * the CSV export follows the same filter.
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


def ascii_digits(value: str) -> str:
    table = {ord(p): str(i) for i, p in enumerate('۰۱۲۳۴۵۶۷۸۹')}
    table.update({ord(p): str(i) for i, p in enumerate('٠١٢٣٤٥٦٧٨٩')})
    return value.translate(table)


def token(html):
    match = re.search(r'name="_csrf" value="([^"]+)"', html)
    return match.group(1) if match else None


def main():
    suffix = uuid.uuid4().hex[:12]
    db = f'massage_report_test_{suffix}'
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

    today = date.today()
    inside = today.isoformat()
    outside = (today - timedelta(days=60)).isoformat()

    sql(db, """INSERT INTO customers (id, customer_code, first_name, last_name, mobile, status, registration_date)
               VALUES (1,'C-1','مشتری','نقدی','09120000001','active',CURDATE())""")
    sql(db, """INSERT INTO services (id, name, default_price, duration_minutes, status)
               VALUES (1,'ماساژ تست',1000000,60,'active')""")
    sql(db, """INSERT INTO therapists (id, name, code, status, salary_model)
               VALUES (1,'درمانگر','T-1','active','percentage')""")

    # cash: one paid 1,000,000 and one unpaid 500,000
    # card: one paid 2,000,000 and one partial 700,000
    # transfer: one paid 3,000,000 inside, one paid 9,000,000 outside the range
    rows = [
        (1, 'cash', 'paid', 1000000, inside),
        (2, 'cash', 'unpaid', 500000, inside),
        (3, 'card', 'paid', 2000000, inside),
        (4, 'card', 'partial', 700000, inside),
        (5, 'transfer', 'paid', 3000000, inside),
        (6, 'transfer', 'paid', 9000000, outside),
    ]
    for sid, method, status, amount, day in rows:
        sql(db, f"""INSERT INTO massage_sessions
                    (id, customer_id, therapist_id, service_id, massage_date, price, final_amount, payment_method, payment_status, status)
                    VALUES ({sid},1,1,1,'{day}',{amount},{amount},'{method}','{status}','completed')""")

    server = Server(env)
    try:
        _, login_page, _ = server.request('/index.php?r=login')
        probe = re.search(r'name="_probe" value="([^"]+)"', login_page)
        signed = server.request('/index.php?r=login', {
            'tenant': 'men', 'email': 'admin@example.com', 'password': 'password',
            '_probe': probe.group(1), '_csrf': token(login_page) or '',
        })
        check(signed[0] == 302, f'staff can sign in (got {signed[0]})')

        # The report takes Jalali dates; use the service's own conversion.
        jalali = run([PHP, '-r', 'require "app/bootstrap.php"; echo App\\Support\\Jalali::toJalali("' + inside + '");'])
        jalali_from = ascii_digits(jalali.stdout.strip())
        jalali_to = jalali_from
        check(re.fullmatch(r'\d{4}/\d{2}/\d{2}', jalali_from) is not None, f'jalali date is expected (got {jalali_from})')

        base = f'/index.php?r=reports&from={jalali_from}&to={jalali_to}'
        status, page, _ = server.request(base)
        check(status == 200, 'the report renders')
        check('دریافتی بر اساس روش پرداخت' in page, 'the payment breakdown is shown')
        check('۶,۰۰۰,۰۰۰' in page, 'all paid money in the range is totalled (1+2+3 million)')
        check('۹,۰۰۰,۰۰۰' not in page, 'a session outside the range is excluded')
        check('کارتخوان' in page and 'نقدی' in page and 'انتقال بانکی' in page, 'every used method is listed')

        # one method only
        status, cash_page, _ = server.request(base + '&method=cash')
        check(status == 200, 'filtering by method renders')
        check('۱,۰۰۰,۰۰۰' in cash_page, "the cash total shows the paid amount")
        check('۵۰۰,۰۰۰' in cash_page, "the unpaid cash amount is shown as still open")
        check('۲,۰۰۰,۰۰۰' not in cash_page, 'card money is not in the cash report')
        check('۳,۰۰۰,۰۰۰' not in cash_page, 'transfer money is not in the cash report')

        status, card_page, _ = server.request(base + '&method=card')
        check('۲,۰۰۰,۰۰۰' in card_page, 'the card total shows its paid amount')
        check('۷۰۰,۰۰۰' in card_page, 'the partially paid card amount stays in the open column')

        # a method with no sessions in range
        status, empty_page, _ = server.request(base + '&method=other')
        check('جلسه‌ای با این شرایط ثبت نشده' in empty_page, 'an unused method shows an empty state, not zeros that look real')

        # CSV follows the filter
        status, csv_body, headers = server.request(
            f'/index.php?r=export.csv&from={jalali_from}&to={jalali_to}&method=cash')
        check(status == 200 and 'text/csv' in (headers.get('Content-Type') or ''), 'the CSV downloads')
        check('cash' in csv_body, 'the CSV carries the payment method column')
        check('card' not in csv_body, 'the CSV only holds the filtered method')
    finally:
        server.close()
        sql('mysql', f'DROP DATABASE IF EXISTS {db}')

    print(f'OK: {assertions} payment-report HTTP/MySQL assertions')


if __name__ == '__main__':
    main()
