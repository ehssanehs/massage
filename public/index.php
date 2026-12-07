<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

use App\Core\Auth; use App\Core\DB; use App\Core\Security; use App\Support\View; use App\Support\Tenant; use App\Support\Jalali; use App\Support\DateRange; use App\Support\ClockTime; use App\Support\SearchQuery; use App\Support\BirthMonth; use App\Support\SiteContent; use App\Services\Audit; use App\Services\FollowUpService; use App\Services\SalaryService; use App\Services\ArabCommission; use App\Services\RetentionService; use App\Services\BackupService; use App\Services\PaymentMethods; use App\Services\Credit; use App\Services\Sms;

Tenant::selectFromRequest();
if (!isset($_GET['r']) && ($pathRoute = Tenant::routeFromRequest()) !== null) $_GET['r'] = $pathRoute;
Security::verifyCsrf();
$modules = require base_path('config/modules.php');
$route = $_GET['r'] ?? (Tenant::current() === null ? 'home' : 'dashboard');

function toast(string $msg): void { $_SESSION['toast']=$msg; }
function money($n): string { return Jalali::fa(number_format((float)$n, 0)) . ' ریال'; }
function status_badge(?string $s): string { $map=['active'=>'success','vip'=>'warning','new'=>'info','inactive'=>'secondary','at_risk'=>'danger','lost'=>'dark','pending'=>'warning','confirmed'=>'info','completed'=>'success','cancelled'=>'danger','no_show'=>'dark','paid'=>'success','partial'=>'warning','unpaid'=>'danger','arrived'=>'primary','in_progress'=>'info','draft'=>'secondary','scheduled'=>'info','sent'=>'success','expired'=>'dark','contacted'=>'info','not_answered'=>'dark','sms'=>'primary','telegram'=>'info','interested'=>'warning','booked'=>'success','refused'=>'danger','requested_later'=>'secondary']; return '<span class="badge text-bg-'.($map[$s]??'secondary').'">'.e(t($s ?? '', $s ?? '')).'</span>'; }
function module_perm(string $module, string $action='view'): string { return $module . '.' . ($action==='manage'?'manage':$action); }

function field_value(string $type, mixed $value): string { if(str_contains($type,'date') && $value) return Jalali::toJalali((string)$value); return (string)($value ?? ''); }

/** Human-readable label of a relational field value. */
function rel_label(string $type, int $id): string {
    if ($id <= 0) return '—';
    $sql = match($type) {
        'customer' => "SELECT CONCAT(first_name,' ',last_name) FROM customers WHERE id=?",
        'therapist' => "SELECT name FROM therapists WHERE id=?",
        'service' => "SELECT name FROM services WHERE id=?",
        'appointment' => "SELECT CONCAT('#',id) FROM appointments WHERE id=?",
        default => null
    };
    if (!$sql) return '#' . $id;
    return (string)(DB::value($sql, [$id]) ?: ('#' . $id));
}

/** Render a field value for the read-only record view. */
function display_value(string $name, array $f, mixed $value): string {
    if ($name === 'deposit_amount') return e(\App\Support\AppointmentDeposit::display($value));
    $type = (string)($f[1] ?? 'text');
    if ($type === 'checkbox') return !empty($value) ? 'بله' : 'خیر';
    if ($value === null || $value === '') return '<span class="text-muted">—</span>';
    if ($type === 'date') return e(Jalali::toJalali((string)$value));
    if ($type === 'time') return '<span class="date-time">' . e(ClockTime::display((string)$value)) . '</span>';
    if ($type === 'select') { $opts = is_array($f[2] ?? null) ? $f[2] : []; $v = (string)$value; return e((string)($opts[$v] ?? t($v, $v))); }
    if ($type === 'payment_method') { $label = PaymentMethods::label((string)$value); return e($label ?? (string)$value); }
    if (in_array($type, ['customer', 'therapist', 'service', 'appointment'], true)) return e(rel_label($type, (int)$value));
    if ($type === 'schedule') {
        $days = ['sat' => 'شنبه', 'sun' => 'یکشنبه', 'mon' => 'دوشنبه', 'tue' => 'سه‌شنبه', 'wed' => 'چهارشنبه', 'thu' => 'پنجشنبه', 'fri' => 'جمعه'];
        $decoded = json_decode((string)$value, true) ?: [];
        $lines = [];
        foreach ($days as $k => $label) {
            if (!isset($decoded[$k])) continue;
            $parts = preg_split('/\s*-\s*/', (string)$decoded[$k], 2) ?: [];
            $clock = static fn(string $t): string => str_contains($t, ':') ? $t : str_pad($t, 2, '0', STR_PAD_LEFT) . ':00';
            $lines[] = $label . ': ' . Jalali::fa($clock($parts[0] ?? '')) . ' تا ' . Jalali::fa($clock($parts[1] ?? ''));
        }
        return $lines === [] ? '<span class="text-muted">—</span>' : implode('<br>', array_map('e', $lines));
    }
    if ($type === 'services_multi') {
        $ids = (array)(json_decode((string)$value, true) ?: []); $names = [];
        foreach ($ids as $sid) { $n = DB::value('SELECT name FROM services WHERE id=?', [(int)$sid]); if ($n) $names[] = (string)$n; }
        return $names ? e(implode('، ', $names)) : '<span class="text-muted">—</span>';
    }
    if ($type === 'number') {
        if (str_contains($name, 'percentage')) return e(Jalali::fa($value)) . '٪';
        if (str_contains($name, 'amount') || str_contains($name, 'price') || str_contains($name, 'salary') || str_contains($name, 'discount') || str_contains($name, 'commission')) return money($value);
        return e(Jalali::fa($value));
    }
    if (str_contains($name, 'status') && !in_array($type, ['select'], true)) return status_badge((string)$value);
    return nl2br(e((string)$value));
}

/** Render a table cell for module list pages. */
function cell_value(string $column, mixed $v): string {
    if ($column === 'deposit_amount') return e(\App\Support\AppointmentDeposit::display($v));
    if ($column === 'birth_date') {
        $date = Jalali::toJalali($v === null ? null : (string)$v);
        return $date !== '' ? '<span class="date-time">' . e($date) . '</span>' : '<span class="text-muted">—</span>';
    }
    $v = $v ?? '';
    if ($v === '') return '';
    $c = $column;
    if ($c === 'payment_method') { $label = PaymentMethods::label((string)$v); return e($label ?? (string)$v); }
    if (str_ends_with($c, '_at')) return '<span class="date-time">' . e(Jalali::dateTime((string)$v)) . '</span>';
    if (str_ends_with($c, '_date') || in_array($c, ['first_visit', 'last_visit', 'period_start', 'period_end'], true)) return e(Jalali::toJalali((string)$v));
    if (str_ends_with($c, '_time')) return '<span class="date-time">' . e(ClockTime::display((string)$v)) . '</span>';
    if (str_contains($c, 'percentage')) return e(Jalali::fa($v)) . '٪';
    if (str_contains($c, 'amount') || str_contains($c, 'price') || str_contains($c, 'spent') || str_contains($c, 'salary') || str_contains($c, 'commission') || str_contains($c, 'credit') || str_contains($c, 'balance')) return money($v);
    if (str_contains($c, 'status') || $c === 'segment') return status_badge((string)$v);
    return e((string)$v);
}
function normalize_post(array $fields): array {
    $data = [];
    foreach ($fields as $name => $f) {
        if (!array_key_exists($name, $_POST) && $f[1] !== 'checkbox') continue;
        $type = $f[1];
        $val = $type === 'checkbox' ? (($_POST[$name] ?? null) === '1' ? 1 : 0) : $_POST[$name];
        if ($name === 'deposit_amount') $val = \App\Support\AppointmentDeposit::normalize($val);
        elseif ($type === 'date') $val = is_string($val) ? Jalali::toGregorian($val) : null;
        elseif ($type === 'time') $val = is_string($val) ? ClockTime::normalize($val) : null;
        elseif ($type === 'number') $val = Jalali::en((string)$val) === '' ? 0 : Jalali::en((string)$val);
        elseif ($type === 'services_multi') $val = json_encode($val ?: [], JSON_UNESCAPED_UNICODE);
        elseif ($type === 'schedule') {
            $out = [];
            foreach (['sat','sun','mon','tue','wed','thu','fri'] as $day) {
                $row = is_array($val) ? ($val[$day] ?? []) : [];
                if (!empty($row['closed'])) continue;
                $start = ClockTime::normalize((string)($row['start'] ?? ''));
                $end = ClockTime::normalize((string)($row['end'] ?? ''));
                if ($start === null || $end === null) continue;
                $out[$day] = substr($start, 0, 5) . '-' . substr($end, 0, 5);
            }
            $val = $out === [] ? null : json_encode($out, JSON_UNESCAPED_UNICODE);
        }
        elseif (is_string($val)) $val = Security::cleanString(Jalali::en($val));
        $data[$name] = $val;
    }
    return $data;
}

function validate_fields(array $fields, array $data): array {
    $errors = [];
    foreach ($fields as $name => $f) {
        // Optional dates and clock times must also be valid when supplied; never silently save NULL.
        $raw = $_POST[$name] ?? '';
        if ($f[1] === 'checkbox' && array_key_exists($name, $_POST) && $_POST[$name] !== '1') $errors[] = $f[0] . ' نامعتبر است.';
        if ($name === 'is_arab_customer' && !ArabCommission::hasCustomerColumn()) $errors[] = ArabCommission::UPGRADE_MESSAGE;
        if ($name === 'deposit_amount') {
            if (\App\Support\AppointmentDeposit::normalize($raw) === null) $errors[] = 'بیعانه باید مبلغ غیرمنفی با حداکثر ۱۳ رقم صحیح و ۲ رقم اعشار باشد.';
            if (!\App\Support\AppointmentDeposit::isAvailable()) $errors[] = \App\Support\AppointmentDeposit::UPGRADE_MESSAGE;
        }
        if ($f[1] === 'schedule') {
            $posted = is_array($raw) ? $raw : [];
            foreach (['sat','sun','mon','tue','wed','thu','fri'] as $day) {
                $row = is_array($posted[$day] ?? null) ? $posted[$day] : [];
                if (!empty($row['closed'])) continue;
                $start = ClockTime::normalize((string)($row['start'] ?? ''));
                $end = ClockTime::normalize((string)($row['end'] ?? ''));
                if ($start !== null && $end !== null && strcmp($end, $start) <= 0) {
                    $errors[] = $f[0] . ': ساعت پایان باید بعد از ساعت شروع باشد.';
                    break;
                }
            }
        }
        if ($f[1] === 'date' && (!is_string($raw) || trim($raw) !== '') && ($data[$name] ?? null) === null) {
            $errors[] = $f[0] . ' باید یک تاریخ شمسی معتبر به صورت سال/ماه/روز باشد.';
            continue;
        }
        if ($f[1] === 'time' && (!is_string($raw) || !ClockTime::isEmpty($raw)) && ($data[$name] ?? null) === null) {
            $errors[] = $f[0] . ' باید ساعت معتبر ۲۴ساعته باشد؛ مثلاً ۹:۳۰ یا ۹۳۰.';
            continue;
        }
        if (in_array('required', $f, true) && (($data[$name] ?? '') === '' || ($data[$name] ?? null) === null)) {
            $errors[] = $f[0] . ' الزامی است.';
        }
    }
    return $errors;
}

/**
 * Render a single form field based on its definition in config/modules.php.
 * Field def format: [label, type, ...flags/options]
 * Supported types: text, email, number, date, time, select, textarea,
 * payment_method, services_multi, customer, therapist, service, appointment.
 * On validation errors the submitted POST value is re-displayed.
 */
function input_html(string $name, array $f, mixed $value): string {
    $label = (string)($f[0] ?? $name);
    $type = (string)($f[1] ?? 'text');
    $required = in_array('required', $f, true);
    $req = $required ? ' required' : '';
    $submitted = $_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists($name, $_POST);
    if ($submitted) $value = $_POST[$name];
    $id = 'f_' . $name;
    $h = '<label class="form-label" for="' . e($id) . '">' . e($label) . ($required ? ' <span class="text-danger">*</span>' : '') . '</label>';
    if ($type === 'checkbox') {
        $h = '<div class="form-check mt-4"><input id="' . e($id) . '" type="checkbox" name="' . e($name) . '" value="1" class="form-check-input"' . (!empty($value) ? ' checked' : '') . '><label class="form-check-label" for="' . e($id) . '">' . e($label) . '</label></div>';
    } elseif ($type === 'textarea') {
        $h .= '<textarea id="' . e($id) . '" name="' . e($name) . '" class="form-control" rows="3"' . $req . '>' . e((string)($value ?? '')) . '</textarea>';
    } elseif ($type === 'select') {
        $opts = is_array($f[2] ?? null) ? $f[2] : [];
        $h .= '<select id="' . e($id) . '" name="' . e($name) . '" class="form-select"' . $req . '><option value="">— انتخاب کنید —</option>';
        foreach ($opts as $k => $l) $h .= '<option value="' . e((string)$k) . '"' . ((string)($value ?? '') === (string)$k ? ' selected' : '') . '>' . e((string)$l) . '</option>';
        $h .= '</select>';
    } elseif ($type === 'payment_method') {
        // Options come from the DB-driven payment-method list (see App\Services\PaymentMethods).
        // A currently-selected method is always offered, even when it has been disabled or is
        // no longer configured, so an old record can be edited without silently changing its
        // method; disabled/unknown options that are NOT selected stay unselectable.
        $current = (string)($value ?? '');
        $known = false;
        $h .= '<select id="' . e($id) . '" name="' . e($name) . '" class="form-select"' . $req . '><option value="">— انتخاب کنید —</option>';
        foreach (PaymentMethods::all() as $m) {
            $code = (string)$m['code'];
            $isSel = $current !== '' && $current === $code;
            if ($isSel) $known = true;
            $disabled = empty($m['enabled']) && !$isSel ? ' disabled' : '';
            $suffix = empty($m['enabled']) ? ' (غیرفعال)' : '';
            $h .= '<option value="' . e($code) . '"' . ($isSel ? ' selected' : '') . $disabled . '>' . e((string)$m['label']) . e($suffix) . '</option>';
        }
        if ($current !== '' && !$known) $h .= '<option value="' . e($current) . '" selected>' . e($current) . ' (نا‌شناخته)</option>';
        $h .= '</select>';
    } elseif (in_array($type, ['customer', 'therapist', 'service', 'appointment'], true)) {
        $h .= '<select id="' . e($id) . '" name="' . e($name) . '" class="form-select select-rel" data-rel-type="' . e($type) . '"' . $req . '><option value="">— انتخاب کنید —</option>';
        foreach (options($type) as $o) {
            // For service selectors, carry the price of each massage on the option so the
            // front-end can fill/refresh the price/amount fields when a service is chosen.
            $relOpts = $type === 'service' && array_key_exists('default_price', $o) ? ' data-price="' . e((string)$o['default_price']) . '"' : '';
            // For customer selectors, carry the current credit balance so the
            // credit_used field on session/package forms can show/clamp it.
            if ($type === 'customer' && array_key_exists('balance', $o)) $relOpts .= ' data-balance="' . e((string)$o['balance']) . '"';
            $relSel = (int)($value ?? 0) === (int)$o['id'] ? ' selected' : '';
            $h .= '<option value="' . (int)$o['id'] . '"' . $relOpts . $relSel . '>' . e((string)$o['label']) . '</option>';
        }
        $h .= '</select>';
    } elseif ($type === 'services_multi') {
        $selected = [];
        if (is_array($value)) $selected = array_map('intval', $value);
        elseif (is_string($value) && $value !== '') $selected = array_map('intval', (array)(json_decode($value, true) ?: []));
        $h .= '<select id="' . e($id) . '" name="' . e($name) . '[]" class="form-select" multiple size="6">';
        foreach (options('service') as $o) $h .= '<option value="' . (int)$o['id'] . '"' . (in_array((int)$o['id'], $selected, true) ? ' selected' : '') . '>' . e((string)$o['label']) . '</option>';
        $h .= '</select><div class="form-text">برای انتخاب چند خدمت، کلید Ctrl را نگه دارید.</div>';
    } elseif ($type === 'schedule') {
        // A week grid instead of a JSON textarea: this is what online booking
        // reads, so it has to be something a receptionist can fill in.
        $decoded = is_array($value) ? $value : (json_decode((string)$value, true) ?: []);
        $h .= '<div class="schedule-grid">';
        foreach (['sat' => 'شنبه', 'sun' => 'یکشنبه', 'mon' => 'دوشنبه', 'tue' => 'سه‌شنبه', 'wed' => 'چهارشنبه', 'thu' => 'پنجشنبه', 'fri' => 'جمعه'] as $day => $label) {
            $raw = $decoded[$day] ?? '';
            // After a failed POST the value is the posted array, not the JSON string.
            if (is_array($raw)) {
                $raw = !empty($raw['closed']) ? '' : (($raw['start'] ?? '') . '-' . ($raw['end'] ?? ''));
            }
            $range = (string)$raw;
            $start = '09:00';
            $end = '17:00';
            if (preg_match('/^(\d{1,2})(?::(\d{2}))?\s*-\s*(\d{1,2})(?::(\d{2}))?$/', $range, $m)) {
                $start = str_pad($m[1], 2, '0', STR_PAD_LEFT) . ':' . ($m[2] ?? '00');
                $end = str_pad($m[3], 2, '0', STR_PAD_LEFT) . ':' . ($m[4] ?? '00');
            }
            $closed = $range === '';
            $h .= '<div class="row g-2 align-items-center schedule-row">'
                . '<div class="col-3 col-md-2 schedule-day">' . e($label) . '</div>'
                . '<div class="col-4 col-md-3"><label class="visually-hidden" for="' . e($id) . '-' . $day . '-start">شروع</label>'
                . '<input type="time" class="form-control form-control-sm" id="' . e($id) . '-' . $day . '-start" name="' . e($name) . '[' . $day . '][start]" value="' . e($start) . '"></div>'
                . '<div class="col-4 col-md-3"><label class="visually-hidden" for="' . e($id) . '-' . $day . '-end">پایان</label>'
                . '<input type="time" class="form-control form-control-sm" id="' . e($id) . '-' . $day . '-end" name="' . e($name) . '[' . $day . '][end]" value="' . e($end) . '"></div>'
                . '<div class="col-12 col-md-3"><label class="form-check mb-0"><input type="checkbox" class="form-check-input" name="' . e($name) . '[' . $day . '][closed]" value="1"' . ($closed ? ' checked' : '') . '> <span class="form-check-label">تعطیل</span></label></div>'
                . '</div>';
        }
        $h .= '</div><div class="form-text">این ساعت‌ها مبنای نمایش نوبت‌های خالی در سایت است. برای روزی که درمانگر نیست، «تعطیل» را بزنید.</div>';
    } elseif ($type === 'date') {
        $v = is_string($value) ? $value : '';
        // Only storage values are Gregorian. A submitted 1405-01-01 is Jalali.
        if (!$submitted) $v = Jalali::toJalali($v);
        $h .= View::dateInput($name, $v, $required, $id);
    } elseif ($type === 'time') {
        $h .= View::timeInput($name, is_string($value) ? $value : '', $required, $id, $label);
    } elseif ($name === 'deposit_amount') {
        $v = is_scalar($value) ? (string)$value : '';
        $h .= '<input id="' . e($id) . '" type="text" inputmode="decimal" name="deposit_amount" value="' . e($v) . '" class="form-control" dir="ltr" aria-describedby="deposit-help">';
        $h .= '<div id="deposit-help" class="form-text">مبلغ دریافت‌شده به ریال؛ خالی یا صفر یعنی بدون بیعانه.</div>';
    } elseif ($type === 'number') {
        $v = (string)($value ?? '');
        if ($v !== '' && is_numeric($v)) { $f2 = (float)$v; $v = fmod($f2, 1.0) === 0.0 ? (string)(int)$f2 : (string)$f2; }
        // Money-ish numeric fields (price, *_amount) are flagged so the front-end can
        // auto-fill them from the chosen massage service's default price whenever the
        // service is selected. The populated fields remain normal, editable inputs.
        // credit_used is virtual (never a column): never render a stored value,
        // the user types the spend amount for this record only.
        $isMoney = $name === 'price' || str_ends_with($name, '_amount');
        $auto = $isMoney ? ' data-autofill="1"' : '';
        if ($name === 'credit_used') { $v = $submitted ? $v : ''; $auto = ' data-credit="1"'; }
        $h .= '<input id="' . e($id) . '" type="number" step="any" min="0" name="' . e($name) . '" value="' . e($v) . '" class="form-control" dir="ltr"' . $auto . $req . '>';
    } else { // text / email and anything else
        $inputType = $type === 'email' ? 'email' : 'text';
        $h .= '<input id="' . e($id) . '" type="' . $inputType . '" name="' . e($name) . '" value="' . e((string)($value ?? '')) . '" class="form-control"' . $req . '>';
    }
    return $h;
}

function options(string $type): array { return match($type){
 'customer'=>array_map(fn($r)=>['id'=>$r['id'],'label'=>$r['label'],'balance'=>(float)($r['credit_balance']??0)], DB::select(Credit::isAvailable() ? "SELECT id, CONCAT(first_name,' ',last_name,' - ',mobile) label, COALESCE(credit_balance,0) credit_balance FROM customers WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 500" : "SELECT id, CONCAT(first_name,' ',last_name,' - ',mobile) label FROM customers WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 500")),
 'therapist'=>DB::select("SELECT id, CONCAT(name,' (',code,')') label FROM therapists WHERE status='active' ORDER BY name"),
 'service'=>DB::select("SELECT id, name label, COALESCE(default_price,0) default_price FROM services WHERE status='active' ORDER BY name"),
 'appointment'=>array_map(fn($r)=>['id'=>$r['id'],'label'=>'#'.Jalali::fa((int)$r['id']).' — '.Jalali::toJalali((string)$r['d']).' '.ClockTime::display((string)$r['s'])], DB::select("SELECT id, appointment_date d, start_time s FROM appointments WHERE deleted_at IS NULL ORDER BY appointment_date DESC, start_time DESC LIMIT 500")),
 default=>[]}; }
function can_module(string $module, string $action='view'): void { 
    global $modules; 
    Auth::requireCan(($modules[$module]['perm'] ?? $module) . '.' . ($action === 'view' ? 'view' : 'manage')); 
}
/** Only displayed columns are sortable; derived JOIN aliases are explicitly scoped. */
function list_sort(string $module, array $def, mixed $sort, mixed $dir): array {
    if (!is_string($sort) || !is_string($dir) || !array_key_exists($sort, $def['columns']) || !in_array($dir, ['asc', 'desc'], true)) return ['', ''];
    if ($module === 'appointments' && $sort === 'deposit_amount' && !\App\Support\AppointmentDeposit::isAvailable()) return ['', ''];
    if ($module === 'customers' && $sort === 'credit_balance' && !Credit::isAvailable()) return ['', ''];
    $derived = [
        'customers' => ['full_name', 'last_visit', 'total_spent'],
        'appointments' => ['customer_name', 'therapist_name', 'service_name'],
        'sessions' => ['customer_name', 'therapist_name', 'service_name'],
        'packages' => ['customer_name'],
    ];
    if (in_array($sort, $derived[$module] ?? [], true)) return [$sort, $dir];
    // Native columns are declared as fields (or established list-only columns).
    if (array_key_exists($sort, $def['fields']) || ($module === 'customers' && in_array($sort, ['customer_code', 'credit_balance', 'segment'], true))) {
        return [$def['table'] . '.' . $sort, $dir];
    }
    return ['', ''];
}

/** Build data/count queries from the same joins and predicates; sort only allowlisted columns. */
function list_sql(string $module, array $def, SearchQuery $search, ?BirthMonth $birthMonth = null, array $extraWhere = [], string $sort = '', string $dir = ''): array {
    $table = $def['table'];
    $select = "$table.*";
    $join = '';
    // Each search field is [expression, isNumeric]. Numeric expressions (phone/code)
    // fold Persian/Arabic digits; text expressions fold letter variants. Keeping the
    // two pipelines separate and shallow avoids the nested-function depth limits that
    // a single deep normalization chain (and the old REGEXP_REPLACE) hit on some engines.
    $searchFields = array_map(static fn($column) => ["$table.$column", false], $def['search']);
    if (in_array($module, ['appointments', 'sessions', 'packages'], true)) {
        $customerName = "CONCAT_WS(' ', c.first_name, c.last_name)";
        $select .= ", $customerName customer_name";
        $join .= " LEFT JOIN customers c ON c.id=$table.customer_id";
        // One full-name expression (empty-joined) matches both "محمد رضا" and the
        // compact "محمدرضا" spellings, since the normalizer strips the joining space.
        array_push($searchFields, ["CONCAT_WS('', c.first_name, c.last_name)", false], ['c.mobile', true], ['c.customer_code', true]);
    }
    if (in_array($module, ['appointments', 'sessions'], true)) {
        $select .= ', t.name therapist_name, s.name service_name';
        $join .= " LEFT JOIN therapists t ON t.id=$table.therapist_id LEFT JOIN services s ON s.id=$table.service_id";
        array_push($searchFields, ['t.name', false], ['t.code', true], ['s.name', false]);
    }
    if ($module === 'customers') {
        $fullName = "CONCAT_WS(' ', customers.first_name, customers.last_name)";
        $select .= ", $fullName full_name, (SELECT MAX(massage_date) FROM massage_sessions ms WHERE ms.customer_id=customers.id AND status='completed') last_visit, (SELECT COALESCE(SUM(final_amount),0) FROM massage_sessions ms WHERE ms.customer_id=customers.id AND status='completed') total_spent";
        // Replace the separate first_name/last_name search columns with a single
        // empty-joined full-name expression so compact names (no space) still match;
        // mobile and customer_code are numeric (digit-fold) columns.
        $searchFields = array_values(array_filter($searchFields, static fn($e) => !in_array($e[0], ['customers.first_name', 'customers.last_name'], true)));
        array_unshift($searchFields, ["CONCAT_WS('', customers.first_name, customers.last_name)", false]);
        foreach ($searchFields as $i => $entry) {
            if (in_array($entry[0], ['customers.mobile', 'customers.customer_code'], true)) $searchFields[$i][1] = true;
        }
    }
    $fields = array_map(static fn($entry) => $entry[0], $searchFields);
    $numericKeys = array_keys(array_filter($searchFields, static fn($entry) => $entry[1]));
    [$predicate, $params] = $search->predicate($fields, $numericKeys);
    $where = "$table.deleted_at IS NULL" . ($predicate !== '' ? " AND $predicate" : '');
    foreach ($extraWhere as $predicateSql) $where .= " AND $predicateSql";
    if ($module === 'customers' && $birthMonth !== null) {
        [$birthPredicate, $birthParams] = $birthMonth->predicate();
        if ($birthPredicate !== '') $where .= " AND $birthPredicate";
        $params = array_merge($params, $birthParams);
    }
    $from = "FROM $table$join WHERE $where";
    [$sortExpr, $direction] = list_sort($module, $def, $sort, $dir);
    $order = $sortExpr !== '' ? "$sortExpr " . strtoupper($direction) . ", $table.id " . strtoupper($direction) : "$table.id DESC";
    return ["SELECT $select $from ORDER BY $order", $params, "SELECT COUNT(*) $from"];
}

function render_module_list(string $module): string {
    global $modules;
    $def = $modules[$module];
    can_module($module);
    $search = SearchQuery::fromInput($_GET['q'] ?? null);
    $q = $search->value;
    $birthMonth = $module === 'customers' ? new BirthMonth($_GET) : null;
    // Appointments: optional "has deposit" filter (بیعانه‌دار).
    $depositFilter = false;
    if ($module === 'appointments') {
        $raw = $_GET['deposit'] ?? '';
        $depositFilter = is_string($raw) && in_array(trim($raw), ['1', 'yes', 'true'], true);
    }
    $extraWhere = $depositFilter ? ["appointments.deposit_amount > 0"] : [];
    $errors = array_merge($search->error === null ? [] : [$search->error], $birthMonth?->errors ?? []);
    if ($depositFilter && !\App\Support\AppointmentDeposit::isAvailable()) $errors[] = \App\Support\AppointmentDeposit::UPGRADE_MESSAGE;
    $hasBirthFilter = $birthMonth?->hasInput() ?? false;
    $rawSort = $_GET['sort'] ?? '';
    $rawDir = $_GET['dir'] ?? '';
    [$sortExpr, $sortDir] = list_sort($module, $def, $rawSort, $rawDir);
    $sortKey = $sortExpr !== '' ? $rawSort : '';
    $listFilters = array_merge($birthMonth?->queryParameters() ?? [], $depositFilter ? ['deposit' => '1'] : []);
    if ($sortKey !== '') $listFilters += ['sort' => $sortKey, 'dir' => $sortDir];
    $pageValue = $_GET['page'] ?? '1';
    $page = is_scalar($pageValue) ? max(1, (int)Jalali::en((string)$pageValue)) : 1;
    $per = 20;
    $rows = [];
    $total = 0;
    $pages = 1;
    if (!$errors) {
        [$sql, $params, $countSql] = list_sql($module, $def, $search, $birthMonth, $extraWhere, $sortKey, $sortDir);
        $total = (int)DB::value($countSql, $params);
        $pages = max(1, (int)ceil($total / $per));
        // A stale page number must not make an otherwise successful search empty.
        $page = min($page, $pages);
        $rows = DB::select($sql . " LIMIT $per OFFSET " . (($page - 1) * $per), $params);
    } else {
        http_response_code(400);
        $page = 1;
    }
    $hint = $module === 'customers' ? 'نام کامل، موبایل یا کد مشتری' : 'جستجو...';
    ob_start(); ?>
<?php if ($errors): ?><div class="alert alert-danger" role="alert"><?=implode('<br>', array_map('e', $errors))?></div><?php endif; ?>
<div class="card p-3">
  <div class="d-flex flex-wrap gap-2 justify-content-between align-items-start mb-3">
    <form method="get" class="<?=$birthMonth !== null ? 'customer-filter-form' : 'd-flex flex-wrap gap-2'?>" role="search">
      <input type="hidden" name="r" value="<?=e($module)?>">
      <?php if ($sortKey !== ''): ?><input type="hidden" name="sort" value="<?=e($sortKey)?>"><input type="hidden" name="dir" value="<?=e($sortDir)?>"><?php endif; ?>
      <?php if ($birthMonth !== null): ?><div class="customer-search-field"><label class="form-label" for="list-search-query">جستجوی مشتری</label><?php endif; ?>
      <input id="list-search-query" type="search" name="q" value="<?=e($q)?>" class="form-control <?=$birthMonth === null ? 'w-auto' : ''?>" dir="auto" maxlength="<?=SearchQuery::MAX_LENGTH?>" placeholder="<?=e($hint)?>" aria-label="<?=e('جستجو در ' . $def['title'])?>">
      <?php if ($birthMonth !== null): ?></div>
      <div class="customer-birth-filter">
        <label class="form-label" for="f_birth_month">ماه تولد (شمسی)</label>
        <select id="f_birth_month" name="birth_month" class="form-select">
          <option value="">— همهٔ ماه‌ها —</option>
          <?php foreach (BirthMonth::MONTHS as $num => $name): ?><option value="<?=$num?>"<?=$birthMonth->month === $num ? ' selected' : ''?>><?=e($name)?></option><?php endforeach; ?>
        </select>
        <div id="birth-filter-help" class="form-text text-muted">مشتریانی که در ماه انتخاب‌شده متولد شده‌اند، بدون توجه به سال تولد.</div>
      </div>
      <div class="customer-filter-actions">
      <?php endif; ?>
      <button class="btn btn-soft">جستجو</button>
      <?php if ($module === 'appointments'): ?>
      <label class="form-check form-check-inline mb-0" for="f_deposit">
        <input id="f_deposit" class="form-check-input" type="checkbox" name="deposit" value="1"<?=$depositFilter ? ' checked' : ''?>>
        <span class="form-check-label">فقط نوبت‌های بیعانه‌دار</span>
      </label>
      <?php endif; ?>
      <?php if ($q !== '' || $errors || $hasBirthFilter || $depositFilter): ?><a class="btn btn-soft" href="<?=e(url($module))?>"><?=$hasBirthFilter || $depositFilter ? 'پاک‌کردن فیلترها' : 'پاک‌کردن جستجو'?></a><?php endif; ?>
      <?php if ($birthMonth !== null): ?></div><?php endif; ?>
    </form>
    <?php if(Auth::can($def['perm'].'.manage')): ?><a class="btn btn-primary" href="<?=url($module.'.create')?>"><i class="bi bi-plus-lg"></i> افزودن</a><?php endif; ?>
  </div>
  <div class="table-responsive"><table class="table align-middle" data-server-sort="true"><thead><tr><?php foreach($def['columns'] as $c=>$l):
    $active = $sortKey === $c;
    $nextDir = $active && $sortDir === 'asc' ? 'desc' : 'asc';
    $sortUrl = url($module, array_merge($listFilters, $q !== '' ? ['q' => $q] : [], ['sort' => $c, 'dir' => $nextDir]));
  ?><th scope="col"<?=$active ? ' aria-sort="' . ($sortDir === 'asc' ? 'ascending' : 'descending') . '"' : ''?>><a class="sort-link" href="<?=e($sortUrl)?>" title="مرتب‌سازی بر اساس <?=e($l)?>" aria-label="مرتب‌سازی <?=e($l)?> به صورت <?=$nextDir === 'asc' ? 'صعودی' : 'نزولی'?>"><?=e($l)?><span class="sort-indicator" aria-hidden="true"><?=$active ? ($sortDir === 'asc' ? ' ▲' : ' ▼') : ' ⇅'?></span></a></th><?php endforeach;?><th scope="col">عملیات</th></tr></thead><tbody>
    <?php foreach($rows as $row): ?><tr><?php foreach($def['columns'] as $c=>$l): ?><td><?=cell_value($c, $row[$c] ?? '')?></td><?php endforeach; ?><td class="text-nowrap"><a class="btn btn-sm btn-soft" href="<?=url($module.'.show',['id'=>$row['id']])?>">نمایش</a><?php if(Auth::can($def['perm'].'.manage')): ?> <a class="btn btn-sm btn-outline-primary" href="<?=url($module.'.edit',['id'=>$row['id']])?>">ویرایش</a> <form method="post" action="<?=url($module.'.delete',['id'=>$row['id']])?>" class="d-inline" onsubmit="return confirm('حذف شود؟')"><?=View::csrf()?><button class="btn btn-sm btn-outline-danger">حذف</button></form><?php endif;?></td></tr><?php endforeach; ?>
    <?php if(!$rows): ?><tr><td colspan="20" class="empty">رکوردی یافت نشد.</td></tr><?php endif;?>
  </tbody></table></div>
  <div class="small text-muted">تعداد: <?=Jalali::fa($total)?></div>
  <?=render_pager($module, $page, $pages, $q, $listFilters)?>
</div>
<?php return (string)ob_get_clean(); }

/** A follow-up still awaiting a result: pending, or "call later" not yet contacted. */
function followup_is_open(array $row): bool {
    return $row['status'] === 'pending' || ($row['status'] === 'requested_later' && empty($row['contacted_at']));
}
/** Statuses that mean "a result was recorded" (the row leaves the active list). */
const FOLLOWUP_RESULT_STATUSES = ['contacted', 'not_answered', 'interested', 'booked', 'refused', 'requested_later', 'sms', 'telegram'];
/** Every status an already-recorded follow-up may be corrected to. */
const FOLLOWUP_EDIT_STATUSES = ['pending', 'contacted', 'not_answered', 'interested', 'booked', 'requested_later', 'refused', 'sms', 'telegram'];

/**
 * Record the result of an open follow-up. Shared by the follow-up list and the
 * matrix so both keep the same rules: only an open row may be recorded, only
 * result statuses are accepted, a booked result adds its completion event, and
 * any other status with a day count schedules the next follow-up.
 * @return string message to show the user
 */
function followup_record_result(int $id, array $post): string {
    $f = $id > 0 ? DB::row('SELECT * FROM followups WHERE id=? AND deleted_at IS NULL', [$id]) : null;
    $status = $post['status'] ?? null;
    if (!$f || !empty($f['deleted_at']) || !followup_is_open($f)
        || !is_string($status) || !in_array($status, FOLLOWUP_RESULT_STATUSES, true)
        || (isset($post['result']) && !is_string($post['result']))) {
        return 'ثبت نتیجه پیگیری نامعتبر است.';
    }
    $now = date('Y-m-d H:i:s');
    $updateData = ['status' => $status, 'updated_at' => $now, 'contacted_at' => $now];
    if (isset($post['result'])) $updateData['result'] = Security::cleanString($post['result']);
    DB::update('followups', $updateData, 'id=:id AND deleted_at IS NULL', ['id' => $id]);
    DB::insert('customer_timeline', ['customer_id' => $f['customer_id'], 'type' => 'followup', 'title' => 'نتیجه پیگیری', 'body' => ($post['result'] ?? t($status, $status)), 'entity' => 'followups', 'entity_id' => $id, 'created_at' => $now]);
    if ($status === 'booked') {
        DB::insert('customer_timeline', ['customer_id' => $f['customer_id'], 'type' => 'followup_done', 'title' => 'پیگیری انجام شد', 'body' => 'نتیجه: رزرو شد', 'entity' => 'followups', 'entity_id' => $id, 'created_at' => $now]);
    }
    // Optional re-followup: any non-booked status + a day count creates the next record.
    $reDays = (int)($post['refollow_days'] ?? 0);
    if ($status !== 'booked' && $reDays > 0 && $reDays <= 365) {
        $due = date('Y-m-d', strtotime("+{$reDays} days"));
        $desc = trim((string)($f['description'] ?? ''));
        $newDesc = 'پیگیری مجدد پس از تماس ' . date('Y-m-d') . ' — ' . ($desc !== '' ? $desc : 'بدون شرح قبلی');
        DB::insert('followups', ['customer_id' => $f['customer_id'], 'session_id' => $f['session_id'] ?? null, 'due_date' => $due, 'status' => 'pending', 'priority' => $f['priority'] ?? 'normal', 'description' => $newDesc, 'assigned_to' => $f['assigned_to'] ?? null, 'created_at' => $now]);
        DB::insert('customer_timeline', ['customer_id' => $f['customer_id'], 'type' => 'followup_scheduled', 'title' => 'پیگیری بعدی زمان‌بندی شد', 'body' => 'تاریخ پیگیری بعدی: ' . Jalali::toJalali($due) . ' (' . Jalali::fa($reDays) . ' روز دیگر)', 'entity' => 'followups', 'entity_id' => $id, 'created_at' => $now]);
        return 'نتیجه ثبت شد و پیگیری بعدی برای ' . Jalali::toJalali($due) . ' ساخته شد.';
    }
    return 'نتیجه پیگیری ثبت شد.';
}

/**
 * Correct an already-recorded follow-up (status and/or result). Only rows that
 * already left the active list may be edited, so this can never create a second
 * result where none was recorded.
 * @return string message to show the user
 */
function followup_edit_result(int $id, array $post): string {
    $current = $id > 0 ? DB::row('SELECT * FROM followups WHERE id=? AND deleted_at IS NULL', [$id]) : null;
    $status = $post['status'] ?? null;
    if (!$current || !empty($current['deleted_at']) || followup_is_open($current)
        || !is_string($status) || !in_array($status, FOLLOWUP_EDIT_STATUSES, true)
        || !is_string($post['result'] ?? null)) {
        return 'ویرایش پیگیری نامعتبر است.';
    }
    $result = Security::cleanString($post['result']);
    $now = date('Y-m-d H:i:s');
    DB::update('followups', ['status' => $status, 'result' => $result, 'contacted_at' => $status === 'pending' ? null : (($current['contacted_at'] ?? null) ?: $now), 'updated_at' => $now], 'id=:id AND deleted_at IS NULL', ['id' => $id]);
    $statusLabel = ['pending' => 'در انتظار', 'contacted' => 'تماس گرفته شد', 'not_answered' => 'پاسخ نداد', 'interested' => 'علاقه‌مند', 'booked' => 'رزرو شد', 'requested_later' => 'تماس بعداً', 'refused' => 'رد کرد'][$status];
    $note = 'وضعیت: ' . $statusLabel . ($result !== '' ? ' — نتیجه: ' . $result : '');
    DB::insert('customer_timeline', ['customer_id' => $current['customer_id'], 'type' => 'followup', 'title' => 'اصلاح نتیجه پیگیری', 'body' => $note, 'entity' => 'followups', 'entity_id' => $id, 'created_at' => $now]);
    Audit::log('followups.edit', 'followups', $id, ['old_status' => $current['status'], 'new_status' => $status]);
    return 'نتیجه پیگیری ویرایش شد.';
}

/**
 * Create a follow-up by hand. Shared by the follow-up centre (its top form and
 * the per-row button) and the matrix, so all three entry points behave the same:
 * a Jalali due date that must parse, a priority from the fixed set, an optional
 * note, and a timeline entry recording who scheduled it.
 * @return array{0:string,1:?int} message for the user and the new id (null when nothing was created)
 */
function followup_create_manual(int $customerId, array $post): array {
    if ($customerId <= 0 || !record_exists('customers', $customerId)) return ['مشتری یافت نشد.', null];
    $due = Jalali::toGregorian(is_string($post['due_date'] ?? null) ? $post['due_date'] : null);
    if ($due === null) return ['تاریخ سررسید باید یک تاریخ شمسی معتبر (سال/ماه/روز) باشد.', null];
    $priority = $post['priority'] ?? 'normal';
    if (!is_string($priority) || !in_array($priority, ['high', 'normal', 'low'], true)) $priority = 'normal';
    $description = isset($post['description']) && is_string($post['description'])
        ? (string)Security::cleanString($post['description']) : '';
    $now = date('Y-m-d H:i:s');
    $id = DB::insert('followups', [
        'customer_id' => $customerId,
        'due_date' => $due,
        'status' => 'pending',
        'priority' => $priority,
        'description' => $description,
        'assigned_to' => Auth::id(),
        'created_at' => $now,
    ]);
    DB::insert('customer_timeline', [
        'customer_id' => $customerId,
        'type' => 'followup_created',
        'title' => 'پیگیری دستی ثبت شد',
        'body' => 'تاریخ پیگیری: ' . Jalali::toJalali($due) . ($description !== '' ? ' — ' . $description : ''),
        'entity' => 'followups',
        'entity_id' => $id,
        'created_by' => Auth::id(),
        'created_at' => $now,
    ]);
    Audit::log('followups.create', 'followups', $id);
    return ['پیگیری جدید برای ' . Jalali::toJalali($due) . ' ثبت شد.', $id];
}

/** Today as Jalali text — the default due date of a manually created follow-up. */
function followup_default_due_date(): string {
    return Jalali::toJalali(date('Y-m-d'));
}

/**
 * Matrix view of the follow-up centre: one row per customer (including customers
 * with no follow-up at all, whose cells stay empty) and one column per follow-up
 * turn, so column N holds every customer's Nth follow-up. Each cell can record
 * the result of an open follow-up or correct one that is already recorded, and
 * the first empty turn of every row creates the next follow-up by hand.
 */
function render_followup_matrix(): string {
    Auth::requireCan('followups.view');
    $search = SearchQuery::fromInput($_GET['q'] ?? null);
    $q = $search->value;
    $errors = $search->error === null ? [] : [$search->error];

    $pageValue = $_GET['page'] ?? '1';
    $page = is_scalar($pageValue) ? max(1, (int)Jalali::en((string)$pageValue)) : 1;
    $per = 20;

    $where = 'c.deleted_at IS NULL';
    $params = [];
    if (!$errors && $q !== '') {
        // Same compact-name rule as the customers list: the full name goes in as
        // ONE expression so "محمد رضا" and "محمدرضا" both match.
        [$predicate, $bind] = $search->predicate([
            "CONCAT_WS(' ', c.first_name, c.last_name)",
            'c.mobile',
            'c.customer_code',
        ], [1, 2]);
        if ($predicate !== '') { $where .= " AND $predicate"; $params = $bind; }
    }

    // The column count is a GLOBAL maximum, not a per-page one, so the header
    // does not shrink or grow as the user pages through customers.
    $columns = (int)DB::value('SELECT COALESCE(MAX(total),0) FROM (SELECT COUNT(*) total FROM followups WHERE deleted_at IS NULL GROUP BY customer_id) counts');

    $total = 0; $pages = 1; $rows = [];
    if (!$errors) {
        $total = (int)DB::value("SELECT COUNT(*) FROM customers c WHERE $where", $params);
        $pages = max(1, (int)ceil($total / $per));
        $page = min($page, $pages); // a stale page number must not show an empty table
        $rows = DB::select("SELECT c.id, c.first_name, c.last_name, c.mobile, c.status FROM customers c WHERE $where ORDER BY c.last_name, c.first_name, c.id LIMIT $per OFFSET " . (($page - 1) * $per), $params);
    } else {
        http_response_code(400);
        $page = 1;
    }

    // Every follow-up of the customers on this page in ONE query (no N+1), ordered
    // so each customer's list is already 1st, 2nd, 3rd by due date.
    $byCustomer = [];
    if ($rows) {
        $ids = array_map(static fn(array $row): int => (int)$row['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));
        foreach (DB::select("SELECT id, customer_id, due_date, status, result, priority FROM followups WHERE deleted_at IS NULL AND customer_id IN ($in) ORDER BY customer_id, due_date, id", $ids) as $f) {
            $byCustomer[(int)$f['customer_id']][] = $f;
        }
    }

    $statusMeta = [
        'pending' => ['در انتظار', 'warning'],
        'contacted' => ['تماس گرفته شد', 'info'],
        'not_answered' => ['پاسخ نداد', 'dark'],
        'interested' => ['علاقه‌مند', 'warning'],
        'booked' => ['رزرو شد', 'success'],
        'requested_later' => ['تماس بعداً', 'secondary'],
        'refused' => ['رد کرد', 'danger'],
        'sms' => ['پیامک', 'primary'],
        'telegram' => ['تلگرام', 'info'],
    ];
    $priorityMeta = ['high' => ['بالا', 'danger'], 'normal' => ['عادی', 'info'], 'low' => ['پایین', 'secondary']];
    $canManage = Auth::can('followups.manage');
    // One turn beyond the deepest chain, so every row always has an empty cell to
    // create its next follow-up in — including the busiest customer.
    $turns = $columns + 1;
    $defaultDue = followup_default_due_date();
    // Keeps the user on the same rows after a cell form is submitted.
    $returnParams = [];
    if ($q !== '') $returnParams['q'] = $q;
    if ($page > 1) $returnParams['page'] = $page;

    ob_start(); ?>
<?php if ($errors): ?><div class="alert alert-danger" role="alert"><?=implode('<br>', array_map('e', $errors))?></div><?php endif;?>
<div class="card p-3">
  <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
    <form method="get" class="d-flex flex-wrap gap-2 align-items-center" role="search">
      <input type="hidden" name="r" value="followups.matrix">
      <input type="search" name="q" value="<?=e($q)?>" class="form-control w-auto" dir="auto" maxlength="<?=SearchQuery::MAX_LENGTH?>" placeholder="نام کامل، موبایل یا کد مشتری" aria-label="جستجوی مشتری در ماتریس پیگیری">
      <button class="btn btn-soft">جستجو</button>
      <?php if ($q !== '' || $errors): ?><a class="btn btn-soft" href="<?=e(url('followups.matrix'))?>">پاک‌کردن جستجو</a><?php endif; ?>
    </form>
    <div class="d-flex gap-2">
      <a class="btn btn-soft" href="<?=url('followups',['filter'=>'active'])?>"><i class="bi bi-telephone-outbound"></i> نمایش فهرستی</a>
      <span class="small text-muted align-self-center"><i class="bi bi-info-circle"></i> ستون‌ها به ترتیب پیگیری‌ها هستند (پیگیری ۱، ۲، ۳ ...)</span>
    </div>
  </div>
  <div class="table-responsive matrix-scroll">
    <table class="table align-middle matrix-table">
      <thead>
        <tr>
          <th scope="col" class="matrix-customer-head">مشتری</th>
          <?php for ($i = 1; $i <= $turns; $i++): ?>
          <th scope="col" class="matrix-turn-head">پیگیری <?=Jalali::fa($i)?></th>
          <?php endfor; ?>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $c):
        $name = trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''));
        if ($name === '') $name = '—';
        $turn = 0;
      ?>
        <tr>
          <th scope="row" class="matrix-customer">
            <a class="fw-bold text-decoration-none" href="<?=url('customers.show',['id'=>$c['id']])?>"><?=e($name)?></a>
            <div class="small text-muted" dir="ltr"><?=e($c['mobile'] ?? '')?></div>
            <a class="small text-decoration-none" href="<?=url('followups',['filter'=>'all','q'=>$name])?>"><i class="bi bi-telephone"></i> پیگیری‌ها</a>
          </th>
          <?php foreach (($byCustomer[(int)$c['id']] ?? []) as $f): $turn++;
            [$label, $tone] = $statusMeta[(string)$f['status']] ?? [(string)$f['status'], 'secondary'];
            $pLabel = $priorityMeta[(string)($f['priority'] ?? 'normal')][0] ?? 'عادی';
            $isOpen = followup_is_open($f);
            $formId = 'mx-fu-' . (int)$f['id'];
          ?>
          <td class="matrix-cell">
            <span class="badge text-bg-<?=e($tone)?>"><?=e($label)?></span>
            <span class="badge text-bg-light border matrix-priority" title="اولویت: <?=e($pLabel)?>"><?=e($pLabel)?></span>
            <div class="matrix-date date-time"><?=Jalali::toJalali((string)$f['due_date'])?></div>
            <?php if (trim((string)($f['result'] ?? '')) !== ''): ?>
            <div class="matrix-result"><?=e(Jalali::datesInText((string)$f['result']))?></div>
            <?php else: ?>
            <div class="matrix-result text-muted">بدون نتیجهٔ ثبت‌شده</div>
            <?php endif; ?>
            <?php if ($canManage): ?>
            <button type="button" class="btn btn-sm <?=$isOpen ? 'btn-primary' : 'btn-outline-primary'?> matrix-action d-block mt-1" data-bs-toggle="collapse" data-bs-target="#<?=e($formId)?>" aria-expanded="false" aria-controls="<?=e($formId)?>">
              <i class="bi <?=$isOpen ? 'bi-pencil-square' : 'bi-pencil'?>"></i> <?=$isOpen ? 'ثبت نتیجه' : 'ویرایش نتیجه'?>
            </button>
            <div class="collapse" id="<?=e($formId)?>">
              <?php if ($isOpen): ?>
              <form method="post" class="followup-action-form matrix-form">
                <?=View::csrf()?>
                <input type="hidden" name="id" value="<?=(int)$f['id']?>">
                <input type="hidden" name="matrix_action" value="record">
                <label class="form-label small mb-1" for="<?=e($formId)?>-status">وضعیت</label>
                <select name="status" id="<?=e($formId)?>-status" class="form-select form-select-sm fu-status-select mb-1">
                  <option value="contacted">تماس گرفته شد</option>
                  <option value="not_answered">پاسخ نداد</option>
                  <option value="sms">پیامک فرستادم</option>
                  <option value="telegram">تلگرام فرستادم</option>
                  <option value="interested">علاقه‌مند</option>
                  <option value="booked" class="text-success">رزرو شد ✓</option>
                  <option value="requested_later">تماس بعداً</option>
                  <option value="refused" class="text-danger">رد کرد</option>
                </select>
                <label class="form-label small mb-1" for="<?=e($formId)?>-result">نتیجه پیگیری</label>
                <input name="result" id="<?=e($formId)?>-result" class="form-control form-control-sm mb-1" placeholder="یادداشت نتیجه...">
                <input type="number" name="refollow_days" min="1" max="365" class="form-control form-control-sm fu-refollow-days d-none mb-1" placeholder="پیگیری مجدد بعد از چند روز؟" title="خالی = پیگیری مجدد ساخته نشود">
                <button class="btn btn-sm btn-primary w-100"><i class="bi bi-check-lg"></i> ثبت نتیجه</button>
              </form>
              <?php else: ?>
              <form method="post" class="matrix-form">
                <?=View::csrf()?>
                <input type="hidden" name="id" value="<?=(int)$f['id']?>">
                <input type="hidden" name="matrix_action" value="edit">
                <label class="form-label small mb-1" for="<?=e($formId)?>-edit-status">وضعیت</label>
                <select name="status" id="<?=e($formId)?>-edit-status" class="form-select form-select-sm mb-1" required>
                  <?php foreach (['pending'=>'در انتظار','contacted'=>'تماس گرفته شد','not_answered'=>'پاسخ نداد','interested'=>'علاقه‌مند','booked'=>'رزرو شد','requested_later'=>'تماس بعداً','refused'=>'رد کرد','sms'=>'پیامک','telegram'=>'تلگرام'] as $value=>$statusLabel): ?>
                  <option value="<?=e($value)?>" <?=(string)$f['status']===$value?'selected':''?>><?=e($statusLabel)?></option>
                  <?php endforeach; ?>
                </select>
                <label class="form-label small mb-1" for="<?=e($formId)?>-edit-result">نتیجه پیگیری</label>
                <input name="result" id="<?=e($formId)?>-edit-result" class="form-control form-control-sm mb-1" value="<?=e(Jalali::datesInText((string)($f['result'] ?? '')))?>" placeholder="یادداشت نتیجه...">
                <button class="btn btn-sm btn-primary w-100"><i class="bi bi-check-lg"></i> ذخیره تغییرات</button>
              </form>
              <?php endif; ?>
            </div>
            <?php endif; ?>
            <a class="matrix-link" href="<?=url('customers.show',['id'=>$c['id']])?>"><i class="bi bi-box-arrow-up-left"></i> پروندهٔ مشتری</a>
          </td>
          <?php endforeach; ?>
          <?php if ($canManage): $createId = 'mx-new-' . (int)$c['id']; ?>
          <td class="matrix-cell matrix-create">
            <button type="button" class="btn btn-sm btn-outline-success matrix-action d-block" data-bs-toggle="collapse" data-bs-target="#<?=e($createId)?>" aria-expanded="false" aria-controls="<?=e($createId)?>">
              <i class="bi bi-plus-lg"></i> ایجاد پیگیری
            </button>
            <div class="collapse" id="<?=e($createId)?>">
              <form method="post" class="matrix-form">
                <?=View::csrf()?>
                <input type="hidden" name="customer_id" value="<?=(int)$c['id']?>">
                <input type="hidden" name="matrix_action" value="create">
                <label class="form-label small mb-1" for="<?=e($createId)?>-due">تاریخ سررسید</label>
                <?=View::dateInput('due_date', $defaultDue, true, $createId . '-due')?>
                <label class="form-label small mb-1 mt-1" for="<?=e($createId)?>-priority">اولویت</label>
                <select name="priority" id="<?=e($createId)?>-priority" class="form-select form-select-sm mb-1">
                  <option value="normal">عادی</option>
                  <option value="high">بالا</option>
                  <option value="low">پایین</option>
                </select>
                <label class="form-label small mb-1" for="<?=e($createId)?>-desc">شرح</label>
                <input name="description" id="<?=e($createId)?>-desc" class="form-control form-control-sm mb-1" placeholder="مثلاً: پیگیری تلفنی سفارش">
                <button class="btn btn-sm btn-success w-100"><i class="bi bi-plus-lg"></i> ثبت پیگیری</button>
              </form>
            </div>
          </td>
          <?php $turn++; ?>
          <?php endif; ?>
          <?php for (; $turn < $turns; $turn++): ?><td class="matrix-cell matrix-empty">—</td><?php endfor; ?>
        </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="<?=$turns + 1?>" class="empty py-4 text-center"><i class="bi bi-people fs-4 d-block mb-2"></i> مشتری‌ای با این مشخصات یافت نشد.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <div class="small text-muted">تعداد مشتریان: <?=Jalali::fa($total)?> — ردیف‌های خالی یعنی برای آن مشتری در آن نوبت پیگیری‌ای ثبت نشده است.<?=$canManage ? ' دکمهٔ «ایجاد پیگیری» در اولین خانهٔ خالی هر مشتری، پیگیری بعدی را به‌صورت دستی ثبت می‌کند.' : ''?></div>
  <?=render_pager('followups.matrix', $page, $pages, $q)?>
</div>
<?php return (string)ob_get_clean(); }

function render_pager(string $module, int $page, int $pages, ?string $q, array $filters = []): string { if($pages<=1) return ''; $mk=function(int $p) use ($module,$q,$filters){ $params=$filters; if($q!==null&&$q!=='')$params['q']=$q; if($p>1)$params['page']=$p; return url($module,$params); }; $h='<nav class="mt-3"><ul class="pagination pagination-sm justify-content-center mb-0">'; $h.='<li class="page-item '.($page<=1?'disabled':'').'"><a class="page-link" href="'.e($mk($page-1)).'">قبلی</a></li>'; $start=max(1,$page-2); $end=min($pages,$page+2); for($p=$start;$p<=$end;$p++){ $h.='<li class="page-item '.($p===$page?'active':'').'"><a class="page-link" href="'.e($mk($p)).'">'.Jalali::fa($p).'</a></li>'; } $h.='<li class="page-item '.($page>=$pages?'disabled':'').'"><a class="page-link" href="'.e($mk($page+1)).'">بعدی</a></li></ul></nav>'; return $h; }
/** Thin wrappers so the module form and its handlers stay readable. */

/**
 * Extra services performed during one session. They are edited as a small
 * repeater: an empty row is ignored, so the form can always show spare rows.
 */
function session_addons_form(?int $sessionId): string {
    $rows = [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['addons'])) {
        foreach ((array)$_POST['addons'] as $row) {
            $title = trim((string)($row['title'] ?? ''));
            if ($title === '' && empty($row['price'])) continue;
            $rows[] = ['title' => $title, 'duration_minutes' => (string)($row['duration_minutes'] ?? ''), 'price' => (string)($row['price'] ?? '')];
        }
    } elseif ($sessionId) {
        $rows = DB::select('SELECT title, duration_minutes, price FROM session_addons WHERE session_id = ? ORDER BY id', [$sessionId]);
    }
    while (count($rows) < 3) $rows[] = ['title' => '', 'duration_minutes' => '', 'price' => ''];

    $html = '<div class="addons-block mt-4"><h5 class="mb-1">خدمات اضافه</h5>'
        . '<p class="form-text mt-0">اگر در این جلسه خدمت اضافه‌ای انجام شد (مثلاً سنگ داغ یا وقت اضافه)، اینجا ثبت کنید؛ مبلغش به مبلغ نهایی جلسه اضافه می‌شود و در گزارش‌های مالی می‌آید.</p>'
        . '<div class="table-responsive"><table class="table table-sm align-middle addons-table"><thead><tr>'
        . '<th style="min-width:220px">نوع خدمت</th><th style="width:130px">مدت (دقیقه)</th><th style="width:170px">مبلغ</th></tr></thead><tbody>';
    foreach (array_values($rows) as $i => $row) {
        $html .= '<tr>'
            . '<td><input class="form-control form-control-sm" name="addons[' . $i . '][title]" value="' . e((string)$row['title']) . '" placeholder="مثلاً سنگ داغ"></td>'
            . '<td><input type="number" min="0" max="600" class="form-control form-control-sm" name="addons[' . $i . '][duration_minutes]" value="' . e((string)$row['duration_minutes']) . '"></td>'
            . '<td><input type="number" min="0" step="1000" class="form-control form-control-sm" name="addons[' . $i . '][price]" value="' . e((string)$row['price']) . '"></td>'
            . '</tr>';
    }
    $html .= '</tbody></table></div>'
        . '<div class="form-text">ردیف خالی نادیده گرفته می‌شود. اگر همه را پاک کنید، کل خدمات اضافهٔ این جلسه حذف می‌شود.</div></div>';
    return $html;
}

/** Read the posted add-on rows and store them, keeping the session total right. */
function save_session_addons(int $sessionId): void {
    if ($sessionId <= 0 || !array_key_exists('addons', $_POST)) return;

    $rows = [];
    $total = 0.0;
    foreach ((array)$_POST['addons'] as $row) {
        // cleanString() returns null for an empty value, which the NOT NULL
        // column would reject — normalise first, then skip the empty row.
        $title = trim((string)(Security::cleanString((string)($row['title'] ?? '')) ?? ''));
        if ($title === '') continue;
        $minutes = max(0, min(600, (int)($row['duration_minutes'] ?? 0)));
        $price = max(0, (float)Jalali::en((string)($row['price'] ?? '0')));
        $rows[] = ['title' => $title, 'duration_minutes' => $minutes, 'price' => $price];
        $total += $price;
    }

    $previous = (float)DB::value('SELECT COALESCE(addons_total, 0) FROM massage_sessions WHERE id = ?', [$sessionId]);
    DB::exec('DELETE FROM session_addons WHERE session_id = ?', [$sessionId]);
    foreach ($rows as $row) {
        DB::insert('session_addons', [
            'session_id' => $sessionId,
            'title' => $row['title'],
            'duration_minutes' => $row['duration_minutes'],
            'price' => $row['price'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
    // final_amount always carries the add-ons, so every report that sums it
    // keeps working. Only the difference is applied, so editing one add-on row
    // does not double-charge the others.
    DB::exec(
        'UPDATE massage_sessions SET addons_total = ?, final_amount = GREATEST(0, COALESCE(final_amount,0) - ? + ?), updated_at = NOW() WHERE id = ?',
        [$total, $previous, $total, $sessionId]
    );
}

/** Read-only list for the session page. */
function session_addons_block(int $sessionId): string {
    $rows = DB::select('SELECT title, duration_minutes, price FROM session_addons WHERE session_id = ? ORDER BY id', [$sessionId]);
    if ($rows === []) return '';
    $html = '<div class="col-12 mt-1"><div class="card p-3"><h6 class="mb-2">خدمات اضافه</h6><table class="table table-sm mb-0"><thead><tr><th>خدمت</th><th>مدت</th><th>مبلغ</th></tr></thead><tbody>';
    $total = 0.0;
    foreach ($rows as $row) {
        $total += (float)$row['price'];
        $html .= '<tr><td>' . e((string)$row['title']) . '</td><td>' . Jalali::fa((int)$row['duration_minutes']) . ' دقیقه</td><td>' . money($row['price']) . '</td></tr>';
    }
    $html .= '</tbody><tfoot><tr class="fw-bold"><td colspan="2">جمع خدمات اضافه</td><td>' . money($total) . '</td></tr></tfoot></table></div></div>';
    return $html;
}

function image_field_html(string $current): string {
    return \App\Support\ImageUpload::fieldHtml($current);
}

function apply_upload(string $module, array &$data): array {
    global $modules;
    if (!isset($modules[$module]['image'])) return [];
    return \App\Support\ImageUpload::store($_FILES['image_file'] ?? [], $data, !empty($_POST['image_remove']));
}

function module_form(string $module, ?int $id=null, array $errors=[]): string { global $modules; $def=$modules[$module]; $row=$id?DB::row('SELECT * FROM '.$def['table'].' WHERE id=?',[$id]):[]; ob_start(); if($errors) echo '<div class="alert alert-danger">'.implode('<br>',array_map('e',$errors)).'</div>'; ?><form method="post" class="card p-4"<?=isset($def['image'])?' enctype="multipart/form-data"':''?>><?=View::csrf()?><div class="row g-3"><?php foreach($def['fields'] as $n=>$f): ?><div class="col-md-6 <?=($f[1]==='textarea'||$f[1]==='services_multi')?'col-lg-12':''?>"><?=input_html($n,$f,$errors && $f[1]==='checkbox' ? (($_POST[$n]??null)==='1' ? 1 : 0) : ($row[$n] ?? null))?></div><?php endforeach;?><?php if(isset($def['image'])): ?><div class="col-12"><?=image_field_html((string)($row['image'] ?? ''))?></div><?php endif;?></div><?php if($module==='sessions') echo session_addons_form($id); ?><div class="mt-4 d-flex gap-2"><button class="btn btn-primary">ذخیره</button><a class="btn btn-soft" href="<?=url($module)?>">انصراف</a></div></form><?php return (string)ob_get_clean(); }
/** Virtual form-only fields handled by services, not persisted as columns. */
function virtual_fields(string $module): array {
    global $modules;
    $out = [];
    foreach ($modules[$module]['fields'] ?? [] as $name => $f) {
        if (in_array('virtual', (array)$f, true)) $out[] = $name;
    }
    return $out;
}

function session_commission_snapshot(array &$data, ?int $sessionId = null): ?string {
    $customerId=(int)($data['customer_id']??0);
    if($customerId<=0) return null;
    if($sessionId && ArabCommission::hasSessionColumn()) {
        $old=DB::row('SELECT customer_id FROM massage_sessions WHERE id=? AND deleted_at IS NULL',[$sessionId]);
        if($old && (int)$old['customer_id']===$customerId) return null; // Preserve the original rate.
    }
    try {
        $snapshot=ArabCommission::snapshotForCustomer($customerId);
        if(ArabCommission::hasSessionColumn()) $data['arab_commission_percent']=$snapshot;
        return null;
    } catch(\RuntimeException $e) { return $e->getMessage(); }
}
function handle_module(string $module, string $action): void { global $modules; $def=$modules[$module]; $table=$def['table']; if($action==='index') echo View::render($def['title'], render_module_list($module)); elseif($action==='create'){ can_module($module,'manage'); if($_SERVER['REQUEST_METHOD']==='POST'){ $data=normalize_post($def['fields']); $creditUsed=0.0; foreach(virtual_fields($module) as $vf){ if(array_key_exists($vf,$data)) $creditUsed=(float)$data[$vf]; unset($data[$vf]); } $errors=validate_fields($def['fields'],$data); $errors=array_merge($errors, apply_upload($module,$data)); if($module==='appointments') $errors=array_merge($errors, check_double_booking($data)); if(!$errors && in_array('credit_used',virtual_fields($module),true) && !Credit::isAvailable()) $errors[]='جدول اعتبار مشتری روی این دیتابیس نصب نشده است؛ ابتدا «php bin/console migrate» را اجرا کنید.'; if(!$errors && $module==='sessions' && ($error=session_commission_snapshot($data))!==null) $errors[]=$error; if(!$errors){ if($module==='customers') {$data['customer_code']='C'.date('ymd').random_int(100,999); $data['registration_date']=date('Y-m-d');} $data['created_by']=Auth::id(); $data['created_at']=date('Y-m-d H:i:s'); $id=DB::insert($table,$data); save_session_addons((int)$id); after_save($module,$id,$data,true); if(in_array('credit_used',virtual_fields($module),true)) Credit::applyForRecord($table,$id,$data+['credit_used'=>$creditUsed]); Audit::log($module.'.create',$table,$id); toast('رکورد با موفقیت ایجاد شد.'); redirect($module.'.show',['id'=>$id]); } echo View::render('افزودن '.$def['title'], module_form($module,null,$errors)); } else echo View::render('افزودن '.$def['title'], module_form($module)); } elseif($action==='edit'){ can_module($module,'manage'); $id=(int)($_GET['id']??0); if(!record_exists($table,$id)){ toast('رکورد مورد نظر یافت نشد یا حذف شده است.'); redirect($module); } if($_SERVER['REQUEST_METHOD']==='POST'){ $data=normalize_post($def['fields']); $creditUsed=0.0; foreach(virtual_fields($module) as $vf){ if(array_key_exists($vf,$data)) $creditUsed=(float)$data[$vf]; unset($data[$vf]); } $errors=validate_fields($def['fields'],$data); $errors=array_merge($errors, apply_upload($module,$data)); if($module==='appointments') $errors=array_merge($errors, check_double_booking($data,$id)); if(!$errors && in_array('credit_used',virtual_fields($module),true) && !Credit::isAvailable()) $errors[]='جدول اعتبار مشتری روی این دیتابیس نصب نشده است؛ ابتدا «php bin/console migrate» را اجرا کنید.'; if(!$errors && $module==='sessions' && ($error=session_commission_snapshot($data,$id))!==null) $errors[]=$error; if(!$errors){ $data['updated_at']=date('Y-m-d H:i:s'); DB::update($table,$data,'id=:id',['id'=>$id]); save_session_addons((int)$id); after_save($module,$id,$data,false); if(in_array('credit_used',virtual_fields($module),true)) Credit::applyForRecord($table,$id,$data+['credit_used'=>$creditUsed]); Audit::log($module.'.update',$table,$id); toast('رکورد بروزرسانی شد.'); redirect($module.'.show',['id'=>$id]); } echo View::render('ویرایش '.$def['title'], module_form($module,$id,$errors)); } else echo View::render('ویرایش '.$def['title'], module_form($module,$id)); } elseif($action==='delete'){ can_module($module,'manage'); $delId=(int)($_GET['id']??0); if($delId>0){ if(in_array('credit_used',virtual_fields($module),true)) Credit::reverseFor($table,$delId); DB::exec("UPDATE $table SET deleted_at=NOW() WHERE id=?",[$delId]); Audit::log($module.'.delete',$table,$delId); toast('رکورد حذف شد.'); } redirect($module); } elseif($action==='show'){ can_module($module); echo View::render($def['title'], show_record($module,(int)($_GET['id']??0))); } }
function record_exists(string $table, int $id): bool { return $id>0 && (bool)DB::value("SELECT id FROM `$table` WHERE id=? AND deleted_at IS NULL LIMIT 1",[$id]); }
function check_double_booking(array $data, int $ignoreId=0): array { if(empty($data['therapist_id'])||empty($data['appointment_date'])||empty($data['start_time'])||empty($data['end_time'])) return []; $row=DB::row("SELECT id FROM appointments WHERE therapist_id=? AND appointment_date=? AND status NOT IN ('cancelled','no_show') AND id<>? AND (start_time < ? AND end_time > ?) LIMIT 1",[$data['therapist_id'],$data['appointment_date'],$ignoreId,$data['end_time'],$data['start_time']]); return $row?['این درمانگر در بازه زمانی انتخاب‌شده نوبت دیگری دارد.']:[]; }
function after_save(string $module, int $id, array $data, bool $new): void { if($module==='sessions' && (($data['status']??'completed')==='completed')){ FollowUpService::createForSession($id); DB::insert('customer_timeline',['customer_id'=>$data['customer_id'],'type'=>'session','title'=>'ثبت جلسه ماساژ','body'=>'مبلغ: '.($data['final_amount']??0),'entity'=>'massage_sessions','entity_id'=>$id,'created_at'=>date('Y-m-d H:i:s')]); } if($module==='customers' && $new) DB::insert('customer_timeline',['customer_id'=>$id,'type'=>'registration','title'=>'ثبت‌نام مشتری','body'=>'پرونده مشتری ایجاد شد','created_at'=>date('Y-m-d H:i:s')]); }
function show_record(string $module, int $id): string { global $modules; $def=$modules[$module]; $row=$id>0?DB::row('SELECT * FROM '.$def['table'].' WHERE id=? AND deleted_at IS NULL',[$id]):null; if(!$row) return '<div class="alert alert-warning">رکورد مورد نظر یافت نشد یا حذف شده است.</div>'; ob_start(); ?><div class="card p-4"><div class="d-flex justify-content-between align-items-center"><h3 class="m-0"><?=e($def['title'])?> #<?=Jalali::fa($id)?></h3><div class="d-flex gap-2"><a class="btn btn-soft" href="<?=url($module)?>">بازگشت به لیست</a><?php if(Auth::can($def['perm'].'.manage')): ?><a class="btn btn-outline-primary" href="<?=url($module.'.edit',['id'=>$id])?>">ویرایش</a><?php endif;?></div></div><div class="row g-3 mt-2"><?php foreach($def['fields'] as $n=>$f): ?><div class="col-md-6"><div class="meta"><span><?=e($f[0])?></span><b><?=display_value($n,$f,$row[$n]??'')?></b></div></div><?php endforeach;?></div><?php if($module==='sessions') echo session_addons_block($id); ?></div><?php if($module==='customers') echo customer_profile_extra($id); return (string)ob_get_clean(); }
function customer_profile_extra(int $id): string {
    $metrics = DB::row("SELECT COUNT(*) visits, MIN(massage_date) first_visit, MAX(massage_date) last_visit, COALESCE(SUM(final_amount),0) total, AVG(final_amount) avg_spend, AVG(satisfaction_score) avg_score FROM massage_sessions WHERE customer_id=? AND status='completed'", [$id]);
    $timeline = DB::select('SELECT * FROM customer_timeline WHERE customer_id=? AND deleted_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 50', [$id]);
    // Attach the current status of referenced followups so the timeline can show
    // whether each followup was actually completed (e.g. "رزرو شد") or still pending.
    $fuStatuses = [];
    $fuIds = array_filter(array_unique(array_map(fn($e)=>(int)($e['entity_id']??0), array_filter($timeline, fn($e)=>in_array($e['type'],['followup','followup_done','followup_scheduled','followup_created'],true)))), fn($v)=>$v>0);
    if($fuIds){
        $in = implode(',', array_fill(0, count($fuIds), '?'));
        foreach(DB::select("SELECT id, status, due_date FROM followups WHERE id IN ($in)", array_values($fuIds)) as $fr){
            $fuStatuses[$fr['id']] = $fr;
        }
    }
    $fuStatusLabels = ['pending'=>'در انتظار تماس','contacted'=>'تماس گرفته شد','not_answered'=>'پاسخ نداد','interested'=>'علاقه‌مند','booked'=>'رزرو شد','refused'=>'رد کرد','requested_later'=>'تماس بعداً','sms'=>'پیامک','telegram'=>'تلگرام'];
    $creditBalance = Credit::balance($id);
    $creditHistory = Credit::history($id, 20);
    $creditKinds = ['earn' => 'کسب اعتبار', 'spend' => 'مصرف', 'adjust' => 'اصلاح دستی', 'refund' => 'برگشت'];
    ob_start(); ?>
    <div class="row g-3 mt-1">
      <div class="col-md-3"><div class="stat"><span>تعداد مراجعات</span><b><?=Jalali::fa($metrics['visits'] ?? 0)?></b></div></div>
      <div class="col-md-3"><div class="stat"><span>آخرین مراجعه</span><b><?=Jalali::toJalali($metrics['last_visit'] ?? '')?></b></div></div>
      <div class="col-md-3"><div class="stat"><span>کل خرید</span><b><?=money($metrics['total'] ?? 0)?></b></div></div>
      <div class="col-md-3"><div class="stat"><span>رضایت میانگین</span><b><?=Jalali::fa(round((float)($metrics['avg_score'] ?? 0), 1))?></b></div></div>
    </div>
    <div class="card p-4 mt-3">
      <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
        <h4 class="m-0"><i class="bi bi-wallet2"></i> اعتبار مشتری</h4>
        <span class="fs-5 fw-bold"><?=money($creditBalance)?></span>
      </div>
      <?php if (Auth::can('customers.manage')): ?>
      <form method="post" action="<?=url('customers.credit', ['id' => $id])?>" class="d-flex flex-wrap gap-2 align-items-end mb-3">
        <?=View::csrf()?>
        <div><label class="form-label" for="credit_amount">مبلغ (مثبت = شارژ، منفی = کسر)</label><input id="credit_amount" type="number" step="any" name="amount" class="form-control" dir="ltr" required style="max-width:200px"></div>
        <div class="flex-grow-1" style="min-width:200px"><label class="form-label" for="credit_note">دلیل</label><input id="credit_note" type="text" name="note" class="form-control" placeholder="مثلاً: شارژ دستی / اصلاح"></div>
        <button class="btn btn-primary">ثبت</button>
      </form>
      <?php endif; ?>
      <?php if ($creditHistory): ?>
      <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>زمان</th><th>نوع</th><th>مبلغ</th><th>موجودی بعد</th><th>شرح</th></tr></thead><tbody>
        <?php foreach ($creditHistory as $t): ?>
        <tr><td class="date-time"><?=e(Jalali::dateTime($t['created_at']))?></td><td><?=e($creditKinds[$t['kind']] ?? $t['kind'])?></td><td dir="ltr" class="<?=((float)$t['amount'] >= 0) ? 'text-success' : 'text-danger'?>"><?=((float)$t['amount'] >= 0 ? '+' : '') . Jalali::fa(number_format((float)$t['amount'], 0))?></td><td><?=money($t['balance_after'])?></td><td><?=e($t['note'] ?? '')?></td></tr>
        <?php endforeach; ?>
      </tbody></table></div>
      <?php else: ?><p class="empty mb-0">هنوز تراکنش اعتباری ثبت نشده است.</p><?php endif; ?>
    </div>
    <div class="card p-4 mt-3"><h4>تایم‌لاین CRM</h4><div class="timeline">
      <?php foreach ($timeline as $event): ?>
      <div>
        <time class="date-time"><?=e(Jalali::dateTime($event['created_at']))?></time>
        <b><?=e(Jalali::datesInText($event['title']))?></b>
        <?php $fuRef = in_array($event['type'],['followup','followup_done','followup_scheduled','followup_created'],true) ? ($fuStatuses[(int)($event['entity_id']??0)] ?? null) : null; ?>
        <?php if($fuRef): ?>
          <div class="small mt-1">
            <?php $st=$fuRef['status']; if($st==='booked'): ?>
              <span class="badge text-bg-success"><i class="bi bi-check2-circle"></i> انجام شد — رزرو شد</span>
            <?php elseif($st==='pending'): ?>
              <span class="badge text-bg-secondary">در انتظار انجام — سررسید <?=e(Jalali::toJalali($fuRef['due_date']))?></span>
            <?php else: ?>
              <span class="badge text-bg-info">وضعیت: <?=e($fuStatusLabels[$st] ?? $st)?></span>
            <?php endif; ?>
          </div>
        <?php endif; ?>
        <?php if($event['type']==='followup_done' && $fuRef && $fuRef['status']!=='booked'): ?><div class="small text-muted">نتیجه قبلی؛ بعداً اصلاح شد.</div><?php endif; ?>
        <p><?=nl2br(e(Jalali::datesInText($event['body'])))?></p>
      </div>
      <?php endforeach; if (!$timeline): ?><p class="empty">هنوز رویدادی ثبت نشده است.</p><?php endif; ?>
    </div></div>
    <?php return (string)ob_get_clean();
}

if ($route === 'payment.callback') {
    // The buyer returns from the gateway here. No login, no session state: the
    // authority is the only thing that identifies the order.
    $authority = trim((string)($_GET['Authority'] ?? ''));
    $gwStatus = strtoupper(trim((string)($_GET['Status'] ?? '')));
    if ($authority === '') {
        echo \App\Support\PublicSite::paymentResult(false, null, 'پاسخ درگاه ناقص بود.');
        exit;
    }
    if ($gwStatus !== '' && $gwStatus !== 'OK') {
        echo \App\Support\PublicSite::paymentResult(false, null, 'پرداخت لغو شد یا ناتمام ماند.');
        exit;
    }
    $completed = \App\Services\GiftCard::complete($authority);
    echo \App\Support\PublicSite::paymentResult((bool)$completed['ok'], $completed['card'] ?? null, (string)($completed['error'] ?? ''));
    exit;
}

$sectionKey = \App\Support\PublicSite::sectionKeyFor($route);
if (in_array($route, ['home', 'massage-types', 'massage-type', 'education', 'booking', 'gift', 'booking-status'], true) || $sectionKey !== null) {
    if (Auth::user()) redirect('dashboard');
    if ($route === 'gift') {
        $callback = trim((string)env_value('PAYMENT_CALLBACK_URL', ''));
        if ($callback === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') ? 'https' : 'http';
            $callback = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
                . \App\Support\Url::plain('payment.callback');
        }
        $giftResult = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $giftResult = \App\Services\GiftCard::create($_POST, $callback);
            if ($giftResult['ok'] && !empty($giftResult['redirect'])) {
                header('Location: ' . $giftResult['redirect']);
                exit;
            }
        }
        echo \App\Support\PublicSite::gift($giftResult);
        exit;
    }
    if ($route === 'booking-status') {
        // Public: the reference is the only credential, and it is looked up
        // across every centre so the guest does not have to remember which.
        $reference = trim((string)($_GET['ref'] ?? $_POST['ref'] ?? ''));
        $found = $reference !== '' ? \App\Services\Booking::findAnywhere($reference) : null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel') {
            if ($found === null) {
                echo \App\Support\PublicSite::bookingStatus($reference, null, true, false, 'نوبتی با این کد پیدا نشد.');
                exit;
            }
            $cancelled = \App\Services\Booking::cancel($found['section'] ?? null, $reference);
            if ($cancelled['ok']) {
                // Post/Redirect/Get so a refresh does not try to cancel again.
                header('Location: ' . \App\Support\Url::plain('booking-status', ['ref' => \App\Services\Booking::normalizeRef($reference), 'cancelled' => '1']));
                exit;
            }
            echo \App\Support\PublicSite::bookingStatus($reference, $found, true, false, (string)($cancelled['error'] ?? ''));
            exit;
        }

        echo \App\Support\PublicSite::bookingStatus($reference, $found, $reference !== '', isset($_GET['cancelled']));
        exit;
    }
    if ($route === 'booking') {
        // A POST carries the centre as a hidden field, so read both bags.
        $params = array_merge($_GET, $_POST);
        $requested = isset($params['section']) ? (string)$params['section'] : null;
        $bookingSection = \App\Services\Booking::section($requested);
        $needsChoice = Tenant::isMulti() && $bookingSection === null;
        $result = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$needsChoice) {
            $result = \App\Services\Booking::create($bookingSection, $_POST);
            if (($result['ok'] ?? false) === true) {
                // A broken SMS panel must never lose the booking.
                try {
                    // The guest has no section selected; run the SMS inside the
                    // booking's own database/section context.
                    Tenant::runAs($bookingSection, fn() => Sms::notifyAppointment([
                        'mobile' => (string)($_POST['mobile'] ?? ''),
                        'name' => (string)($_POST['name'] ?? ''),
                        'service' => (string)($result['appointment']['service'] ?? ''),
                        'date' => (string)($result['appointment']['date'] ?? ''),
                        'time' => (string)($result['appointment']['time'] ?? ''),
                        'ref' => (string)($result['ref'] ?? ''),
                    ], 'booking'));
                } catch (\Throwable $e) { /* silent: the booking already exists */ }
            }
        }
        echo \App\Support\PublicSite::booking($bookingSection, $params, $result, $needsChoice);
        exit;
    }
    if ($route === 'home') {
        echo \App\Support\PublicSite::home();
    } elseif ($route === 'massage-type') {
        $page = \App\Support\PublicSite::type((string)($_GET['slug'] ?? ''));
        if ($page === null) { http_response_code(404); echo \App\Support\PublicSite::notFound(); }
        else { echo $page; }
    } elseif ($route === 'massage-types' || $sectionKey === 'massage') {
        echo \App\Support\PublicSite::services();
    } else {
        echo \App\Support\PublicSite::education();
    }
    exit;
}

if($route==='login'){
    if($_SERVER['REQUEST_METHOD']==='POST') {
        if (Tenant::isMulti()) {
            $selected = $_POST['tenant'] ?? Tenant::current();
            if (!is_string($selected) || !Tenant::select($selected)) $error='بخش آقایان یا خانم‌ها را انتخاب کنید.';
        }
    }
    if(empty($error) && Auth::user()) redirect('dashboard');
    if($_SERVER['REQUEST_METHOD']==='POST' && empty($error)){
        // Session probe: the login form carries a token stored in the session on GET.
        // If it does not round-trip, sessions are broken (cookies blocked or the
        // server-side save path not writable) — without this check the login
        // would succeed, then bounce straight back here with no message at all.
        if(($_POST['_probe']??'')!=='' && empty($_SESSION['_login_probe']))
            $error='نشست (Session) ذخیره نمی‌شود؛ کوکی‌های مرورگر غیرفعال‌اند یا ذخیره‌سازی نشست روی سرور کار نمی‌کند. لطفاً کوکی‌ها را فعال کرده و دوباره تلاش کنید.';
        elseif(!Security::rateLimit('login',5,300)) $error='تلاش بیش از حد. چند دقیقه بعد امتحان کنید.';
        elseif(Auth::login($_POST['email']??'', $_POST['password']??'')){ unset($_SESSION['_login_probe']); redirect('dashboard'); }
        else $error='ایمیل یا رمز عبور اشتباه است.';
    }
    $_SESSION['_login_probe']=$probe=bin2hex(random_bytes(16));
    ob_start(); ?><div class="auth-card"><a class="auth-home-link" href="<?=e(\App\Support\Url::plain('home'))?>"><i class="bi bi-arrow-right"></i> صفحه اصلی</a><h1>ورود پرسنل</h1><?php if(!empty($error)): ?><div class="alert alert-danger"><?=e($error)?></div><?php endif;?><form method="post"><?=View::csrf()?><input type="hidden" name="_probe" value="<?=e($probe)?>"><?php if(Tenant::isMulti()): ?><label class="form-label" for="tenant">بخش</label><select id="tenant" name="tenant" class="form-select" required><option value="">انتخاب بخش</option><?php foreach(Tenant::all() as $code=>$tenant): ?><option value="<?=e($code)?>"<?=Tenant::current()===$code?' selected':''?>><?=e($tenant['label'])?></option><?php endforeach;?></select><?php endif;?><label class="form-label<?=Tenant::isMulti() ? ' mt-3' : ''?>">ایمیل</label><input name="email" type="email" class="form-control" required autocomplete="username"><label class="form-label mt-3">رمز عبور</label><input name="password" type="password" class="form-control" required autocomplete="current-password"><button class="btn btn-primary w-100 mt-4">ورود امن</button></form></div><?php echo View::render('ورود پرسنل', ob_get_clean()); exit;
}
if($route==='logout'){ Auth::logout(); redirect('login'); }
if($route==='profile.password'){
    Tenant::requireSelected();
Auth::requireLogin();
    if($_SERVER['REQUEST_METHOD']==='POST'){
        $current=$_POST['current_password']??''; $new=$_POST['new_password']??''; $confirm=$_POST['confirm_password']??'';
        $user=DB::row('SELECT password_hash FROM users WHERE id=?',[Auth::id()]);
        if(!$user||!password_verify($current,$user['password_hash'])) $error='رمز عبور فعلی اشتباه است.';
        elseif(strlen($new)<6) $error='رمز جدید باید حداقل ۶ کاراکتر باشد.';
        elseif($new!==$confirm) $error='تکرار رمز عبور مطابقت ندارد.';
        else{ DB::update('users',['password_hash'=>password_hash($new,PASSWORD_DEFAULT),'updated_at'=>date('Y-m-d H:i:s')],'id=:id',['id'=>Auth::id()]); Audit::log('password.change','users',Auth::id()); toast('رمز عبور با موفقیت تغییر کرد.'); redirect('dashboard'); }
    }
    ob_start(); ?><div class="card p-4" style="max-width:500px"><h3 class="mb-3">تغییر رمز عبور</h3><?php if(!empty($error)): ?><div class="alert alert-danger"><?=e($error)?></div><?php endif;?><form method="post"><?=View::csrf()?><label class="form-label">رمز عبور فعلی</label><input name="current_password" type="password" class="form-control mb-3" required><label class="form-label">رمز عبور جدید</label><input name="new_password" type="password" class="form-control mb-3" required minlength="6"><label class="form-label">تکرار رمز عبور جدید</label><input name="confirm_password" type="password" class="form-control mb-3" required minlength="6"><button class="btn btn-primary">ذخیره رمز جدید</button></form></div><?php echo View::render('تغییر رمز عبور', ob_get_clean()); exit;
}
Tenant::requireSelected();
Auth::requireLogin();

if(isset($modules[$route])) { handle_module($route,'index'); exit; }
if (preg_match('/^([a-z_]+)\.(create|edit|delete|show)$/', $route, $m) && isset($modules[$m[1]])) { handle_module($m[1], $m[2]); exit; }

if ($route === 'customers.credit') {
    Auth::requireCan('customers.manage');
    $id = (int)($_GET['id'] ?? 0);
    if (!record_exists('customers', $id)) { toast('مشتری یافت نشد.'); redirect('customers'); }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $amount = (float)Jalali::en((string)($_POST['amount'] ?? '0'));
        $note = Security::cleanString((string)($_POST['note'] ?? ''));
        if ($amount == 0.0) {
            toast('مبلغ اصلاح اعتبار نمی‌تواند صفر باشد.');
        } else {
            Credit::adjust($id, $amount, $note);
            DB::insert('customer_timeline', ['customer_id' => $id, 'type' => 'credit', 'title' => 'اصلاح دستی اعتبار', 'body' => ($amount > 0 ? '+' : '') . $amount . ($note !== '' ? ' — ' . $note : ''), 'entity' => 'customers', 'entity_id' => $id, 'created_at' => date('Y-m-d H:i:s')]);
            Audit::log('credit.adjust', 'customers', $id);
            toast('اعتبار مشتری به‌روزرسانی شد.');
        }
    }
    redirect('customers.show', ['id' => $id]);
}

if($route==='lookup'){
    // Small JSON endpoint behind the search box on relational selects. The
    // browser only needs id + label, and only for people allowed to see them.
    Auth::requireLogin();
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    $type = (string)($_GET['type'] ?? '');
    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2) { echo '[]'; exit; }

    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $queries = [
        'customer' => ['customers.view',
            "SELECT id, CONCAT(first_name,' ',last_name,' - ',mobile) label FROM customers
             WHERE deleted_at IS NULL AND (first_name LIKE ? OR last_name LIKE ? OR mobile LIKE ? OR customer_code LIKE ?)
             ORDER BY id DESC LIMIT 20"],
        'therapist' => ['therapists.view',
            "SELECT id, CONCAT(name,' (',code,')') label FROM therapists
             WHERE deleted_at IS NULL AND (name LIKE ? OR code LIKE ? OR phone LIKE ?)
             ORDER BY name LIMIT 20"],
        'service' => ['services.view',
            "SELECT id, name label FROM services
             WHERE deleted_at IS NULL AND name LIKE ? ORDER BY name LIMIT 20"],
    ];
    if (!isset($queries[$type])) { http_response_code(400); echo '[]'; exit; }
    [$permission, $sql] = $queries[$type];
    if (!Auth::can($permission)) { http_response_code(403); echo '[]'; exit; }

    $params = array_fill(0, substr_count($sql, '?'), $like);
    echo json_encode(DB::select($sql, $params), JSON_UNESCAPED_UNICODE);
    exit;
}

if($route==='sms'){
    // Manual sending. The API key never reaches the browser: the page only
    // shows what was sent and the panel settings live in Settings.
    Auth::requireCan('campaigns.view');
    $sendResult = null;
    if($_SERVER['REQUEST_METHOD']==='POST'){
        Auth::requireCan('campaigns.manage');
        $raw = (string)($_POST['recipients'] ?? '');
        $message = trim((string)($_POST['message'] ?? ''));
        $phones = [];
        foreach(preg_split('/[\s,;]+/u', $raw) ?: [] as $token){
            $token = trim($token);
            if($token === '') continue;
            $phone = Sms::normalize($token);
            if($phone === null){ $phones['invalid'][] = $token; continue; }
            $phones['valid'][$phone] = true;
        }
        $valid = array_keys($phones['valid'] ?? []);
        $invalid = $phones['invalid'] ?? [];
        $sent = 0; $failed = [];
        if($message === ''){
            $sendResult = ['error'=>'متن پیام خالی است.'];
        } elseif(!$valid){
            $sendResult = ['error'=>'هیچ شمارهٔ معتبری وارد نشده است.'];
        } elseif(count($valid) > 50){
            $sendResult = ['error'=>'در هر ارسال حداکثر ۵۰ شماره مجاز است.'];
        } else {
            foreach($valid as $phone){
                $out = Sms::send($phone, $message, 'manual');
                if($out['ok']) $sent++; else $failed[$phone] = $out['error'];
            }
            $sendResult = ['sent'=>$sent,'failed'=>$failed,'invalid'=>$invalid];
            Audit::log('sms.manual','sms_log',0,['sent'=>$sent,'failed'=>count($failed)]);
        }
    }
    $logs = Sms::recent(100);
    ob_start(); ?>
    <div class="row g-3">
      <div class="col-lg-5">
        <div class="card p-4">
          <h4 class="mb-1"><i class="bi bi-chat-dots"></i> ارسال پیامک</h4>
          <p class="text-muted small">شماره‌ها را با کاما یا خط جدید جدا کنید (حداکثر ۵۰ شماره در هر ارسال).</p>
          <?php if(!Sms::configured()): ?>
            <div class="alert alert-warning">پنل پیامک تنظیم نشده است. کلید API و خط فرستنده را در <a href="<?=e(url('settings'))?>">تنظیمات</a> وارد کنید.</div>
          <?php endif; ?>
          <?php if(!empty($sendResult['error'])): ?><div class="alert alert-danger"><?=e($sendResult['error'])?></div><?php endif; ?>
          <?php if($sendResult !== null && !isset($sendResult['error'])): ?>
            <div class="alert alert-success"><?=Jalali::fa((int)$sendResult['sent'])?> پیامک ارسال شد<?php if($sendResult['failed']): ?>، <?=Jalali::fa(count($sendResult['failed']))?> ناموفق<?php endif; ?><?php if($sendResult['invalid']): ?>، <?=Jalali::fa(count($sendResult['invalid']))?> شماره نامعتبر<?php endif; ?>.</div>
            <?php if($sendResult['failed']): ?>
              <ul class="small text-danger"><?php foreach($sendResult['failed'] as $phone=>$err): ?><li><span dir="ltr"><?=e($phone)?></span> — <?=e($err)?></li><?php endforeach; ?></ul>
            <?php endif; ?>
          <?php endif; ?>
          <form method="post">
            <?=View::csrf()?>
            <label class="form-label" for="sms_recipients">شمارهٔ گیرندگان</label>
            <textarea id="sms_recipients" name="recipients" rows="3" dir="ltr" class="form-control mb-3" placeholder="09121234567, 09129876543"><?=e((string)($_POST['recipients'] ?? ''))?></textarea>
            <label class="form-label" for="sms_message">متن پیام</label>
            <textarea id="sms_message" name="message" rows="4" maxlength="480" class="form-control mb-2"><?=e((string)($_POST['message'] ?? ''))?></textarea>
            <div class="form-text mb-3">هر پیامک فارسی حدود ۷۰ کاراکتر است؛ متن بلندتر چند پیامک حساب می‌شود.</div>
            <button class="btn btn-primary" <?=Sms::configured() ? '' : 'disabled'?>><i class="bi bi-send"></i> ارسال</button>
          </form>
        </div>
      </div>
      <div class="col-lg-7">
        <div class="card p-4">
          <h4 class="mb-3">آخرین پیامک‌ها</h4>
          <?php if(!$logs): ?>
            <p class="empty">هنوز پیامکی ارسال نشده است.</p>
          <?php else: ?>
          <div class="table-responsive"><table class="table table-sm align-middle">
            <thead><tr><th>زمان</th><th>شماره</th><th>متن</th><th>نوع</th><th>وضعیت</th></tr></thead>
            <tbody>
            <?php foreach($logs as $log): ?>
              <tr>
                <td class="text-nowrap"><?=e(Jalali::dateTime((string)$log['created_at'], true))?></td>
                <td dir="ltr"><?=e((string)$log['phone'])?></td>
                <td class="small"><?=e(mb_strimwidth((string)$log['body'], 0, 70, '…'))?></td>
                <td class="small text-muted"><?=e((string)($log['trigger_name'] ?? ''))?></td>
                <td><?php if($log['status'] === 'sent'): ?><span class="badge text-bg-success">ارسال شد</span><?php else: ?><span class="badge text-bg-danger" title="<?=e((string)$log['error'])?>">ناموفق</span><?php endif; ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php echo View::render('پیامک', ob_get_clean()); exit;
}

if($route==='online'){
    // Guest bookings arrive as pending appointments; staff confirm or cancel them.
    Auth::requireCan('appointments.view');
    if($_SERVER['REQUEST_METHOD']==='POST'){
        Auth::requireCan('appointments.manage');
        $id = (int)($_POST['id'] ?? 0);
        $action = (string)($_POST['action'] ?? '');
        $status = ['confirm'=>'confirmed','cancel'=>'cancelled'][$action] ?? null;
        if($id > 0 && $status !== null){
            DB::exec("UPDATE appointments SET status=?, updated_at=NOW() WHERE id=? AND source='online' AND deleted_at IS NULL", [$status, $id]);
            Audit::log('appointment.' . ($action === 'confirm' ? 'confirm' : 'cancel'), 'appointments', $id, ['source'=>'online']);
            if ($action === 'confirm') {
                try {
                    $confirmed = DB::row(
                        "SELECT a.start_time, a.appointment_date, a.customer_id, c.mobile, c.first_name, c.last_name, s.name service
                         FROM appointments a JOIN customers c ON c.id = a.customer_id JOIN services s ON s.id = a.service_id
                         WHERE a.id = ?", [$id]
                    );
                    if ($confirmed) {
                        Sms::notifyAppointment([
                            'mobile' => (string)$confirmed['mobile'],
                            'name' => trim($confirmed['first_name'] . ' ' . $confirmed['last_name']),
                            'service' => (string)$confirmed['service'],
                            'date' => (string)$confirmed['appointment_date'],
                            'time' => substr((string)$confirmed['start_time'], 0, 5),
                            'customer_id' => (int)$confirmed['customer_id'],
                        ], 'confirm');
                    }
                } catch (\Throwable $e) { /* the confirmation itself stands */ }
            }
            toast($action === 'confirm' ? 'نوبت تأیید شد.' : 'نوبت لغو شد.');
        }
        redirect('online');
    }
    // Without a weekly schedule online booking has no free times to offer, and
    // that is invisible from this screen unless we say so.
    $scheduled = (int)DB::value("SELECT COUNT(*) FROM therapists WHERE status='active' AND deleted_at IS NULL AND working_schedule IS NOT NULL AND working_schedule <> ''");
    $setupHint = $scheduled > 0 ? '' : '<div class="alert alert-warning d-flex justify-content-between align-items-center gap-2"><span>هیچ درمانگر فعالی «برنامه کاری هفتگی» ندارد، بنابراین صفحهٔ رزرو آنلاین زمان خالی نشان نمی‌دهد.</span><a class="btn btn-sm btn-outline-dark" href="' . e(url('therapists')) . '">ثبت برنامه کاری</a></div>';

    $pending = DB::select(
        "SELECT a.id, a.status, a.booking_ref, a.appointment_date, a.start_time, a.end_time, a.notes, a.created_at,
                c.first_name, c.last_name, c.mobile, s.name service, t.name therapist
         FROM appointments a
         JOIN customers c ON c.id = a.customer_id
         JOIN services s ON s.id = a.service_id
         JOIN therapists t ON t.id = a.therapist_id
         WHERE a.source = 'online' AND a.deleted_at IS NULL
         ORDER BY (a.status = 'pending') DESC, a.appointment_date, a.start_time LIMIT 200"
    );
    $rows = '';
    foreach($pending as $r){
        $actions = (($r['status'] ?? '') === 'pending')
            ? '<form method="post" class="d-inline">'.View::csrf().'<input type="hidden" name="id" value="'.(int)$r['id'].'"><button name="action" value="confirm" class="btn btn-sm btn-success">تأیید</button> <button name="action" value="cancel" class="btn btn-sm btn-outline-danger">لغو</button></form>'
            : '';
        $rows .= '<tr><td><span dir="ltr">'.e((string)$r['booking_ref']).'</span></td>'
            . '<td>'.e($r['first_name'].' '.$r['last_name']).'<br><small class="text-muted" dir="ltr">'.e((string)$r['mobile']).'</small></td>'
            . '<td>'.e(Jalali::toJalali((string)$r['appointment_date'])).'</td>'
            . '<td><span dir="ltr">'.e(substr((string)$r['start_time'],0,5)).'</span></td>'
            . '<td>'.e((string)$r['service']).'</td><td>'.e((string)$r['therapist']).'</td>'
            . '<td>'.status_badge((string)$r['status']).'</td><td>'.$actions.'</td></tr>';
    }
    ob_start(); ?>
    <div class="card p-4">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <div><h3 class="mb-1">نوبت‌های آنلاین</h3><p class="text-muted mb-0">نوبت‌هایی که مهمان از سایت ثبت کرده است. تا تأیید نشوند قطعی نیستند.</p></div>
        <a class="btn btn-outline-primary" target="_blank" rel="noopener" href="<?=e(\App\Support\Url::plain('booking'))?>">صفحهٔ رزرو در سایت</a>
      </div>
      <?=$setupHint?>
      <?php if(!$pending): ?>
        <p class="empty">هنوز نوبت آنلاینی ثبت نشده است.</p>
      <?php else: ?>
      <div class="table-responsive"><table class="table align-middle">
        <thead><tr><th>کد</th><th>مهمان</th><th>تاریخ</th><th>ساعت</th><th>خدمت</th><th>درمانگر</th><th>وضعیت</th><th>عملیات</th></tr></thead>
        <tbody><?=$rows?></tbody>
      </table></div>
      <?php endif; ?>
    </div>
    <?php echo View::render('نوبت‌های آنلاین', ob_get_clean()); exit;
}

if($route==='dashboard'){ Auth::requireCan('dashboard.view'); $today=date('Y-m-d'); $monthStart=Jalali::startOfMonth($today);
 $stats=['appt'=>DB::value('SELECT COUNT(*) FROM appointments WHERE appointment_date=? AND deleted_at IS NULL',[$today]),'sessions'=>DB::value("SELECT COUNT(*) FROM massage_sessions WHERE massage_date=? AND status='completed' AND deleted_at IS NULL",[$today]),'revenue'=>DB::value("SELECT COALESCE(SUM(final_amount),0) FROM massage_sessions WHERE massage_date=? AND status='completed' AND deleted_at IS NULL",[$today]),'month'=>DB::value("SELECT COALESCE(SUM(final_amount),0) FROM massage_sessions WHERE massage_date BETWEEN ? AND ? AND status='completed' AND deleted_at IS NULL",[$monthStart,$today]),'new'=>DB::value('SELECT COUNT(*) FROM customers WHERE registration_date=? AND deleted_at IS NULL',[$today]),'follow'=>DB::value("SELECT COUNT(*) FROM followups WHERE (status='pending' OR (status='requested_later' AND contacted_at IS NULL)) AND due_date<=CURDATE() AND deleted_at IS NULL")];
 $top=DB::select("SELECT s.name, SUM(ms.final_amount) revenue FROM massage_sessions ms JOIN services s ON s.id=ms.service_id WHERE ms.status='completed' AND ms.deleted_at IS NULL GROUP BY s.id ORDER BY revenue DESC LIMIT 5");
 // --- Inventory low-stock alarm ---
 $lowStock = DB::select("SELECT * FROM inventory_items WHERE deleted_at IS NULL AND status='active' AND quantity < minimum_quantity ORDER BY (minimum_quantity - quantity) DESC LIMIT 100");
 $lowCount = count($lowStock);
 $overdueFollow = DB::select("SELECT f.*, CONCAT(c.first_name,' ',c.last_name) customer_name, c.mobile FROM followups f JOIN customers c ON c.id=f.customer_id AND c.deleted_at IS NULL WHERE f.due_date < CURDATE() AND (f.status='pending' OR (f.status='requested_later' AND f.contacted_at IS NULL)) AND (f.deleted_at IS NULL) ORDER BY f.due_date ASC LIMIT 5");

 ob_start(); ?>
<div class="row g-3">
<?php foreach([['نوبت‌های امروز',$stats['appt'],'bi-calendar2-check',''],['جلسات امروز',$stats['sessions'],'bi-clipboard-heart',''],['درآمد امروز',money($stats['revenue']),'bi-cash',''],['درآمد ماه جاری شمسی',money($stats['month']),'bi-graph-up',''],['مشتریان جدید',$stats['new'],'bi-person-plus',''],['پیگیری معوق/امروز',$stats['follow'],'bi-telephone', $stats['follow']>0?'text-danger':'']] as $s): ?>
<div class="col-md-4 col-xl-2"><div class="stat <?= $s[3] ? 'border border-danger border-2' : '' ?>"><i class="bi <?=$s[2]?>"></i><span><?=$s[0]?></span><b class="<?=$s[3]?>"><?=$s[1]?></b></div></div>
<?php endforeach;?>
</div>

<?php if($lowCount>0): ?>
<div class="alert-card inventory-alert mt-4">
  <div class="d-flex align-items-center justify-content-between mb-3">
    <h4 class="m-0"><i class="bi bi-exclamation-triangle-fill text-danger ms-2"></i> هشدار موجودی انبار - <?= Jalali::fa($lowCount) ?> قلم زیر حداقل</h4>
    <a href="<?=url('inventory')?>" class="btn btn-sm btn-danger"><i class="bi bi-box-seam"></i> مدیریت انبار</a>
  </div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead><tr><th>کالا</th><th>دسته</th><th>موجودی فعلی</th><th>حداقل مجاز</th><th>کمبود</th><th>واحد</th><th>وضعیت</th><th>عملیات</th></tr></thead>
      <tbody>
      <?php foreach($lowStock as $it): $short = max(0, (float)$it['minimum_quantity'] - (float)$it['quantity']); ?>
        <tr class="table-danger-light">
          <td><b><?=e($it['name'])?></b></td>
          <td><?=e($it['category']??'-')?></td>
          <td><span class="badge text-bg-danger"><?= Jalali::fa($it['quantity']) ?></span></td>
          <td><?= Jalali::fa($it['minimum_quantity']) ?></td>
          <td><span class="text-danger fw-bold"><?= Jalali::fa($short) ?></span></td>
          <td><?= e($it['unit']??'-') ?></td>
          <td><?= status_badge($it['status']) ?></td>
          <td><a class="btn btn-sm btn-outline-danger" href="<?=url('inventory.edit',['id'=>$it['id']])?>">افزایش موجودی</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="small text-muted mt-2"><i class="bi bi-info-circle"></i> این اقلام موجودی‌شان کمتر از حد حداقل تعریف‌شده است. لطفاً نسبت به سفارش مجدد اقدام کنید.</div>
</div>
<?php endif; ?>

<div class="row g-3 mt-1">
  <div class="col-lg-8">
    <div class="card p-4">
      <h4><i class="bi bi-graph-up-arrow"></i> روند درآمد ۳۰ روز اخیر</h4>
      <canvas id="revenueChart" data-url="<?=url('api.revenue')?>"></canvas>
    </div>
    <?php if(!empty($overdueFollow)): ?>
    <div class="card p-4 mt-3 border-warning">
      <div class="d-flex justify-content-between align-items-center mb-2">
        <h5 class="m-0"><i class="bi bi-telephone-exclamation text-warning"></i> پیگیری‌های معوق فوری</h5>
        <a href="<?=url('followups',['filter'=>'active'])?>" class="btn btn-sm btn-warning">مشاهده همه</a>
      </div>
      <div class="table-responsive">
        <table class="table align-middle mb-0"><thead><tr><th>تاریخ سررسید</th><th>مشتری</th><th>موبایل</th><th>شرح</th></tr></thead>
        <tbody>
          <?php foreach($overdueFollow as $of): ?>
          <tr><td class="text-danger"><?=Jalali::toJalali($of['due_date'])?></td><td><?=e($of['customer_name'])?></td><td dir="ltr"><?=e($of['mobile'])?></td><td><?=e(Jalali::datesInText($of['description']))?></td></tr>
          <?php endforeach; ?>
        </tbody></table>
      </div>
    </div>
    <?php endif; ?>
  </div>
  <div class="col-lg-4">
    <div class="card p-4">
      <h4><i class="bi bi-stars"></i> خدمات برتر</h4>
      <?php foreach($top as $r): ?><div class="d-flex justify-content-between border-bottom py-2"><span><?=e($r['name'])?></span><b><?=money($r['revenue'])?></b></div><?php endforeach;?>
      <?php if(!$top): ?><p class="empty my-3">داده‌ای برای نمایش وجود ندارد.</p><?php endif;?>
    </div>
    <div class="card p-4 mt-3 <?= $lowCount>0?'border-danger':'' ?>">
      <h5><i class="bi bi-archive"></i> وضعیت انبار</h5>
      <div class="d-flex justify-content-between align-items-center mt-3">
        <span>اقلام زیر حداقل</span>
        <b class="fs-4 <?= $lowCount>0?'text-danger':'text-success' ?>"><?= Jalali::fa($lowCount) ?></b>
      </div>
      <?php if($lowCount>0): ?>
        <div class="alert alert-danger py-2 mt-3 mb-2"><i class="bi bi-exclamation-triangle"></i> نیاز به سفارش مجدد دارید!</div>
        <a href="<?=url('inventory')?>" class="btn btn-danger w-100 btn-sm mt-2">بررسی انبار</a>
      <?php else: ?>
        <div class="alert alert-success py-2 mt-3 mb-2"><i class="bi bi-check-circle"></i> موجودی انبار در وضعیت مطلوب است.</div>
      <?php endif; ?>
      <div class="small text-muted mt-2">مجموع اقلام فعال: <?= Jalali::fa((int)DB::value("SELECT COUNT(*) FROM inventory_items WHERE deleted_at IS NULL AND status='active'")) ?></div>
    </div>
  </div>
</div>
<?php echo View::render('داشبورد', ob_get_clean()); exit; }
if($route==='api.revenue'){ header('Content-Type: application/json'); $rows=DB::select("SELECT massage_date d, SUM(final_amount) v FROM massage_sessions WHERE massage_date>=DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND status='completed' GROUP BY massage_date ORDER BY massage_date"); echo json_encode(['labels'=>array_map(fn($r)=>Jalali::toJalali($r['d']),$rows),'values'=>array_map(fn($r)=>(float)$r['v'],$rows)], JSON_UNESCAPED_UNICODE); exit; }
if($route==='followups.matrix'){
    Auth::requireCan('followups.view');
    if($_SERVER['REQUEST_METHOD']==='POST'){
        Auth::requireCan('followups.manage');
        $id=(int)($_POST['id']??0);
        $action=(string)($_POST['matrix_action']??'');
        $message=match($action){
            'record'=>followup_record_result($id,$_POST),
            'edit'=>followup_edit_result($id,$_POST),
            'create'=>followup_create_manual((int)($_POST['customer_id']??0),$_POST)[0],
            default=>'درخواست نامعتبر است.',
        };
        toast($message);
        // Stay on the same page and search the user was looking at.
        $return=[];
        $backQ=trim((string)Security::cleanString(isset($_GET['q']) ? (string)$_GET['q'] : ''));
        if($backQ!=='') $return['q']=$backQ;
        $backPage=(int)Jalali::en((string)($_GET['page']??'1'));
        if($backPage>1) $return['page']=$backPage;
        redirect('followups.matrix',$return);
    }
    echo View::render('ماتریس پیگیری', render_followup_matrix()); exit;
}
if($route==='followups'){
    Auth::requireCan('followups.view');
    if($_SERVER['REQUEST_METHOD']==='POST'){
        Auth::requireCan('followups.manage');
        // Bulk delete
        if(($_POST['bulk_action']??'')==='delete'){
            $ids=array_filter(array_map('intval',(array)($_POST['ids']??[])),fn($v)=>$v>0);
            $done=0;
            foreach($ids as $bid){
                $ex=DB::row('SELECT id FROM followups WHERE id=? AND deleted_at IS NULL',[$bid]);
                if(!$ex) continue;
                DB::exec('UPDATE followups SET deleted_at=NOW() WHERE id=?',[$bid]);
                Audit::log('followups.delete','followups',$bid);
                $done++;
            }
            toast($done>0 ? Jalali::fa($done).' پیگیری حذف شد.' : 'پیگیری برای حذف انتخاب نشده بود.');
            redirect('followups', ['filter'=>$_GET['filter']??'active','q'=>$_GET['q']??'']);
        }
        $id=(int)($_POST['id']??0);
        // Manual follow-up creation: used by the top form and by the per-row
        // «پیگیری جدید» button, which simply posts the row's customer id.
        if(isset($_POST['create_followup'])){
            [$message]=followup_create_manual((int)($_POST['customer_id']??0),$_POST);
            toast($message);
            redirect('followups', ['filter'=>$_GET['filter']??'active','q'=>$_GET['q']??'']);
        }
        if(isset($_POST['edit_result'])){
            toast(followup_edit_result($id,$_POST));
            redirect('followups', ['filter'=>$_GET['filter']??'done','q'=>$_GET['q']??'']);
        }
        if($id){
            toast(followup_record_result($id,$_POST));
        }
        redirect('followups', ['filter'=>$_GET['filter']??'active','q'=>$_GET['q']??'']);
    }
    // Generate missing followups button
    if(isset($_GET['generate'])){
        Auth::requireCan('followups.manage');
        $cnt = FollowUpService::generateDueFromLastSessions();
        toast($cnt.' پیگیری جدید ایجاد شد.');
        redirect('followups');
    }

    $filter=$_GET['filter']??'active';
    $q=trim((string)Security::cleanString(isset($_GET['q']) ? (string)$_GET['q'] : ''));
    $nameWhere=$q!=='' ? " AND CONCAT(c.first_name,' ',c.last_name) LIKE :qname" : '';
    $qParam=$q!=='' ? [':qname'=>'%'.$q.'%'] : [];
    $openStatus="(f.status='pending' OR (f.status='requested_later' AND f.contacted_at IS NULL))";
    $groups=[];
    if($filter==='active'){
        $groups=[
            'امروز'=>"f.due_date=CURDATE() AND $openStatus",
            'معوق (گذشته)'=>"f.due_date<CURDATE() AND $openStatus",
            '۷ روز آینده'=>"f.due_date>CURDATE() AND f.due_date<=DATE_ADD(CURDATE(), INTERVAL 7 DAY) AND $openStatus",
            'آینده دور'=>"f.due_date>DATE_ADD(CURDATE(), INTERVAL 7 DAY) AND $openStatus"
        ];
    } elseif($filter==='done'){
        $groups=[
            'تماس گرفته شد'=>"f.status='contacted'",
            'پاسخ نداد'=>"f.status='not_answered'",
            'علاقه‌مند'=>"f.status='interested'",
            'رزرو شد'=>"f.status='booked'",
            'پیامک'=>"f.status='sms'",
            'تلگرام'=>"f.status='telegram'",
            'رد کرد'=>"f.status='refused'",
            'تماس بعداً'=>"f.status='requested_later' AND f.contacted_at IS NOT NULL"
        ];
    } else {
        $groups=['همه پیگیری‌ها'=>"1=1"];
    }
    // Dedicated quick filters: standalone overdue / today views
    if($filter==='overdue'){
        $groups=['معوق (گذشته)'=>"f.due_date<CURDATE() AND $openStatus"];
    } elseif($filter==='today'){
        $groups=['امروز'=>"f.due_date=CURDATE() AND $openStatus"];
    }

    $totalCount=(int)DB::value("SELECT COUNT(*) FROM followups f WHERE f.deleted_at IS NULL AND $openStatus");
    $todayCount=(int)DB::value("SELECT COUNT(*) FROM followups f WHERE f.deleted_at IS NULL AND f.due_date<=CURDATE() AND $openStatus");
    $overdueCount=(int)DB::value("SELECT COUNT(*) FROM followups f WHERE f.deleted_at IS NULL AND f.due_date<CURDATE() AND $openStatus");
    $doneCount=(int)DB::value("SELECT COUNT(*) FROM followups f WHERE f.deleted_at IS NULL AND NOT $openStatus");
    $todayStr = Jalali::toJalali(date('Y-m-d'));

    ob_start();
    ?>
    <div class="followup-page">
      <div class="row g-3 mb-4">
        <div class="col-6 col-md-3"><div class="stat stat-followup"><div class="d-flex justify-content-between w-100 align-items-center"><div><span>پیگیری فعال</span><b><?=Jalali::fa($totalCount)?></b></div><i class="bi bi-telephone-outbound fs-2 text-primary"></i></div></div></div>
        <div class="col-6 col-md-3"><div class="stat stat-followup border-warning <?= $overdueCount>0?'bg-warning-subtle':'' ?>"><div class="d-flex justify-content-between w-100 align-items-center"><div><span>معوق</span><b class="text-danger"><?=Jalali::fa($overdueCount)?></b></div><i class="bi bi-exclamation-triangle fs-2 text-warning"></i></div></div></div>
        <div class="col-6 col-md-3"><div class="stat stat-followup"><div class="d-flex justify-content-between w-100 align-items-center"><div><span>امروز + معوق</span><b class="<?= $todayCount>0?'text-danger':'' ?>"><?=Jalali::fa($todayCount)?></b></div><i class="bi bi-calendar-event fs-2 text-danger"></i></div></div></div>
        <div class="col-6 col-md-3"><div class="stat stat-followup"><div class="d-flex justify-content-between w-100 align-items-center"><div><span>انجام شده</span><b><?=Jalali::fa($doneCount)?></b></div><i class="bi bi-check-circle fs-2 text-success"></i></div></div></div>
      </div>

      <div class="card p-3 mb-4">
        <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-2">
          <div class="d-flex gap-2 flex-wrap">
            <a class="btn <?=($filter==='active')?'btn-primary':'btn-soft'?>" href="<?=url('followups',['filter'=>'active'])?>"><i class="bi bi-lightning-charge"></i> فعال و معوق</a>
            <a class="btn <?=($filter==='overdue')?'btn-danger':'btn-soft'?>" href="<?=url('followups',['filter'=>'overdue'])?>"><i class="bi bi-exclamation-triangle"></i> معوق</a>
            <a class="btn <?=($filter==='today')?'btn-warning':'btn-soft'?>" href="<?=url('followups',['filter'=>'today'])?>"><i class="bi bi-calendar-event"></i> امروز</a>
            <a class="btn <?=($filter==='done')?'btn-primary':'btn-soft'?>" href="<?=url('followups',['filter'=>'done'])?>"><i class="bi bi-check2-all"></i> انجام شده</a>
            <a class="btn <?=($filter==='all')?'btn-primary':'btn-soft'?>" href="<?=url('followups',['filter'=>'all'])?>"><i class="bi bi-list-ul"></i> همه</a>
            <a class="btn btn-soft" href="<?=url('followups.matrix')?>"><i class="bi bi-grid-3x3-gap"></i> نمایش ماتریسی</a>
          </div>
          <div class="d-flex gap-2">
            <span class="small text-muted align-self-center"><i class="bi bi-calendar3"></i> امروز: <?=e($todayStr)?></span>
            <?php if(Auth::can('followups.manage')): ?>
            <button type="button" class="btn btn-sm btn-success" data-bs-toggle="collapse" data-bs-target="#fuNewFollowup" aria-expanded="false" aria-controls="fuNewFollowup"><i class="bi bi-plus-lg"></i> پیگیری جدید</button>
            <?php endif; ?>
            <a class="btn btn-sm btn-outline-secondary" href="<?=url('followups',['generate'=>1,'filter'=>$filter])?>" onclick="return confirm('پیگیری‌های جاافتاده از جلسات قبلی ساخته شوند؟')"><i class="bi bi-plus-circle"></i> ساخت پیگیری‌های جاافتاده</a>
          </div>
        </div>
        <form method="get" class="d-flex gap-2 align-items-center">
          <input type="hidden" name="r" value="followups">
          <input type="hidden" name="filter" value="<?=e($filter)?>">
          <div class="input-group input-group-sm" style="max-width:320px">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input type="text" name="q" value="<?=e($q)?>" class="form-control" placeholder="جستجوی نام مشتری...">
            <?php if($q!==''): ?><a class="btn btn-outline-secondary" href="<?=url('followups',['filter'=>$filter])?>"><i class="bi bi-x-lg"></i></a><?php endif; ?>
          </div>
          <button class="btn btn-sm btn-primary">جستجو</button>
          <?php if($q!==''): ?><span class="small text-muted">نتایج برای «<?=e($q)?>»</span><?php endif; ?>
        </form>
        <form method="post" id="bulkDeleteForm" class="mt-2" onsubmit="return confirm('پیگیری‌های انتخاب‌شده حذف شوند؟')">
          <?=View::csrf()?>
          <input type="hidden" name="bulk_action" value="delete">
          <div id="bulkBar" class="d-flex gap-2 align-items-center d-none">
            <span class="small text-muted"><b id="selCount">۰</b> رکورد انتخاب شده</span>
            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> حذف انتخاب‌شده‌ها</button>
            <button type="button" class="btn btn-sm btn-soft" onclick="fuClearSelection()"><i class="bi bi-x"></i> لغو انتخاب</button>
          </div>
        </form>
      </div>

      <?php if(Auth::can('followups.manage')): ?>
      <div class="collapse" id="fuNewFollowup">
        <div class="card p-3 mb-4 border-success">
          <h5 class="mb-3"><i class="bi bi-plus-lg text-success"></i> افزودن پیگیری جدید</h5>
          <form method="post" class="row g-2 align-items-end">
            <?=View::csrf()?>
            <input type="hidden" name="create_followup" value="1">
            <input type="hidden" name="filter" value="<?=e($filter)?>">
            <div class="col-md-4">
              <label class="form-label" for="nf_customer">مشتری <span class="text-danger">*</span></label>
              <select id="nf_customer" name="customer_id" class="form-select select-rel" data-rel-type="customer" required>
                <option value="">— انتخاب کنید —</option>
                <?php foreach(options('customer') as $o): ?><option value="<?=(int)$o['id']?>"><?=e((string)$o['label'])?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label" for="nf_due">تاریخ سررسید <span class="text-danger">*</span></label>
              <?=View::dateInput('due_date', followup_default_due_date(), true, 'nf_due')?>
            </div>
            <div class="col-md-2">
              <label class="form-label" for="nf_priority">اولویت</label>
              <select id="nf_priority" name="priority" class="form-select">
                <option value="normal">عادی</option>
                <option value="high">بالا</option>
                <option value="low">پایین</option>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label" for="nf_desc">شرح</label>
              <input id="nf_desc" name="description" class="form-control" placeholder="مثلاً: پیگیری تلفنی سفارش">
            </div>
            <div class="col-12 d-flex gap-2 mt-2">
              <button class="btn btn-success"><i class="bi bi-check-lg"></i> ثبت پیگیری</button>
              <button type="button" class="btn btn-soft" data-bs-toggle="collapse" data-bs-target="#fuNewFollowup">انصراف</button>
            </div>
          </form>
          <div class="small text-muted mt-2">اگر مشتری‌ای پیگیری فعال ندارد و در فهرست بالا دیده نمی‌شود، از همین فرم می‌توانید برایش پیگیری بسازید.</div>
        </div>
      </div>
      <?php endif; ?>

      <?php
      $hasAny = false;
      foreach($groups as $title=>$w){
        $rows=DB::select("SELECT f.*, CONCAT(c.first_name,' ',c.last_name) customer_name, c.mobile, c.status customer_status FROM followups f JOIN customers c ON c.id=f.customer_id AND c.deleted_at IS NULL WHERE f.deleted_at IS NULL AND ($w)$nameWhere ORDER BY f.due_date ASC, FIELD(f.priority,'high','normal','low'), f.id DESC LIMIT 500", $qParam);
        if(count($rows)>0) $hasAny = true;
      }
      if(!$hasAny && $filter==='active'){
        echo '<div class="card p-5 text-center"><div class="empty-state"><i class="bi bi-telephone-x fs-1 text-muted"></i><h4 class="mt-3">پیگیری فعالی وجود ندارد!</h4><p class="text-muted">در حال حاضر هیچ پیگیری معوق یا پیش‌رو ثبت نشده است. اگر جلساتی بدون پیگیری دارید، دکمه زیر را بزنید.</p><a class="btn btn-primary mt-2" href="'.url('followups',['generate'=>1]).'"><i class="bi bi-magic"></i> تولید خودکار پیگیری‌ها</a></div></div>';
      }
      ?>

      <?php foreach($groups as $title=>$w){
        $rows=DB::select("SELECT f.*, CONCAT(c.first_name,' ',c.last_name) customer_name, c.mobile, c.status customer_status FROM followups f JOIN customers c ON c.id=f.customer_id AND c.deleted_at IS NULL WHERE f.deleted_at IS NULL AND ($w)$nameWhere ORDER BY f.due_date ASC, FIELD(f.priority,'high','normal','low'), f.id DESC LIMIT 500", $qParam);
        $badgeClass = match(true){
          str_contains($title,'معوق')=> 'text-bg-danger',
          $title==='امروز'=> 'text-bg-warning',
          str_contains($title,'۷ روز')=> 'text-bg-info',
          default => 'text-bg-secondary'
        };
      ?>
      <div class="card p-0 mb-4 followup-group-card overflow-hidden">
        <div class="card-header bg-transparent d-flex justify-content-between align-items-center">
          <h5 class="mb-0"><i class="bi bi-collection"></i> <?=e($title)?> <span class="badge <?=e($badgeClass)?> ms-2"><?=Jalali::fa(count($rows))?></span></h5>
          <?php if(count($rows)>0): ?><span class="small text-muted">پیش‌فرض: تاریخ سررسید و اولویت؛ با کلیک روی سرستون، ترتیب ردیف‌های نمایشی تغییر می‌کند.</span><?php endif; ?>
        </div>
        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0 followup-table">
            <thead class="table-light"><tr><th style="width:36px"><input type="checkbox" id="fuCheckAll" title="انتخاب همه"></th><th style="min-width:110px">تاریخ سررسید</th><th style="min-width:70px">اولویت</th><th style="min-width:140px">مشتری</th><th>موبایل</th><th style="min-width:180px">شرح</th><th>نتیجه قبلی</th><th style="min-width:340px">ثبت نتیجه</th></tr></thead>
            <tbody>
            <?php foreach($rows as $r): 
              $isOverdue = ($r['due_date'] < date('Y-m-d') && ($r['status']==='pending' || ($r['status']==='requested_later' && empty($r['contacted_at']))));
              $rowClass = $isOverdue ? 'table-danger-light' : '';
            ?>
            <tr class="<?=e($rowClass)?>">
              <td><form class="fu-select-form"><?=View::csrf()?><input type="checkbox" class="form-check-input fu-row-check" name="ids[]" form="bulkDeleteForm" value="<?=$r['id']?>"></form></td>
              <td>
                <?php if($isOverdue): ?><span class="badge text-bg-danger mb-1"><i class="bi bi-exclamation-triangle"></i> معوق</span><br><?php endif; ?>
                <?=Jalali::toJalali($r['due_date'])?>
              </td>
              <td><?php $p=$r['priority']??'normal'; $pm=['high'=>['danger','بالا'], 'normal'=>['info','عادی'], 'low'=>['secondary','پایین']]; $pp=$pm[$p]??$pm['normal']; echo '<span class="badge text-bg-'.$pp[0].'">'.e($pp[1]).'</span>';?></td>
              <td>
                <a href="<?=url('customers.show',['id'=>$r['customer_id']])?>" class="fw-bold text-decoration-none"><?=e($r['customer_name'])?></a>
                <div class="small text-muted"><?=e(t($r['customer_status']??'',$r['customer_status']??''))?></div>
              </td>
              <td dir="ltr"><a href="tel:<?=e($r['mobile'])?>" class="text-decoration-none"><?=e($r['mobile'])?></a></td>
              <td><span class="text-wrap" style="max-width:200px;display:inline-block"><?=e(Jalali::datesInText($r['description']??'-'))?></span></td>
              <td><?php if(!empty($r['result'])): ?><span class="result-chip"><?=e(Jalali::datesInText($r['result']))?></span><?php else: ?><span class="text-muted small">—</span><?php endif;?><div class="small text-muted mt-1 date-time"><?php if(!empty($r['contacted_at'])) echo Jalali::dateTime($r['contacted_at']); ?></div></td>
              <td>
                <?php if($r['status']==='pending' || ($r['status']==='requested_later' && empty($r['contacted_at']))):?>
                <form method="post" class="followup-action-form"><?=View::csrf()?><input type="hidden" name="id" value="<?=$r['id']?>"><div class="d-flex flex-wrap gap-1 align-items-center">
                  <select name="status" class="form-select form-select-sm fu-status-select" style="min-width:130px;width:auto">
                    <option value="contacted">تماس گرفته شد</option>
                    <option value="not_answered">پاسخ نداد</option>
                    <option value="sms">پیامک فرستادم</option>
                    <option value="telegram">تلگرام فرستادم</option>
                    <option value="interested">علاقه‌مند</option>
                    <option value="booked" class="text-success">رزرو شد ✓</option>
                    <option value="requested_later">تماس بعداً</option>
                    <option value="refused" class="text-danger">رد کرد</option>
                  </select>
                  <input name="result" class="form-control form-control-sm" placeholder="یادداشت نتیجه..." style="min-width:120px;width:140px">
                  <input type="number" name="refollow_days" min="1" max="365" class="form-control form-control-sm fu-refollow-days d-none" placeholder="پیگیری مجدد بعد از چند روز؟" style="width:120px" title="خالی = پیگیری مجدد ساخته نشود">
                  <button class="btn btn-sm btn-primary"><i class="bi bi-check-lg"></i> ثبت</button>
                </div></form>
                <form method="post" class="mt-1" onsubmit="return confirm('این پیگیری حذف شود؟')"><?=View::csrf()?><input type="hidden" name="bulk_action" value="delete"><input type="hidden" name="ids[]" value="<?=$r['id']?>"><button class="btn btn-sm btn-link text-danger p-0 small"><i class="bi bi-trash"></i> حذف</button></form>
                <?php else:?>
                <span class="badge text-bg-<?=($r['status']==='booked'?'success':($r['status']==='refused'?'danger':'info'))?>"><?=e(t($r['status'],$r['status']))?></span>
                <?php if(Auth::can('followups.manage')): ?>
                <button type="button" class="btn btn-sm btn-outline-primary ms-1" data-bs-toggle="collapse" data-bs-target="#fu-edit-<?=$r['id']?>" aria-controls="fu-edit-<?=$r['id']?>" aria-expanded="false"><i class="bi bi-pencil"></i> ویرایش</button>
                <?php endif; ?>
                <a href="<?=url('customers.show',['id'=>$r['customer_id']])?>" class="btn btn-sm btn-soft ms-1" aria-label="مشاهده مشتری"><i class="bi bi-eye"></i></a>
                <?php if(Auth::can('followups.manage')): ?>
                <div class="collapse mt-2" id="fu-edit-<?=$r['id']?>">
                  <form method="post" class="followup-edit-form">
                    <?=View::csrf()?><input type="hidden" name="id" value="<?=$r['id']?>"><input type="hidden" name="edit_result" value="1">
                    <label class="form-label small" for="fu-status-<?=$r['id']?>">وضعیت</label>
                    <select name="status" id="fu-status-<?=$r['id']?>" class="form-select form-select-sm mb-2" required>
                      <?php foreach(['pending'=>'در انتظار','contacted'=>'تماس گرفته شد','not_answered'=>'پاسخ نداد','interested'=>'علاقه‌مند','booked'=>'رزرو شد','requested_later'=>'تماس بعداً','refused'=>'رد کرد','sms'=>'پیامک','telegram'=>'تلگرام'] as $value=>$label): ?>
                      <option value="<?=e($value)?>" <?=$r['status']===$value?'selected':''?>><?=e($label)?></option>
                      <?php endforeach; ?>
                    </select>
                    <label class="form-label small" for="fu-result-<?=$r['id']?>">نتیجه پیگیری</label>
                    <input name="result" id="fu-result-<?=$r['id']?>" class="form-control form-control-sm mb-2" value="<?=e(Jalali::datesInText($r['result']??''))?>" placeholder="یادداشت نتیجه...">
                    <button class="btn btn-sm btn-primary"><i class="bi bi-check-lg"></i> ذخیره تغییرات</button>
                  </form>
                </div>
                <?php endif; ?>
                <?php endif;?>
                <?php if(Auth::can('followups.manage')): $rowCreateId = 'fu-new-' . (int)$r['id']; ?>
                <button type="button" class="btn btn-sm btn-outline-success mt-1" data-bs-toggle="collapse" data-bs-target="#<?=e($rowCreateId)?>" aria-controls="<?=e($rowCreateId)?>" aria-expanded="false"><i class="bi bi-plus-lg"></i> پیگیری جدید</button>
                <div class="collapse mt-2" id="<?=e($rowCreateId)?>">
                  <form method="post" class="followup-create-form">
                    <?=View::csrf()?>
                    <input type="hidden" name="create_followup" value="1">
                    <input type="hidden" name="customer_id" value="<?=(int)$r['customer_id']?>">
                    <input type="hidden" name="filter" value="<?=e($filter)?>">
                    <label class="form-label small" for="<?=e($rowCreateId)?>-due">تاریخ سررسید</label>
                    <?=View::dateInput('due_date', followup_default_due_date(), true, $rowCreateId . '-due')?>
                    <label class="form-label small mt-2" for="<?=e($rowCreateId)?>-priority">اولویت</label>
                    <select name="priority" id="<?=e($rowCreateId)?>-priority" class="form-select form-select-sm mb-2">
                      <option value="normal">عادی</option>
                      <option value="high">بالا</option>
                      <option value="low">پایین</option>
                    </select>
                    <label class="form-label small" for="<?=e($rowCreateId)?>-desc">شرح</label>
                    <input name="description" id="<?=e($rowCreateId)?>-desc" class="form-control form-control-sm mb-2" placeholder="مثلاً: پیگیری بعدی همین مشتری">
                    <button class="btn btn-sm btn-success"><i class="bi bi-plus-lg"></i> ثبت پیگیری برای این مشتری</button>
                  </form>
                </div>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; if(!$rows): ?><tr><td colspan="7" class="empty py-4 text-center"><i class="bi bi-inbox fs-4 d-block mb-2"></i> موردی در این بخش وجود ندارد.</td></tr><?php endif;?>
            </tbody>
          </table>
        </div>
      </div>
      <?php } ?>
    </div>
    <?php echo View::render('مرکز پیگیری', ob_get_clean()); exit; }
if($route==='retention'){ Auth::requireCan('customers.view'); $rows=RetentionService::metrics(); ob_start(); ?><div class="card p-4"><h3>هوشمندی نگهداشت مشتری (RFM)</h3><table class="table"><tr><th>مشتری</th><th>آخرین مراجعه</th><th>تعداد</th><th>ارزش مالی</th><th>بخش</th><th>پیشنهاد</th></tr><?php foreach($rows as $r): ?><tr><td><?=e($r['first_name'].' '.$r['last_name'])?></td><td><?=Jalali::toJalali($r['last_visit'])?></td><td><?=Jalali::fa($r['visits'])?></td><td><?=money($r['monetary'])?></td><td><?=status_badge($r['segment'])?></td><td><?=e(($r['segment']==='at_risk'||$r['segment']==='lost')?'تماس فوری و پیشنهاد تخفیف بازگشت':'حفظ ارتباط و پیشنهاد رزرو بعدی')?></td></tr><?php endforeach;?></table></div><?php echo View::render('نگهداشت مشتری', ob_get_clean()); exit; }
if ($route === 'finance' || $route === 'reports') {
    Auth::requireCan(($route === 'finance' ? 'finance' : 'reports') . '.view');
    $range = new DateRange($_GET);
    // The filter itself must render even when the range is rejected.
    $paymentMethods = PaymentMethods::all();
    if ($range->isValid()) {
        $rev = DB::row("SELECT COUNT(*) sessions, COALESCE(SUM(final_amount),0) revenue, COALESCE(SUM(discount),0) discounts FROM massage_sessions WHERE status='completed' AND massage_date BETWEEN ? AND ?", [$range->from, $range->to]);
        $exp = DB::value('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date BETWEEN ? AND ? AND deleted_at IS NULL', [$range->from, $range->to]);

        // Money received per payment method in the same range. "received" is
        // what is actually paid; "open" is the rest (unpaid or partly paid), so
        // the two never add up to a number nobody can explain.
        $methodFilter = trim((string)($_GET['method'] ?? ''));
        $payWhere = "status='completed' AND massage_date BETWEEN ? AND ?";
        $payParams = [$range->from, $range->to];
        if ($methodFilter !== '') { $payWhere .= ' AND payment_method = ?'; $payParams[] = $methodFilter; }
        $payRows = DB::select(
            "SELECT payment_method,
                    COUNT(*) sessions,
                    COALESCE(SUM(CASE WHEN payment_status='paid' THEN final_amount ELSE 0 END),0) received,
                    COALESCE(SUM(CASE WHEN payment_status<>'paid' THEN final_amount ELSE 0 END),0) open_amount,
                    COALESCE(SUM(final_amount),0) total
             FROM massage_sessions WHERE $payWhere
             GROUP BY payment_method ORDER BY received DESC",
            $payParams
        );
        $payTotal = ['sessions' => 0, 'received' => 0.0, 'open_amount' => 0.0, 'total' => 0.0];
        foreach ($payRows as $row) {
            $payTotal['sessions'] += (int)($row['sessions'] ?? 0);
            $payTotal['received'] += (float)($row['received'] ?? 0);
            $payTotal['open_amount'] += (float)($row['open_amount'] ?? 0);
            $payTotal['total'] += (float)($row['total'] ?? 0);
        }
    }
    ob_start(); ?>
    <form class="card p-3 mb-3">
      <?php if ($range->errors): ?><div class="alert alert-danger" role="alert"><?=implode('<br>', array_map('e', $range->errors))?></div><?php endif; ?>
      <div class="row g-2 align-items-end">
        <input type="hidden" name="r" value="<?=e($route)?>">
        <div class="col-md-3"><label class="form-label" for="f_from">از تاریخ (شمسی)</label><?=View::dateInput('from', $range->values['from'], true)?></div>
        <div class="col-md-3"><label class="form-label" for="f_to">تا تاریخ (شمسی)</label><?=View::dateInput('to', $range->values['to'], true)?></div>
        <div class="col-md-3"><label class="form-label" for="f_method">روش پرداخت</label>
          <select id="f_method" name="method" class="form-select">
            <option value="">همهٔ روش‌ها</option>
            <?php foreach ($paymentMethods as $pm): $code = (string)$pm['code']; ?>
              <option value="<?=e($code)?>"<?=((string)($_GET['method'] ?? '') === $code) ? ' selected' : ''?>><?=e((string)$pm['label'])?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-3 d-flex gap-2"><button class="btn btn-primary"><i class="bi bi-bar-chart"></i> گزارش</button>
          <?php if ($range->isValid()): ?><a class="btn btn-soft" href="<?=e(url('export.csv', array_filter(array_merge($range->values, ['method' => $_GET['method'] ?? '']), fn($v) => $v !== '' && $v !== null)))?>"><i class="bi bi-download"></i> خروجی CSV</a><?php endif; ?>
        </div>
      </div>
    </form>
    <?php if ($range->isValid()): ?>
    <div class="row g-3">
      <div class="col-md-3"><div class="stat"><span>درآمد</span><b><?=money($rev['revenue'])?></b></div></div>
      <div class="col-md-3"><div class="stat"><span>هزینه</span><b><?=money($exp)?></b></div></div>
      <div class="col-md-3"><div class="stat"><span>سود خالص</span><b><?=money($rev['revenue']-$exp)?></b></div></div>
      <div class="col-md-3"><div class="stat"><span>تعداد جلسات</span><b><?=Jalali::fa($rev['sessions'])?></b></div></div>
    </div>
    <div class="card p-4 mt-3"><h4>درآمد بر اساس درمانگر/خدمت/منبع معرفی</h4><p>این بخش آماده چاپ و خروجی‌گیری است و داده‌ها از رکوردهای واقعی محاسبه می‌شود.</p></div>
    <div class="card p-4 mt-3">
      <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
        <h4 class="m-0">دریافتی بر اساس روش پرداخت</h4>
        <span class="text-muted small">بازهٔ <?=e(Jalali::toJalali($range->from))?> تا <?=e(Jalali::toJalali($range->to))?></span>
      </div>
      <?php if (!$payRows): ?>
        <p class="empty">در این بازه جلسه‌ای با این شرایط ثبت نشده است.</p>
      <?php else: ?>
      <div class="table-responsive"><table class="table align-middle">
        <thead><tr><th>روش پرداخت</th><th>تعداد جلسه</th><th>دریافت‌شده</th><th>باقی‌مانده (پرداخت‌نشده)</th><th>جمع کل</th></tr></thead>
        <tbody>
        <?php foreach ($payRows as $row): $code = (string)($row['payment_method'] ?? ''); ?>
          <tr>
            <td><?=e($code === '' ? 'نامشخص' : (PaymentMethods::label($code) ?? $code))?></td>
            <td><?=Jalali::fa((int)($row['sessions'] ?? 0))?></td>
            <td><strong><?=money($row['received'] ?? 0)?></strong></td>
            <td class="text-muted"><?=money($row['open_amount'] ?? 0)?></td>
            <td><?=money($row['total'] ?? 0)?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr class="fw-bold">
          <td>جمع</td>
          <td><?=Jalali::fa($payTotal['sessions'])?></td>
          <td><?=money($payTotal['received'])?></td>
          <td><?=money($payTotal['open_amount'])?></td>
          <td><?=money($payTotal['total'])?></td>
        </tr></tfoot>
      </table></div>
      <?php endif; ?>
    </div>
    <?php endif;
    echo View::render($route === 'finance' ? 'مالی' : 'گزارش‌ها', ob_get_clean());
    exit;
}
if ($route === 'export.csv') {
    Auth::requireCan('reports.view');
    $range = new DateRange($_GET);
    if (!$range->isValid()) {
        http_response_code(422);
        echo View::render('بازه تاریخ نامعتبر', '<div class="alert alert-danger">' . implode('<br>', array_map('e', $range->errors)) . '</div><a class="btn btn-soft" href="' . e(url('reports', $range->values)) . '">اصلاح بازه تاریخ</a>');
        exit;
    }
    $csvMethod = trim((string)($_GET['method'] ?? ''));
    $csvWhere = 'ms.massage_date BETWEEN ? AND ?';
    $csvParams = [$range->from, $range->to];
    if ($csvMethod !== '') { $csvWhere .= ' AND ms.payment_method = ?'; $csvParams[] = $csvMethod; }
    $rows = DB::select("SELECT ms.massage_date, CONCAT(c.first_name,' ',c.last_name) c, s.name s, t.name t, ms.final_amount, ms.payment_method FROM massage_sessions ms LEFT JOIN customers c ON c.id=ms.customer_id LEFT JOIN services s ON s.id=ms.service_id LEFT JOIN therapists t ON t.id=ms.therapist_id WHERE $csvWhere ORDER BY ms.massage_date, ms.id", $csvParams);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=report.csv');
    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF"); // UTF-8 BOM for Persian dates/names in Excel.
    fputcsv($output, ['date', 'customer', 'service', 'therapist', 'amount', 'payment_method'], ',', '"', '');
    foreach ($rows as $r) {
        $r['massage_date'] = Jalali::toJalali($r['massage_date']);
        fputcsv($output, array_values($r), ',', '"', '');
    }
    fclose($output);
    exit;
}
if ($route === 'salaries') {
    Auth::requireCan('salaries.view');
    $therapists = DB::select("SELECT id,name FROM therapists WHERE status='active'");
    $tid = (int)($_GET['therapist_id'] ?? ($therapists[0]['id'] ?? 0));
    $range = new DateRange($_GET);
    $calc = $tid && $range->isValid() ? SalaryService::calculate($tid, $range->from, $range->to) : [];
    ob_start(); ?>
    <form class="card p-3 mb-3">
      <?php if ($range->errors): ?><div class="alert alert-danger" role="alert"><?=implode('<br>', array_map('e', $range->errors))?></div><?php endif; ?>
      <div class="row g-2 align-items-end">
        <input type="hidden" name="r" value="salaries">
        <div class="col-md-3"><label class="form-label" for="therapist_id">درمانگر</label><select id="therapist_id" name="therapist_id" class="form-select"><?php foreach ($therapists as $t): ?><option value="<?=(int)$t['id']?>" <?=$tid === (int)$t['id'] ? 'selected' : ''?>><?=e($t['name'])?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label" for="f_from">از تاریخ (شمسی)</label><?=View::dateInput('from', $range->values['from'], true)?></div>
        <div class="col-md-3"><label class="form-label" for="f_to">تا تاریخ (شمسی)</label><?=View::dateInput('to', $range->values['to'], true)?></div>
        <div class="col-md-3"><button class="btn btn-primary w-100"><i class="bi bi-calculator"></i> محاسبه</button></div>
      </div>
    </form>
    <?php if ($calc): ?>
    <div class="card p-4"><h3>فیش محاسبات</h3><div class="row g-3">
      <div class="col"><div class="stat"><span>جلسات</span><b><?=Jalali::fa($calc['session_count'])?></b></div></div>
      <div class="col"><div class="stat"><span>فروش</span><b><?=money($calc['gross'])?></b></div></div>
      <div class="col"><div class="stat"><span>حقوق پایه</span><b><?=money($calc['base_salary'])?></b></div></div>
      <div class="col"><div class="stat"><span>پورسانت معمولی</span><b><?=money($calc['ordinary_commission'])?></b></div></div>
      <div class="col"><div class="stat"><span>پورسانت مشتری عرب</span><b><?=money($calc['arab_commission'])?></b></div></div>
      <div class="col"><div class="stat"><span>جمع پورسانت</span><b><?=money($calc['commission'])?></b></div></div>
      <div class="col"><div class="stat"><span>قابل پرداخت</span><b><?=money($calc['payable'])?></b></div></div>
    </div></div>
    <?php endif;
    echo View::render('حقوق و پورسانت', ob_get_clean());
    exit;
}
if($route==='users'){
    Auth::requireCan('users.manage');
    if($_SERVER['REQUEST_METHOD']==='POST'){
        $data=['name'=>$_POST['name'],'email'=>$_POST['email'],'role_id'=>(int)$_POST['role_id'],'status'=>$_POST['status'],'permissions'=>json_encode($_POST['permissions']??[],JSON_UNESCAPED_UNICODE),'updated_at'=>date('Y-m-d H:i:s')];
        if(!empty($_POST['password'])) $data['password_hash']=password_hash($_POST['password'],PASSWORD_DEFAULT);
        if(!empty($_POST['user_id'])){
            DB::update('users',$data,'id=:id',['id'=>(int)$_POST['user_id']]);
            Audit::log('user.update','users',(int)$_POST['user_id']);
        } else {
            if(empty($_POST['password'])){$error='رمز عبور برای کاربر جدید الزامی است.';}
            else{$data['created_at']=date('Y-m-d H:i:s'); DB::insert('users',$data); Audit::log('user.create','users',(int)DB::value('SELECT LAST_INSERT_ID()'));}
        }
        if(empty($error)){toast('کاربر ذخیره شد.'); redirect('users');}
    }
    $editUser=null; $editId=(int)($_GET['edit_id']??0);
    if($editId) $editUser=DB::row('SELECT u.*, r.name role_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?',[$editId]);
    if($_GET['delete_id']??0){
        $delId=(int)$_GET['delete_id'];
        if($delId===Auth::id()){toast('نمی‌توانید خودتان را حذف کنید.');}
        else{DB::exec('UPDATE users SET deleted_at=NOW() WHERE id=?',[$delId]); Audit::log('user.delete','users',$delId); toast('کاربر حذف شد.');}
        redirect('users');
    }
    $roles=DB::select('SELECT * FROM roles');
    $users=DB::select('SELECT u.*, r.name role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.deleted_at IS NULL ORDER BY u.id DESC');
    ob_start(); ?><div class="row g-3"><div class="col-lg-5"><form method="post" class="card p-3"><?=View::csrf()?><?php if(!empty($error)):?><div class="alert alert-danger"><?=e($error)?></div><?php endif;?><h4><?=$editUser?'ویرایش کاربر: '.e($editUser['name']):'کاربر جدید'?></h4><?php if($editUser):?><input type="hidden" name="user_id" value="<?=$editUser['id']?>"><?php endif;?><input name="name" class="form-control mb-2" placeholder="نام" value="<?=e($editUser['name']??'')?>" required><input name="email" class="form-control mb-2" placeholder="ایمیل" type="email" value="<?=e($editUser['email']??'')?>" required><input name="password" class="form-control mb-2" placeholder="<?=$editUser?'رمز جدید (خالی بگذارید تا تغییر نکند)':'رمز عبور'?>" <?=empty($editUser)?'required':''?>><select name="role_id" class="form-select mb-2"><?php foreach($roles as $r): ?><option value="<?=$r['id']?>" <?=((int)($editUser['role_id']??0)===$r['id'])?'selected':''?>><?=e($r['name'])?></option><?php endforeach;?></select><select name="status" class="form-select mb-2"><option value="active" <?=($editUser['status']??'active')==='active'?'selected':''?>>فعال</option><option value="disabled" <?=($editUser['status']??'')==='disabled'?'selected':''?>>غیرفعال</option></select><div class="d-flex gap-2"><button class="btn btn-primary">ذخیره</button><?php if($editUser):?><a class="btn btn-soft" href="<?=url('users')?>">انصراف</a><?php endif;?></div></form></div><div class="col-lg-7"><div class="card p-3"><div class="table-responsive"><table class="table"><tr><th>نام</th><th>ایمیل</th><th>نقش</th><th>وضعیت</th><th>عملیات</th></tr><?php foreach($users as $u): ?><tr><td><?=e($u['name'])?></td><td><?=e($u['email'])?></td><td><?=e($u['role'])?></td><td><?=status_badge($u['status'])?></td><td class="text-nowrap"><a class="btn btn-sm btn-outline-primary" href="<?=url('users',['edit_id'=>$u['id']])?>">ویرایش</a><?php if($u['id']!==Auth::id()):?> <a class="btn btn-sm btn-outline-danger" href="<?=url('users',['delete_id'=>$u['id']])?>" onclick="return confirm('آیا از حذف این کاربر مطمئن هستید؟')">حذف</a><?php endif;?></td></tr><?php endforeach;?></table></div></div></div></div><?php echo View::render('کاربران و نقش‌ها', ob_get_clean()); exit; }
if($route==='settings'){
    Auth::requireCan('settings.manage');
    $pmError = '';
    // Payment-method manager (see App\Services\PaymentMethods). It uses its own form/action so
    // it never overwrites the general settings below. The whole list lives in the `settings`
    // table — i.e. inside the database — so it is captured by backups and reproduced on restore.
    if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['pm_action']??'')!==''){
        try {
            $methods = PaymentMethods::all();
            $code = (string)($_POST['pm_code'] ?? '');
            $label = trim((string)($_POST['pm_label'] ?? ''));
            switch ($_POST['pm_action']) {
                case 'add':
                    if ($label === '') throw new \RuntimeException('نام روش پرداخت را وارد کنید.');
                    $methods = PaymentMethods::add($methods, $label);
                    $ok = 'روش پرداخت «' . $label . '» افزوده شد.';
                    break;
                case 'rename':
                    if ($label === '') throw new \RuntimeException('نام روش پرداخت را وارد کنید.');
                    $methods = PaymentMethods::rename($methods, $code, $label);
                    $ok = 'نام روش پرداخت بروزرسانی شد.';
                    break;
                case 'toggle':
                    $methods = PaymentMethods::toggle($methods, $code);
                    $ok = 'وضعیت روش پرداخت تغییر کرد.';
                    break;
                case 'delete':
                    $inUse = PaymentMethods::usageCount($code);
                    if ($inUse > 0) throw new \RuntimeException('این روش پرداخت در ' . Jalali::fa($inUse) . ' رکورد (جلسه یا هزینه) استفاده شده است و برای حفظ صحت تاریخچه نمی‌توان آن را حذف کرد؛ به‌جای آن «غیرفعال» کنید.');
                    $methods = PaymentMethods::remove($methods, $code);
                    $ok = 'روش پرداخت حذف شد.';
                    break;
                default:
                    throw new \RuntimeException('عملیات نامعتبر است.');
            }
            PaymentMethods::save($methods);
            Audit::log('payment_method.' . $_POST['pm_action'], 'settings', 0);
            toast($ok);
            redirect('settings');
        } catch (\Throwable $e) {
            $pmError = $e->getMessage();
        }
    } elseif($_SERVER['REQUEST_METHOD']==='POST'){
        $rawPercent=$_POST['settings'][ArabCommission::SETTING]??null;
        $percent=ArabCommission::percent($rawPercent);
        if($percent===null){
            $settingsError='درصد مشتری عرب باید عدد معتبر بین ۰ تا ۱۰۰ با حداکثر دو رقم اعشار باشد.';
        } else {
        // Handle logo upload
        if(!empty($_FILES['logo_file']['tmp_name'])){
            $f=$_FILES['logo_file'];
            $allowed=['image/png','image/jpeg','image/svg+xml','image/webp'];
            if(in_array($f['type'],$allowed,true)&&$f['size']<5*1024*1024){
                $ext=pathinfo($f['name'],PATHINFO_EXTENSION);
                if(!$ext)$ext='png';
                $dest='uploads/logo.'.$ext;
                $fullDest=public_path($dest);
                if(!is_dir(dirname($fullDest)))@mkdir(dirname($fullDest),0775,true);
                move_uploaded_file($f['tmp_name'],$fullDest);
                DB::exec('INSERT INTO settings (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',['logo_path',asset($dest)]);
                Audit::log('settings.logo','settings',0);
            } else { $logoError='فایل نامعتبر است. فقط PNG/JPG/SVG/WebP تا ۵ مگابایت مجاز است.'; }
        }
        // Handle favicon upload
        if(!empty($_FILES['favicon_file']['tmp_name'])){
            $f=$_FILES['favicon_file'];
            $allowed=['image/png','image/x-icon','image/svg+xml','image/webp'];
            if(in_array($f['type'],$allowed,true)&&$f['size']<2*1024*1024){
                $ext=pathinfo($f['name'],PATHINFO_EXTENSION);
                if(!$ext)$ext='png';
                $dest='uploads/favicon.'.$ext;
                $fullDest=public_path($dest);
                if(!is_dir(dirname($fullDest)))@mkdir(dirname($fullDest),0775,true);
                move_uploaded_file($f['tmp_name'],$fullDest);
                DB::exec('INSERT INTO settings (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',['favicon_path',asset($dest)]);
            }
        }
        foreach($_POST['settings']??[] as $k=>$v){ if($k===ArabCommission::SETTING) $v=$percent; DB::exec('INSERT INTO settings (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',[$k,$v]); }
        toast('تنظیمات ذخیره شد.'); redirect('settings');
        }
    }
    $keys=['brand_name'=>'نام برند','primary_color'=>'رنگ اصلی','secondary_color'=>'رنگ دوم','website_title'=>'عنوان وب‌سایت','contact_phone'=>'تلفن','contact_phone_2'=>'تلفن دوم','address'=>'آدرس','default_followup_days'=>'بازه پیگیری پیش‌فرض','currency'=>'واحد پول','credit_earn_percent'=>'درصد اعتبار خرید (٪)','default_theme'=>'تم پیش‌فرض (light/dark)','instagram'=>'اینستاگرام','telegram'=>'تلگرام','whatsapp'=>'واتساپ'];
    $currentLogo=View::setting('logo_path','');
    $currentFavicon=View::setting('favicon_path','');
    ob_start(); ?>
    <form method="post" enctype="multipart/form-data" class="card p-4">
        <?=View::csrf()?>
        <?php if(!empty($settingsError)):?><div class="alert alert-danger" role="alert"><?=e($settingsError)?></div><?php endif;?>
        <?php if(!empty($logoError)):?><div class="alert alert-danger"><?=e($logoError)?></div><?php endif;?>
        <h4 class="mb-3"><i class="bi bi-palette"></i> برندینگ و لوگو</h4>
        <div class="row g-3 mb-4">
            <div class="col-md-4">
                <label class="form-label">لوگوی سامانه</label>
                <?php if($currentLogo):?><div class="mb-2"><img src="<?=e($currentLogo)?>" alt="logo" style="max-height:80px;border-radius:12px"></div><?php endif;?>
                <input type="file" name="logo_file" accept="image/*" class="form-control">
                <div class="form-text">PNG/JPG/SVG/WebP — حداکثر ۵ مگابایت</div>
            </div>
            <div class="col-md-4">
                <label class="form-label">فاوآیکون</label>
                <?php if($currentFavicon):?><div class="mb-2"><img src="<?=e($currentFavicon)?>" alt="favicon" style="max-height:40px;border-radius:8px"></div><?php endif;?>
                <input type="file" name="favicon_file" accept="image/*" class="form-control">
                <div class="form-text">PNG/ICO/SVG — حداکثر ۲ مگابایت</div>
            </div>
        </div>
        <hr class="my-3">
        <h4 class="mb-3"><i class="bi bi-gear"></i> تنظیمات عمومی</h4>
        <div class="row g-3">
            <?php foreach($keys as $k=>$l): ?><div class="col-md-6"><label class="form-label"><?=$l?></label><input name="settings[<?=$k?>]" value="<?=e(View::setting($k,''))?>" class="form-control"></div><?php endforeach;?>
        </div>
        <hr class="my-3">
        <h4 class="mb-3"><i class="bi bi-chat-dots"></i> پنل پیامک</h4>
        <div class="row g-3">
          <div class="col-md-4">
            <label class="form-label" for="sms_provider">سرویس‌دهنده</label>
            <select id="sms_provider" name="settings[sms_provider]" class="form-select">
              <?php foreach (Sms::providers() as $code => $label): ?>
                <option value="<?=e($code)?>"<?=Sms::provider() === $code ? ' selected' : ''?>><?=e($label)?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="sms_api_key">کلید API</label>
            <input id="sms_api_key" name="settings[sms_api_key]" type="password" dir="ltr" autocomplete="off"
                   class="form-control" value="<?=e(Sms::setting('sms_api_key'))?>">
            <div class="form-text">کاوه‌نگار: API Key — ملی‌پیامک: <code dir="ltr">username:password</code></div>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="sms_sender">شمارهٔ خط فرستنده</label>
            <input id="sms_sender" name="settings[sms_sender]" class="form-control" dir="ltr"
                   value="<?=e(Sms::setting('sms_sender'))?>" placeholder="10004346">
          </div>
          <div class="col-md-6">
            <div class="form-check form-switch">
              <input type="hidden" name="settings[sms_enabled]" value="0">
              <input class="form-check-input" type="checkbox" id="sms_enabled" name="settings[sms_enabled]" value="1"<?=Sms::enabled() ? ' checked' : ''?>>
              <label class="form-check-label" for="sms_enabled">ارسال پیامک فعال باشد</label>
            </div>
            <div class="form-check form-switch">
              <input type="hidden" name="settings[sms_on_booking]" value="0">
              <input class="form-check-input" type="checkbox" id="sms_on_booking" name="settings[sms_on_booking]" value="1"<?=Sms::setting('sms_on_booking') === '1' ? ' checked' : ''?>>
              <label class="form-check-label" for="sms_on_booking">هنگام ثبت نوبت آنلاین پیامک بفرست</label>
            </div>
            <div class="form-check form-switch">
              <input type="hidden" name="settings[sms_on_confirm]" value="0">
              <input class="form-check-input" type="checkbox" id="sms_on_confirm" name="settings[sms_on_confirm]" value="1"<?=Sms::setting('sms_on_confirm') === '1' ? ' checked' : ''?>>
              <label class="form-check-label" for="sms_on_confirm">هنگام تأیید نوبت پیامک بفرست</label>
            </div>
            <div class="form-check form-switch">
              <input type="hidden" name="settings[sms_on_reminder]" value="0">
              <input class="form-check-input" type="checkbox" id="sms_on_reminder" name="settings[sms_on_reminder]" value="1"<?=Sms::setting('sms_on_reminder') === '1' ? ' checked' : ''?>>
              <label class="form-check-label" for="sms_on_reminder">یادآوری پیامکی نوبت فردا (در اجرای زمان‌بندی‌شده)</label>
            </div>
          </div>
          <div class="col-md-6">
            <p class="text-muted small mb-2">جای‌نگهدارها: <code>{name}</code> <code>{service}</code> <code>{date}</code> <code>{time}</code> <code>{ref}</code> <code>{center}</code></p>
          </div>
          <?php foreach (['booking' => 'متن پیامک ثبت نوبت', 'confirm' => 'متن پیامک تأیید نوبت', 'reminder' => 'متن یادآوری نوبت'] as $tpl => $tplLabel): ?>
          <div class="col-md-4">
            <label class="form-label" for="sms_tpl_<?=e($tpl)?>"><?=e($tplLabel)?></label>
            <textarea id="sms_tpl_<?=e($tpl)?>" name="settings[sms_tpl_<?=e($tpl)?>]" rows="3" class="form-control"><?=e(Sms::template($tpl))?></textarea>
          </div>
          <?php endforeach; ?>
          <div class="col-12">
            <a class="btn btn-soft" href="<?=e(url('sms'))?>"><i class="bi bi-send"></i> ارسال دستی پیامک</a>
            <span class="text-muted small ms-2"><?=Sms::configured() ? 'پنل پیامک آمادهٔ ارسال است.' : 'تا وقتی کلید و خط ذخیره نشود، هیچ پیامکی ارسال نمی‌شود.'?></span>
          </div>
        </div>

        <hr class="my-3">
        <h4 class="mb-3">درصد مشتری عرب</h4>
        <div class="col-md-6"><label class="form-label" for="arab-commission-percent">درصد پورسانت درمانگر برای مشتری عرب (٪)</label><input id="arab-commission-percent" type="text" inputmode="decimal" name="settings[arab_customer_commission_percent]" value="<?=e(is_scalar($rawPercent??null)?(string)$rawPercent:View::setting(ArabCommission::SETTING,'0'))?>" class="form-control" dir="ltr" required><div class="form-text">درصد مبلغ نهایی جلسه؛ جایگزین پورسانت معمولی همان جلسه، بدون تغییر حقوق پایه. نرخ هر جلسه هنگام ثبت ذخیره می‌شود.</div></div>
        <button class="btn btn-primary mt-4"><i class="bi bi-check-lg"></i> ذخیره تنظیمات</button>
    </form>

    <div class="card p-4 mt-4">
      <h4 class="mb-3"><i class="bi bi-credit-card-2-front"></i> روش‌های پرداخت</h4>
      <p class="text-muted small mb-3">
        این روش‌ها هنگام ثبت <b>جلسه ماساژ</b> و <b>هزینه</b> در دسترس‌اند. فهرست در داخل <b>دیتابیس (تنظیمات)</b>
        ذخیره می‌شود و در بکاپ لحاظ می‌گردد؛ پس از بازیابی بکاپ دقیقاً به همان فهرست زمان بکاپ برمی‌گردید و رکوردهای
        قدیمی به هم نمی‌ریزند. برای ویرایش نام، متن را تغییر دهید و «ذخیره نام» را بزنید. روشی که در رکوردی
        استفاده شده قابل حذف نیست؛ می‌توانید آن را «غیرفعال» کنید تا در ثبت‌های جدید نمایش داده نشود.
      </p>
      <?php if($pmError!==''): ?><div class="alert alert-danger" role="alert"><?=e($pmError)?></div><?php endif; ?>
      <?php $pmMethods = PaymentMethods::all(); if(!$pmMethods): ?>
        <div class="alert alert-warning">روش پرداختی تعریف نشده است؛ در این صورت روش‌های پیش‌فرض سامانه (نقدی، کارتخوان و…) هنگام ثبت نمایش داده می‌شوند.</div>
      <?php else: ?>
      <?php foreach($pmMethods as $m):
          $pmActive = !empty($m['enabled']);
          $pmCount = PaymentMethods::usageCount((string)$m['code']); ?>
      <form method="post" class="d-flex flex-wrap gap-2 align-items-center border rounded p-2 mb-2">
        <?=View::csrf()?>
        <input type="hidden" name="pm_code" value="<?=e((string)$m['code'])?>">
        <span class="badge text-bg-<?=$pmActive?'success':'secondary'?>"><?=$pmActive?'فعال':'غیرفعال'?></span>
        <input type="text" name="pm_label" value="<?=e((string)$m['label'])?>" class="form-control form-control-sm" style="max-width:200px" aria-label="نام روش پرداخت">
        <code class="text-muted small" dir="ltr"><?=e((string)$m['code'])?></code>
        <span class="small text-muted"><?=Jalali::fa($pmCount)?> مورد استفاده</span>
        <span class="ms-auto d-flex gap-1 flex-wrap">
          <button name="pm_action" value="rename" class="btn btn-sm btn-soft"><i class="bi bi-check-lg"></i> ذخیره نام</button>
          <button name="pm_action" value="toggle" class="btn btn-sm <?=$pmActive?'btn-outline-secondary':'btn-outline-success'?>"><?=$pmActive?'غیرفعال‌کردن':'فعال‌کردن'?></button>
          <button name="pm_action" value="delete" class="btn btn-sm btn-outline-danger" onclick="return confirm('این روش پرداخت حذف شود؟ روشی که استفاده شده باشد حذف نمی‌شود.')"><i class="bi bi-trash"></i> حذف</button>
        </span>
      </form>
      <?php endforeach; endif; ?>
      <hr class="my-3">
      <form method="post" class="d-flex flex-wrap gap-2 align-items-center">
        <?=View::csrf()?>
        <label class="form-label mb-0">افزودن روش پرداخت جدید</label>
        <input type="text" name="pm_label" class="form-control" style="max-width:260px" placeholder="مثلاً: رمزین / زرین‌پال" required>
        <button name="pm_action" value="add" class="btn btn-primary"><i class="bi bi-plus-lg"></i> افزودن</button>
      </form>
    </div>
    <?php echo View::render('تنظیمات', ob_get_clean()); exit; }
if($route==='site-content'){
    // Editable copy of the public site. Every block is a row in site_blocks, so
    // the owner changes text from the panel instead of editing PHP files.
    Auth::requireCan('settings.manage');
    $groups = ['site'=>'برند و کلیات','home'=>'صفحهٔ اصلی','centers'=>'مراکز آقایان و بانوان','services'=>'انواع ماساژ','education'=>'بخش آموزش','contact'=>'تماس، آدرس و ساعت کار','social'=>'شبکه‌های اجتماعی','footer'=>'پانویس'];
    $labels = [
        'site.brand'=>'نام نمایشی سایت',
        'home.hero.title'=>'عنوان اصلی صفحه','home.hero.lead'=>'متن معرفی زیر عنوان','home.hero.primary'=>'متن دکمهٔ اصلی','home.hero.secondary'=>'متن دکمهٔ دوم',
        'home.intro.title'=>'عنوان بخش معرفی','home.intro.body'=>'متن بخش معرفی',
        'centers.title'=>'عنوان بخش مراکز','centers.men.title'=>'عنوان مرکز آقایان','centers.men.body'=>'توضیح مرکز آقایان','centers.women.title'=>'عنوان مرکز بانوان','centers.women.body'=>'توضیح مرکز بانوان',
        'services.title'=>'عنوان فهرست ماساژها','services.lead'=>'توضیح فهرست ماساژها',
        'education.title'=>'عنوان بخش آموزش','education.body'=>'توضیح بخش آموزش',
        'contact.title'=>'عنوان تماس','contact.body'=>'توضیح تماس','contact.phone'=>'شماره تماس','contact.address'=>'آدرس','contact.hours'=>'ساعت کاری',
        'social.instagram'=>'نشانی اینستاگرام','social.telegram'=>'نشانی تلگرام','social.whatsapp'=>'شماره واتساپ',
        'footer.note'=>'متن پانویس (اختیاری)',
    ];
    if($_SERVER['REQUEST_METHOD']==='POST'){
        $saved = 0;
        foreach(SiteContent::blocks() as $key=>$row){
            if(!isset($_POST['blocks'][$key])) continue;
            SiteContent::setBlock($key, Security::cleanString((string)$_POST['blocks'][$key]));
            $saved++;
        }
        Audit::log('site.content.update','site_blocks',null,['blocks'=>$saved]);
        toast('محتوای سایت ذخیره شد.');
        redirect('site-content');
    }
    $byGroup = SiteContent::grouped();
    ob_start(); ?>
    <div class="card p-4">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <div><h3 class="mb-1">محتوای سایت عمومی</h3><p class="text-muted mb-0">هر تغییری اینجا ذخیره شود، بلافاصله در سایت عمومی نمایش داده می‌شود.</p></div>
        <a class="btn btn-outline-primary" target="_blank" rel="noopener" href="<?=e(\App\Support\Url::plain('home'))?>">دیدن سایت</a>
      </div>
      <form method="post">
        <?=View::csrf()?>
        <?php foreach($groups as $group=>$groupLabel): $rows=$byGroup[$group]??[]; if(!$rows) continue; ?>
          <fieldset class="mb-4">
            <legend class="h6 text-muted"><?=e($groupLabel)?></legend>
            <?php foreach($rows as $key=>$row): $label=$labels[$key]??$key; $value=(string)($row['value']??''); ?>
              <div class="mb-3">
                <label class="form-label" for="b-<?=e($key)?>"><?=e($label)?></label>
                <?php if(($row['type']??'text')==='url'): ?>
                  <input class="form-control" id="b-<?=e($key)?>" name="blocks[<?=e($key)?>]" type="url" dir="ltr" value="<?=e($value)?>">
                <?php elseif(($row['type']??'text')==='text' && mb_strlen($value) < 80): ?>
                  <input class="form-control" id="b-<?=e($key)?>" name="blocks[<?=e($key)?>]" value="<?=e($value)?>">
                <?php else: ?>
                  <textarea class="form-control" id="b-<?=e($key)?>" name="blocks[<?=e($key)?>]" rows="3"><?=e($value)?></textarea>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </fieldset>
        <?php endforeach; ?>
        <button class="btn btn-primary">ذخیرهٔ تغییرات</button>
      </form>
      <hr class="my-4">
      <p class="text-muted mb-2">فهرست ماساژها (عنوان، توضیح، تصویرسازی، مدت و قیمت) از صفحهٔ <a href="<?=e(url('site_types'))?>">کاتالوگ ماساژها</a> مدیریت می‌شود.</p>
    </div>
    <?php echo View::render('محتوای سایت', ob_get_clean()); exit;
}

if($route==='gifts'){
    // Gift cards sold on the public site. They live in the site database, not in
    // a section's CRM tables, so the panel reads them through GiftCard.
    Auth::requireCan('packages.view');
    if($_SERVER['REQUEST_METHOD']==='POST'){
        Auth::requireCan('packages.manage');
        $cardId = (int)($_POST['id'] ?? 0);
        if($cardId > 0 && ($_POST['action'] ?? '') === 'redeem'){
            $st = \App\Support\SiteContent::pdo()->prepare("UPDATE gift_cards SET status='redeemed', used_at=NOW(), updated_at=NOW() WHERE id=? AND status='paid'");
            $st->execute([$cardId]);
            Audit::log('gift.redeem','gift_cards',$cardId);
            toast('کارت هدیه استفاده‌شده ثبت شد.');
        }
        redirect('gifts');
    }
    $cards = \App\Services\GiftCard::recent(200);
    $rows = '';
    $total = 0;
    foreach($cards as $c){
        if($c['status'] === 'paid') $total += (float)$c['amount'];
        $action = $c['status'] === 'paid'
            ? '<form method="post" class="d-inline">'.View::csrf().'<input type="hidden" name="id" value="'.(int)$c['id'].'"><button name="action" value="redeem" class="btn btn-sm btn-outline-primary">استفاده شد</button></form>'
            : '';
        $rows .= '<tr><td><span dir="ltr">'.e((string)$c['code']).'</span></td>'
            . '<td>'.e(Jalali::fa(number_format((float)$c['amount']))).'</td>'
            . '<td>'.status_badge((string)$c['status']).'</td>'
            . '<td>'.e($c['buyer_name']).'<br><small class="text-muted" dir="ltr">'.e((string)$c['buyer_mobile']).'</small></td>'
            . '<td>'.e((string)($c['recipient_name'] ?? '')).'</td>'
            . '<td>'.($c['paid_at'] ? e(Jalali::dateTime((string)$c['paid_at'])) : '—').'</td>'
            . '<td>'.($c['expires_at'] ? e(Jalali::toJalali((string)$c['expires_at'])) : '—').'</td>'
            . '<td>'.$action.'</td></tr>';
    }
    ob_start(); ?>
    <div class="card p-4">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <div><h3 class="mb-1">کارت‌های هدیه</h3><p class="text-muted mb-0">کارت‌هایی که از سایت خریده شده‌اند. مبلغ کارت‌های پرداخت‌شده: <strong><?=e(Jalali::fa(number_format($total)))?></strong> ریال.</p></div>
        <a class="btn btn-outline-primary" target="_blank" rel="noopener" href="<?=e(\App\Support\Url::plain('gift'))?>">صفحهٔ فروش در سایت</a>
      </div>
      <?php if(!$cards): ?>
        <p class="empty">هنوز کارت هدیه‌ای فروخته نشده است.</p>
      <?php else: ?>
      <div class="table-responsive"><table class="table align-middle">
        <thead><tr><th>کد</th><th>مبلغ (ریال)</th><th>وضعیت</th><th>خریدار</th><th>گیرنده</th><th>پرداخت</th><th>انقضا</th><th></th></tr></thead>
        <tbody><?=$rows?></tbody>
      </table></div>
      <?php endif; ?>
    </div>
    <?php echo View::render('کارت‌های هدیه', ob_get_clean()); exit;
}

if($route==='backup'){ Auth::requireCan('backup.manage'); $error=null; if($_SERVER['REQUEST_METHOD']==='POST'){ try{ $backupFile = BackupService::create(); toast(BackupService::lastMethod() === 'php' ? 'پشتیبان تهیه شد (روش جایگزین PHP؛ mysqldump در دسترس نبود).' : 'پشتیبان تهیه شد.'); redirect('backup'); }catch(Throwable $e){$error=$e->getMessage();}} ob_start(); if($error) echo '<div class="alert alert-danger">'.e($error).'</div>'; ?><div class="card p-4"><form method="post"><?=View::csrf()?><button class="btn btn-primary">ایجاد بکاپ دستی</button></form><h4 class="mt-4">فایل‌های بکاپ</h4><ul><?php foreach(BackupService::list() as $f): ?><li><?=e(BackupService::displayName($f))?></li><?php endforeach;?></ul><p class="text-muted">برای بکاپ زمان‌بندی‌شده از cron طبق مستندات استفاده کنید.</p></div><?php echo View::render('پشتیبان‌گیری', ob_get_clean()); exit; }
if($route==='audit'){ Auth::requireCan('audit.view'); $rows=DB::select('SELECT a.*, u.name user FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT 200'); ob_start(); ?><div class="card p-3"><table class="table"><tr><th>زمان</th><th>کاربر</th><th>عمل</th><th>رکورد</th><th>IP</th></tr><?php foreach($rows as $r): ?><tr><td><span class="date-time"><?=e(Jalali::dateTime($r['created_at'], true))?></span></td><td><?=e($r['user'])?></td><td><?=e($r['action'])?></td><td><?=e($r['entity'].' #'.$r['entity_id'])?></td><td><?=e($r['ip_address'])?></td></tr><?php endforeach;?></table></div><?php echo View::render('ممیزی', ob_get_clean()); exit; }
http_response_code(404); echo View::render('یافت نشد','<div class="alert alert-warning">صفحه یافت نشد.</div>');
