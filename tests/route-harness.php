<?php
declare(strict_types=1);

// CLI-only front-controller harness. Replaces only the DB boundary, never a live database.
namespace App\Core {
    final class DB {
        public static array $queries = [];
        public static array $writes = [];
        public static array $fixtures = [];
        public static bool $overlap = false;
        public static bool $searchFixture = false;
        private static ?\PDO $listDatabase = null;

        private static function listDatabase(): \PDO {
            return self::$listDatabase ??= \SearchFixture::sqlite();
        }

        private static function record(string $sql, array $params): void {
            self::$queries[] = ['sql' => $sql, 'params' => $params];
        }

        public static function select(string $sql, array $params = []): array {
            self::record($sql, $params);
            // Public-site catalog list (admin module); fixtures keep it off MySQL.
            if (str_contains($sql, 'FROM massage_types')) return self::$fixtures['massage_types'] ?? [];
            // Session add-ons: empty unless a test asks for rows.
            if (str_contains($sql, 'FROM session_addons')) return self::$fixtures['session_addons'] ?? [];
            // Follow-up matrix: rows/columns are explicit fixtures because the
            // pivot depends on per-customer follow-up counts, which a single
            // generic fixture row cannot express.
            if (isset(self::$fixtures['matrix_customers']) && str_contains($sql, 'FROM customers c WHERE')) return self::$fixtures['matrix_customers'];
            if (isset(self::$fixtures['matrix_followups']) && str_contains($sql, 'FROM followups WHERE id=?') && count($params) === 1) {
                // The fixture list stands in for the followups table, so a by-id
                // lookup must search it instead of falling back to the generic row.
                foreach (self::$fixtures['matrix_followups'] as $row) if ((int)$row['id'] === (int)$params[0]) return [$row];
                return [];
            }
            if (isset(self::$fixtures['matrix_followups']) && str_contains($sql, 'FROM followups WHERE deleted_at IS NULL AND customer_id IN')) return self::$fixtures['matrix_followups'];
            if (self::$searchFixture && preg_match('/^SELECT (\w+)\.\*.*?\bFROM \1\b/s', $sql)) {
                $statement = self::listDatabase()->prepare($sql);
                $statement->execute($params);
                return $statement->fetchAll();
            }
            if (str_contains($sql, 'AND (start_time < ?')) return self::$overlap ? [['id'=>99]] : [];
            if (str_contains($sql, 'SELECT COUNT(*) visits')) return [['visits'=>1, 'first_visit'=>'2026-03-21', 'last_visit'=>'2026-03-21', 'total'=>1000, 'avg_spend'=>1000, 'avg_score'=>5]];
            if (str_contains($sql, 'SELECT COUNT(*) sessions')) return [['sessions'=>1, 'revenue'=>1000, 'discounts'=>0]];
            if (str_contains($sql, 'SELECT massage_date d')) return [['d'=>'2026-03-21', 'v'=>1000]];
            if (str_contains($sql, 'SELECT s.name, SUM')) return [['name'=>'ماساژ', 'revenue'=>1000]];
            if (str_contains($sql, 'SELECT ms.massage_date,')) return [['massage_date'=>'2026-03-21', 'c'=>'مشتری, "آزمایشی"', 's'=>'ماساژ', 't'=>'درمانگر', 'final_amount'=>1000]];
            if (!preg_match('/\bFROM\s+([a-z_]+)/i', $sql, $m)) throw new \RuntimeException('Unrecognized test query: ' . $sql);
            // Customer lists have correlated session subqueries before the outer FROM.
            if (str_starts_with($sql, 'SELECT customers.*')) $m[1] = 'customers';
            $row = ['id'=>1, 'label'=>'آزمایشی', 'name'=>'آزمایشی', 'status'=>'active', 'created_at'=>'2026-03-21 13:05:09'];
            $extra = match ($m[1]) {
                'users' => ['role_slug'=>'super_admin', 'role_name'=>'مدیر', 'role_id'=>1, 'permissions'=>'[]', 'email'=>'test@example.invalid'],
                'customers' => ['first_name'=>'مشتری', 'last_name'=>'آزمایشی', 'mobile'=>'09120000000', 'customer_code'=>'C260727101', 'birth_date'=>'2026-03-21', 'registration_date'=>'2026-03-21', 'credit_balance'=>500000, 'last_visit'=>'2026-03-21', 'visits'=>1, 'monetary'=>1000, 'segment'=>'active'],
                'therapists' => ['hire_date'=>'2026-03-21', 'base_salary'=>100, 'salary_model'=>'base_plus_percentage', 'commission_percentage'=>20, 'fixed_commission'=>0],
                'services' => ['default_price'=>1000, 'duration_minutes'=>60, 'revenue'=>1000],
                'appointments' => ['customer_id'=>1, 'therapist_id'=>1, 'service_id'=>1, 'appointment_date'=>'2026-03-21', 'start_time'=>'10:00:00', 'end_time'=>'11:00:00', 'd'=>'2026-03-21', 's'=>'10:00:00'],
                'massage_sessions' => ['customer_id'=>1, 'therapist_id'=>1, 'service_id'=>1, 'massage_date'=>'2026-03-21', 'recommended_next_visit_date'=>'2026-03-21', 'final_amount'=>1000, 'status'=>'completed'],
                'customer_packages' => ['customer_id'=>1, 'title'=>'پکیج', 'starts_at'=>'2026-03-21', 'expires_at'=>'2026-03-21'],
                'campaigns' => ['starts_at'=>'2026-03-21', 'ends_at'=>'2026-03-21'],
                'expenses' => ['title'=>'هزینه', 'expense_date'=>'2026-03-21', 'amount'=>100],
                'followups' => ['customer_id'=>1, 'due_date'=>'2026-03-21', 'status'=>'contacted', 'customer_name'=>'مشتری', 'customer_status'=>'active', 'mobile'=>'09120000000', 'description'=>'مراجعه در 2026-03-21', 'result'=>'تماس در 2026-03-21', 'contacted_at'=>'2026-03-21 13:05:09'],
                'customer_timeline' => ['customer_id'=>1, 'type'=>'followup_created', 'title'=>'پیگیری', 'body'=>'تاریخ پیگیری: 2026-03-21 <script>alert(1)</script>'],
                'audit_logs' => ['user'=>'مدیر', 'action'=>'create', 'entity'=>'customers', 'entity_id'=>1, 'ip_address'=>'192.0.2.1'],
                'inventory_items' => [],
                'credit_transactions' => [],
                default => throw new \RuntimeException('No fixture for table ' . $m[1]),
            };
            if ($m[1] === 'inventory_items') return [];
            if ($m[1] === 'credit_transactions') return [];
            if ($m[1] === 'massage_sessions') {
                foreach (self::$writes as $write) if ($write['table'] === 'massage_sessions') $extra = array_replace($extra, $write['data']);
            }
            return [array_replace($row, $extra, self::$fixtures[$m[1]] ?? [])];
        }

        public static function row(string $sql, array $params = []): ?array {
            return self::select($sql, $params)[0] ?? null;
        }

        public static function value(string $sql, array $params = []): mixed {
            self::record($sql, $params);
            if (str_contains($sql, 'MAX(total)')) return self::$fixtures['matrix_columns'] ?? 1;
            if (str_starts_with($sql, 'SELECT COUNT(*) FROM customers c')) return self::$fixtures['matrix_total'] ?? count(self::$fixtures['matrix_customers'] ?? []);
            if (self::$searchFixture && str_starts_with($sql, 'SELECT COUNT(*) FROM ')) {
                $statement = self::listDatabase()->prepare($sql);
                $statement->execute($params);
                return $statement->fetchColumn();
            }
            if (stripos($sql, 'information_schema.COLUMNS') !== false && array_key_exists('schema_columns', self::$fixtures)) {
                if (preg_match("/TABLE_NAME='([^']+)' AND COLUMN_NAME='([^']+)'/", $sql, $column)) return self::$fixtures['schema_columns'][$column[1] . '.' . $column[2]] ?? 0;
            }
            if (str_contains($sql, 'FROM settings')) {
                $settings = self::$fixtures['settings'] ?? [];
                if (array_key_exists($params[0] ?? '', $settings)) return $settings[$params[0]];
                return match ($params[0] ?? '') {
                'brand_name'=>'سامانه آزمایشی', 'primary_color'=>'#7c3aed', 'secondary_color'=>'#14b8a6', 'default_theme'=>'light', default=>null,
                };
            }
            if (str_contains($sql, 'followup_interval_days')) return 30;
            // Permission checks read the role's list; fixtures can narrow it so a
            // suite can exercise a user who is not a super admin.
            if (str_starts_with($sql, 'SELECT permissions FROM roles')) return self::$fixtures['role_permissions'] ?? '[]';
            if (str_contains($sql, 'SELECT is_arab_customer FROM customers')) return self::$fixtures['customers']['is_arab_customer'] ?? 0;
            if (str_contains($sql, 'credit_balance')) {
                $fixture = self::$fixtures['customers'] ?? [];
                if (is_array($fixture) && array_key_exists('credit_balance', $fixture)) return $fixture['credit_balance'];
                return 500000;
            }
            if (str_contains($sql, 'SUM(amount)')) return 100;
            return 1;
        }

        public static function insert(string $table, array $data): int {
            self::$writes[] = ['operation'=>'insert', 'table'=>$table, 'data'=>$data];
            return 1;
        }

        public static function exec(string $sql, array $params = []): int {
            self::$writes[] = ['operation'=>'exec', 'sql'=>$sql, 'params'=>$params];
            return 1;
        }

        public static function update(string $table, array $data, string $where, array $params = []): int {
            self::$writes[] = ['operation'=>'update', 'table'=>$table, 'data'=>$data];
            return 1;
        }
    }
}

namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    $input = json_decode($argv[1] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
    \App\Core\DB::$fixtures = $input['fixtures'] ?? [];
    \App\Core\DB::$overlap = $input['overlap'] ?? false;
    // Public-site content is read through SiteContent; the harness answers it
    // from fixtures so no route test needs a MySQL server. The class file is
    // loaded directly because this runs before the app autoloader exists.
    require_once __DIR__ . '/../app/Support/SiteContent.php';
    \App\Support\SiteContent::$fixtures = $input['site'] ?? ['blocks' => [], 'types' => []];
    $_GET = $input['get'] ?? ['r'=>'customers.show', 'id'=>1];
    $_POST = $input['post'] ?? [];
    // Two-section mode is opt-in: with no per-section database configured the
    // front controller stays in single-section mode, exactly like every legacy
    // install and every other suite's scratch database.
    if ($input['tenants'] ?? false) {
        $_ENV['DB_DATABASE_MEN'] = $input['tenants']['men'] ?? 'test_men';
        $_ENV['DB_DATABASE_WOMEN'] = $input['tenants']['women'] ?? 'test_women';
        putenv('DB_DATABASE_MEN=' . $_ENV['DB_DATABASE_MEN']);
        putenv('DB_DATABASE_WOMEN=' . $_ENV['DB_DATABASE_WOMEN']);
    }
    $_SERVER['REQUEST_METHOD'] = isset($input['post']) ? 'POST' : 'GET';
    $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
    $_SERVER['REQUEST_URI'] = $input['request_uri'] ?? '/index.php';
    // The front controller derives the mount point from SCRIPT_NAME; CLI would
    // otherwise leak the harness path into every generated URL.
    $_SERVER['SCRIPT_NAME'] = $input['script_name'] ?? '/index.php';
    session_save_path(sys_get_temp_dir());
    session_start();
    $_SESSION = $input['session'] ?? ['uid'=>1, 'tenant'=>'men', '_csrf'=>'test-only-csrf-token'];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') $_POST['_csrf'] = $_SESSION['_csrf'];
    ob_start();
    register_shutdown_function(static function (): void {
        $html = ob_get_clean();
        $result = ['body'=>$html, 'status'=>http_response_code() ?: 200, 'queries'=>\App\Core\DB::$queries, 'writes'=>\App\Core\DB::$writes, 'site_writes'=>\App\Support\SiteContent::$fixtures['writes'] ?? [], 'session'=>$_SESSION, 'error'=>error_get_last()];
        if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    });
    if ($input['search_fixture'] ?? false) {
        require __DIR__ . '/fixtures/SearchFixture.php';
        \App\Core\DB::$searchFixture = true;
    }
    require __DIR__ . '/../public/index.php';
}
