<?php
declare(strict_types=1);
session_start();

define('DB_HOST', 'localhost');
define('DB_NAME', 'medimap');
define('DB_USER', 'root');
define('DB_PASS', '');
define('LOW_STOCK_THRESHOLD', 5);

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
             PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
             PDO::ATTR_EMULATE_PREPARES => false]
        );
    }
    return $pdo;
}
function e(?string $value): string {
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}
function input_string(array $source, string $key): string {
    $value = $source[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}
function logged_in(): bool { return isset($_SESSION['user']); }
function current_user(): array { return $_SESSION['user'] ?? []; }
function require_login(): void {
    if (!logged_in()) {
        header('Location: login.php');
        exit;
    }
}
function require_role(string $role): void {
    require_login();
    if ((current_user()['role'] ?? '') !== $role) {
        http_response_code(403);
        exit('Access denied.');
    }
}
function pharmacy_for_user(int $userId): ?array {
    $stmt = db()->prepare(
        'SELECT p.*,pa.access_role
         FROM pharmacy_admins pa INNER JOIN pharmacies p ON p.id=pa.pharmacy_id
         WHERE pa.user_id=? ORDER BY pa.access_role=\'owner\' DESC,p.id LIMIT 1'
    );
    $stmt->execute([$userId]);
    $pharmacy = $stmt->fetch();
    return $pharmacy ?: null;
}
function flash(string $message, string $type = 'success'): void {
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}
function stock_status_for(int $quantity, int $threshold, ?string $expiryDate = null): string {
    $today = new DateTimeImmutable('today');
    if ($expiryDate && new DateTimeImmutable($expiryDate) < $today) {
        return 'Expired';
    }
    if ($quantity <= 0) {
        return 'Out of Stock';
    }
    if ($quantity <= $threshold) {
        return 'Low Stock';
    }
    return 'In Stock';
}
function stock_status_class(string $status): string {
    $map = [
        'In Stock' => 'good',
        'Low Stock' => 'warning',
        'Out of Stock' => 'danger',
        'Expired' => 'expired',
        'Insufficient' => 'warning',
    ];
    return $map[$status] ?? 'default';
}
function stock_status_label(string $status): string {
    return 'Last reported';
}
function request_availability_label(string $status): string {
    $labels = [
        'In Stock' => 'Available',
        'Insufficient' => 'Partially Available',
        'Out of Stock' => 'Out of Stock',
    ];
    return $labels[$status] ?? $status;
}
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function verify_csrf(): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['csrf_token'] ?? '';
        if (!is_string($token) || !hash_equals($_SESSION['csrf'] ?? '', $token)) {
            http_response_code(419);
            exit('Invalid form token. Refresh and try again.');
        }
    }
}
function layout_start(string $title): void {
    $user = current_user();
    $styleVersion = (string) filemtime(__DIR__ . '/assets/style.css');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . e($title) . ' | Medimap</title><link rel="stylesheet" href="assets/style.css?v=' . e($styleVersion) . '">';
    echo '</head><body><header class="topbar"><a class="brand" href="index.php"><span class="brand-mark">✚</span> Medi<span>map</span></a><nav>';
    echo '<a href="index.php">Find pharmacies</a>';
    if (logged_in()) {
        if (($user['role'] ?? '') === 'admin') echo '<a href="admin.php">Admin</a>';
        if (($user['role'] ?? '') === 'pharmacy') echo '<a href="pharmacy_dashboard.php">Dashboard</a><a href="pharmacy.php">Inventory</a><a href="pharmacy_messages.php">Messages</a><a href="pharmacy_reports.php">Reports</a>';
        if (($user['role'] ?? '') === 'user') {
            $unread = db()->prepare('SELECT COUNT(*) FROM customer_notifications WHERE user_id=? AND read_at IS NULL');
            $unread->execute([(int)$user['id']]);
            $unreadCount = (int)$unread->fetchColumn();
            echo '<a href="messages.php">My messages' . ($unreadCount ? ' (' . $unreadCount . ' new)' : '') . '</a>';
        }
        echo '<span class="nav-user">' . e($user['name']) . '</span><a class="nav-cta" href="logout.php">Logout</a>';
    } else {
        echo '<a href="login.php">Login</a><a class="nav-cta" href="register.php">Create account</a>';
    }
    echo '</nav></header><main class="container">';
    if (!empty($_SESSION['flash'])) {
        $f = $_SESSION['flash']; unset($_SESSION['flash']);
        echo '<div class="alert ' . e($f['type']) . '">' . e($f['message']) . '</div>';
    }
}
function layout_end(): void {
    echo '</main><footer class="footer">© ' . date('Y') . ' Medimap · Find care closer to you</footer>';
    echo '<script src="assets/app.js"></script></body></html>';
}
